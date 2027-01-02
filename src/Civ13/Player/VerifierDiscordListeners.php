<?php

declare(strict_types=1);

/*
 * This file is a part of the Civilizationbot project.
 *
 * Copyright (c) 2021-present Valithor Obsidion <valithor@civ13.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Civ13\Player;

use Civ13\Civ13;
use Civ13\GameServer;
use Civ13\Verifier;
use Discord\Discord;
use Discord\Parts\Channel\Message;
use Discord\Parts\Thread\Thread;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

use function React\Async\async;
use function React\Promise\resolve;

/**
 * Registers Discord gateway listeners for member join/leave/role sync and ban appeals.
 */
final class VerifierDiscordListeners
{
    public static function verifierStatusChannelUpdate(Civ13 $civ13): ?PromiseInterface
    {
        if (! isset($civ13->channel_ids['verifier-status']) || ! ($channel = ($civ13->discord ?? null)?->getChannel($civ13->channel_ids['verifier-status']))) {
            return null;
        }
        [$verifierName, $reportedStatus] = array_pad(explode('-', $channel->name), 2, '');
        $statusLabel = $civ13->verifier_online ? 'online' : 'offline';
        if ($reportedStatus === $statusLabel || $channel->name === "{$verifierName}-{$statusLabel}") {
            return null;
        }
        $channel->name = "{$verifierName}-{$statusLabel}";

        return $civ13->then(
            $civ13->sendMessage(($civ13->discord ?? null)?->getChannel($channel->id) ?? $channel, "Verifier is now `{$statusLabel}`."),
            static fn (Message $message) => $channel->guild->channels->save($channel)
        );
    }

    public static function joinRoles(Verifier $verifier, Civ13 $civ13, Member $member, bool $sendWelcomeMessage = true): ?PromiseInterface
    {
        if ($member->guild_id === $civ13->civ13_guild_id && $item = $verifier->get('discord', $member->id)) {
            if (! isset($item['ss13'])) {
                $civ13->logger->warning("Verified member `{$member->id}` does not have an SS13 ckey assigned to them.");
            } else {
                if (isset($civ13->softbanned[$member->id]) || ($item['ss13'] && isset($civ13->softbanned[$item['ss13']]))) {
                    return null;
                }
                $banned = $civ13->bancheck($item['ss13'], true);
                $paroled = isset($civ13->paroled[$item['ss13']]);
                if ($banned && $paroled) {
                    return $civ13->replaceDiscordRoles($member, [$civ13->role_ids['Verified'], $civ13->role_ids['Banished'], $civ13->role_ids['Paroled']], "bancheck join {$item['ss13']}");
                }
                if ($banned) {
                    return $civ13->replaceDiscordRoles($member, [$civ13->role_ids['Verified'], $civ13->role_ids['Banished']], "bancheck join {$item['ss13']}");
                }
                if ($paroled) {
                    return $civ13->replaceDiscordRoles($member, [$civ13->role_ids['Verified'], $civ13->role_ids['Paroled']], "parole join {$item['ss13']}");
                }

                return $civ13->replaceDiscordRoles($member, [$civ13->role_ids['Verified']], "verified join {$item['ss13']}");
            }
        }
        if ($sendWelcomeMessage && isset($civ13->welcome_message, $civ13->channel_ids['bot-stuff']) && $civ13->welcome_message && $member->guild_id === $civ13->civ13_guild_id) {
            if ($channel = ($civ13->discord ?? null)?->getChannel($civ13->channel_ids['bot-stuff'])) {
                return $civ13->sendMessage($channel, "<@{$member->id}>, {$civ13->welcome_message}");
            }
        }

        return null;
    }
    public static function attach(Verifier $verifier, Civ13 $civ13, ?Discord $discord): void
    {
        if ($discord === null) {
            return;
        }
        $discord->on('GUILD_MEMBER_ADD', async(static function (Member $member) use ($verifier, $civ13): void {
            $verifier->getVerifiedAsync()->then(static function () use ($verifier, $member): void {
                $verifier->joinRoles($member);
            }, static function () use ($verifier, $member): void {
                $verifier->joinRoles($member);
            });
            $loop = $discordLoop = $civ13->discord->getLoop();
            if (isset($civ13->timers["add_{$member->id}"])) {
                $loop->cancelTimer($civ13->timers["add_{$member->id}"]);
                unset($civ13->timers["add_{$member->id}"]);
            }
            $civ13->timers["add_{$member->id}"] = $discordLoop->addTimer(8640, async(static function () use ($verifier, $civ13): void {
                $verifier->getVerifiedAsync()->then(null, $civ13->onRejectedDefault ?? static function (): void {});
            }));
        }));

        $discord->on('GUILD_MEMBER_REMOVE', async(static function (Member $member) use ($verifier, $civ13): void {
            $verifier->getVerifiedAsync()->then(static function () use ($civ13, $member): void {
                $civ13->whitelistUpdate()->then(null, $civ13->onRejectedDefault);
                foreach (Civ13::faction_teams as $factionName) {
                    if ($member->roles->has($civ13->role_ids[$factionName])) {
                        $civ13->factionlistUpdate()->then(null, $civ13->onRejectedDefault);
                        break;
                    }
                }
                foreach (self::adminSyncRoles($civ13) as $roleName) {
                    if ($member->roles->has($civ13->role_ids[$roleName])) {
                        $civ13->adminlistUpdate()->then(null, $civ13->onRejectedDefault);
                        break;
                    }
                }
            })->then(null, $civ13->onRejectedDefault ?? static function (): void {});
        }));

        $discord->on('GUILD_MEMBER_UPDATE', async(static function (Member $member, Discord $discordClient, ?Member $memberOld) use ($verifier, $civ13): void {
            if (! $memberOld) {
                $verifier->getVerifiedAsync()->then(static function () use ($civ13): void {
                    $civ13->whitelistUpdate()->then(null, $civ13->onRejectedDefault);
                    $civ13->factionlistUpdate()->then(null, $civ13->onRejectedDefault);
                    $civ13->adminlistUpdate()->then(null, $civ13->onRejectedDefault);
                })->then(null, $civ13->onRejectedDefault ?? static function (): void {});

                return;
            }
            if ($member->roles->has($civ13->role_ids['Verified']) !== $memberOld->roles->has($civ13->role_ids['Verified'])) {
                $verifier->getVerifiedAsync()->then(static function () use ($civ13): void {
                    $civ13->whitelistUpdate()->then(null, $civ13->onRejectedDefault);
                })->then(null, $civ13->onRejectedDefault ?? static function (): void {});
            }
            foreach (Civ13::faction_teams as $roleName) {
                if ($member->roles->has($civ13->role_ids[$roleName]) !== $memberOld->roles->has($civ13->role_ids[$roleName])) {
                    $civ13->factionlistUpdate()->then(null, $civ13->onRejectedDefault);
                    break;
                }
            }
            foreach (self::adminSyncRoles($civ13) as $roleName) {
                if ($member->roles->has($civ13->role_ids[$roleName]) !== $memberOld->roles->has($civ13->role_ids[$roleName])) {
                    $civ13->adminlistUpdate()->then(null, $civ13->onRejectedDefault);
                    break;
                }
            }
        }));

        $discord->on('THREAD_CREATE', async(static function (Thread $thread) use ($verifier, $civ13, $discord): ?PromiseInterface {
            if ($lastMessage = $thread->messages->get('id', $thread->last_message_id)) {
                if ($lastMessage->member && $lastMessage->member->id === $discord->id) {
                    return null;
                }
            }
            if ($thread->owner_id === $discord->id || $thread->members->has($discord->id)) {
                return null;
            }
            if ($thread->guild_id !== $civ13->civ13_guild_id || $thread->parent_id !== ($civ13->channel_ids['ban_appeals'] ?? null)) {
                return null;
            }
            if (! $guild = $discord->guilds->get('id', $civ13->civ13_guild_id)) {
                return null;
            }
            if (! $guild->members->get('id', $thread->owner_id)) {
                return null;
            }
            $member = $guild->members->get('id', $thread->owner_id);

            return $thread->join()->then(static fn (): PromiseInterface => $civ13->then(
                $thread->sendMessage(Civ13::createBuilder()->setContent(
                    ! ($item = $verifier->getVerifiedItem($member))
                        ? 'Your Discord account has not yet been linked to a Byond account. If you were directed here automatically during the verification process please wait for a staff member to assist you. Be aware that you must complete the verification process before your ban appeal can be considered. '
                        : ($civ13->bancheck($item['ss13'], true)
                            ? "Byond account `{$item['ss13']}` is currently banned. Please wait for a staff member to assist you. "
                            : "Byond account `{$item['ss13']}` is not currently banned. If you still need assistance please wait for a staff member to assist you. ")
                )),
                static fn (Message $message): ?PromiseInterface => ($staffBot = $discord->getChannel($civ13->channel_ids['staff_bot'] ?? ''))
                    ? $civ13->sendMessage($staffBot, "<@&{$civ13->role_ids['Admin']}>, a new ban appeal has been created by <@{$thread->owner_id}> in $thread. Please review the appeal and respond accordingly.")
                    : null
            ));
        }));
    }

    /** @return list<string> */
    private static function adminSyncRoles(Civ13 $civ13): array
    {
        $roles = [
            'Owner',
            'Chief Technical Officer',
            'Head Admin',
            'Ambassador',
            'Admin',
            'Verified',
            'Banished',
            'Paroled',
        ];
        if (isset(GameServer::adminPermissions($civ13->role_ids)['God'])) {
            $roles[] = 'God';
        }

        return $roles;
    }
}
