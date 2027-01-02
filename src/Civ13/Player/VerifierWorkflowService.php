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

use Byond\Byond;
use Civ13\Civ13;
use Civ13\InGameVerification;
use Discord\Discord;
use Discord\Helpers\CollectionInterface;
use Discord\Parts\Thread\Thread;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

/**
 * Orchestrates verification eligibility, BYOND age checks, alt-review checks,
 * in-game code redemption, and web-page profile token linking.
 */
final class VerifierWorkflowService
{
    public const PAGE_CHECK_WAIT = 5;

    /** @var array<string, int> */
    private array $pageChecks = [];

    public function __construct(
        private readonly ?Discord $discord,
        private readonly string $guildId,
        private readonly string $technicianId,
        private readonly array $channelIds,
        private readonly array $roleIds,
    ) {
    }

    public function eligibility(
        string $ckey,
        string $discordId,
        ?Member $member,
        Civ13 $civ13,
        callable $lookupFn,
    ): ?string {
        $banAppeals = isset($this->channelIds['ban_appeals'])
            ? $this->discord?->getChannel($this->channelIds['ban_appeals'])
            : null;

        if (! isset($civ13->permitted[$ckey]) && $civ13->permabancheck($ckey)) {
            $this->flagAppealMember($member, $ckey, $discordId, $banAppeals, 'currently permanently banned', $civ13);

            return 'This account needs to appeal an existing ban first.';
        }
        if (isset($civ13->softbanned[$ckey]) || isset($civ13->softbanned[$discordId])) {
            $this->flagAppealMember($member, $ckey, $discordId, $banAppeals, 'currently under investigation', $civ13);

            return 'This account is currently under investigation.';
        }
        if ($lookupFn('discord', $discordId)) {
            if (($guildMember = $this->discord?->guilds?->get('id', $this->guildId)?->members?->get('id', $discordId))
                && ! $guildMember->roles->has($this->roleIds['Verified'])) {
                $civ13->replaceDiscordRoles($guildMember, [$this->roleIds['Verified']], "approveme join $ckey");
            }

            return 'You are already verified!';
        }
        if ($lookupFn('ss13', $ckey)) {
            return "`$ckey` is already verified! If this is your account, contact <@{$this->technicianId}> to delete this entry.";
        }

        return null;
    }

    public function ageCheck(string $ckey, string $discordId, Civ13 $civ13): ?string
    {
        if (! $age = $civ13->getByondAge($ckey)) {
            return "Byond account `$ckey` either does not exist or the website can't be reached! Please contact the CTO for assistance.";
        }
        if (! isset($civ13->permitted[$ckey]) && ! $civ13->checkByondAge($age)) {
            $reason = "Byond account `$ckey` does not meet the requirements to be approved. ($age)";
            $civ13->ban(['ckey' => $ckey, 'duration' => '999 years', 'reason' => $reason], null, null, true);
            $banAppeals = isset($this->channelIds['ban_appeals'])
                ? $this->discord?->getChannel($this->channelIds['ban_appeals'])
                : null;
            if ($banAppeals) {
                $civ13->then(
                    $civ13->startForumThread($banAppeals, "`$ckey`'s Ban Appeal", "<@$discordId>, your Byond account `$ckey` is currently permanently banned for being too new to be automatically approved. Please follow the posting guidelines and appeal your ban here.")
                        ->then(fn (Thread $thread): ?PromiseInterface => ($user = $this->discord?->users?->get('id', $discordId)) ? $thread->addMember($user) : null)
                );
            }
            if (isset($this->channelIds['staff_bot']) && $channel = $this->discord?->getChannel($this->channelIds['staff_bot'])) {
                $civ13->sendMessage($channel, "<@&{$this->roleIds['Ambassador']}>, Byond account `$ckey` was too new to complete the automatic verification process! Please investigate using the `ckeyinfo` command and manually approve if they should be allowed to bypass the requirements.");
            }

            return $reason;
        }

        return null;
    }

    public function reviewCheck(string $ckey, Civ13 $civ13): ?string
    {
        $ckeyinfo = $civ13->ckeyinfo($ckey);
        if ($ckeyinfo['verification_unavailable'] ?? false) {
            return 'Verification is temporarily unavailable. Please try again in a few minutes.';
        }
        if (($ckeyinfo['altbanned'] || count($ckeyinfo['discords']) > 1) && ! isset($civ13->permitted[$ckey])) {
            if (isset($this->channelIds['staff_bot']) && $channel = $this->discord?->getChannel($this->channelIds['staff_bot'])) {
                $civ13->sendMessage($channel, "<@&{$this->roleIds['Ambassador']}>, {$ckey} has been flagged as needing additional review. Please `permit` the ckey after reviewing if they should be allowed to complete the verification process.");
            }

            return "Your ckey `{$ckey}` has been flagged as needing additional review. Please wait for a staff member to assist you.";
        }

        return null;
    }

    /** @return array{ok: bool, message: string, token?: string} */
    public function linkFromPage(
        string $ckey,
        string $discordId,
        bool $check,
        bool $vouched,
        CollectionInterface $pending,
        CollectionInterface $provisional,
        CollectionInterface $verified,
        callable $lookupFn,
        callable $seenFn,
        callable $generateTokenFn,
        callable $checkTokenFn,
        callable $processInGameFn,
        ?callable $isMemberFn = null,
        ?array &$pageChecks = null,
    ): array {
        $no = static fn (string $message): array => ['ok' => false, 'message' => $message];
        if (! $ckey = Civ13::sanitizeInput($ckey)) {
            return $no('That is not a BYOND name.');
        }
        $item = $lookupFn('discord', $discordId);
        if ($item && $provisional->get('discord', $discordId) && ! $verified->get('discord', $discordId)) {
            return $no("{$item['ss13']} is waiting to be linked, because the website that keeps the links can't be reached. Try again later.");
        }
        if ($item) {
            return ['ok' => true, 'message' => "Your Discord account is already linked to {$item['ss13']}."];
        }
        if ($lookupFn('ss13', $ckey)) {
            return $no("$ckey is already linked to another Discord account. If it is yours, ask staff for help.");
        }
        $isMember = $isMemberFn !== null
            ? (bool) $isMemberFn($discordId)
            : (bool) $this->discord?->guilds?->get('id', $this->guildId)?->members?->get('id', $discordId);
        if (! $isMember) {
            return $no('Join the Civ13 Discord server first.');
        }
        if (! $vouched && ! $seenFn($ckey)) {
            return $no("$ckey has never been on our servers. Join the game with it once, then try again.");
        }
        $item = $pending->get('discord', $discordId);
        if (! $check || ! $item || $item['ss13'] !== $ckey) {
            return ['ok' => false, 'message' => $check ? 'Your last code ran out. Use this one.' : '', 'token' => $generateTokenFn($ckey, $discordId)];
        }
        $checks = &$this->pageChecks;
        if ($pageChecks !== null) {
            $checks = &$pageChecks;
        }
        if (time() - ($checks[$discordId] ?? 0) < self::PAGE_CHECK_WAIT) {
            return $no('Wait a few seconds before you check again.') + ['token' => $item['token']];
        }
        $checks = array_filter($checks, static fn (int $at): bool => time() - $at < self::PAGE_CHECK_WAIT);
        $checks[$discordId] = time();
        if (! $checkTokenFn($discordId)) {
            return $no("The code isn't in $ckey's BYOND profile yet. Save it as the description there, then check again.") + ['token' => $item['token']];
        }
        $result = $processInGameFn($ckey, $discordId);

        return $result['success']
            ? ['ok' => true, 'message' => "Verified! $ckey is now linked to your Discord account. The game learns this within a few minutes."]
            : $no(VerifierIndex::plainMessage($result['error']));
    }

    /** @return array{ok: bool, message: string} */
    public function redeemInGame(
        string $ckey,
        mixed $code,
        InGameVerification $inGame,
        callable $processInGameFn,
        ?callable $discordNameFn = null,
    ): array {
        if (! $ckey = Civ13::sanitizeInput($ckey)) {
            return ['ok' => false, 'message' => 'Guest accounts cannot be verified. Sign in to BYOND first.'];
        }
        if ($inGame->locked($ckey)) {
            return ['ok' => false, 'message' => 'Too many wrong codes. Wait ten minutes, then run /civ verify in Discord for a new code.'];
        }
        if (! $discordId = $inGame->consume($ckey, is_string($code) ? $code : '')) {
            return ['ok' => false, 'message' => 'That code is wrong or has expired. Run /civ verify in Discord and click Get in-game code for a new one.'];
        }
        $result = $processInGameFn($ckey, $discordId);
        if ($result['success']) {
            $name = $discordNameFn !== null
                ? (string) $discordNameFn($discordId)
                : VerifierIndex::discordName($this->discord, $discordId);

            return ['ok' => true, 'message' => "Verified! $ckey is now linked to $name on Discord. Your Discord roles update now; the game picks the link up within a few minutes."];
        }

        return ['ok' => false, 'message' => VerifierIndex::plainMessage($result['error'])];
    }

    public function profileInstruction(string $ckey, string $token): string
    {
        return 'Login to your profile at ' . Byond::PROFILE . ' and enter this token as your description: `' . $token . PHP_EOL . '`Use the command again once this process has been completed.' . PHP_EOL
            . 'Or skip the profile step: run `/civ verify` without a ckey and click **Get in-game code**, then use **Verify Discord** in the game\'s OOC tab.';
    }

    private function flagAppealMember(?Member $member, string $ckey, string $discordId, mixed $banAppeals, string $reason, Civ13 $civ13): void
    {
        if ($member && ! $member->roles->has($this->roleIds['Permabanished'])) {
            $civ13->addDiscordRole($member, $this->roleIds['Permabanished'], "permabancheck $ckey");
        }
        if ($banAppeals) {
            $civ13->then(
                $civ13->startForumThread($banAppeals, "`$ckey`'s Ban Appeal", "<@$discordId>, your Byond account `$ckey` is {$reason}. Please follow the posting guidelines and appeal your ban here.")
                    ->then(fn (Thread $thread): ?PromiseInterface => ($user = $this->discord?->users?->get('id', $discordId)) ? $thread->addMember($user) : null)
            );
        }
    }
}
