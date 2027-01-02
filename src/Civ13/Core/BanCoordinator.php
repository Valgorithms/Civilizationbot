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

namespace Civ13\Core;

use Civ13\Civ13;
use Civ13\GameServer;
use Civ13\Verifier;
use Discord\Discord;
use Psr\Log\LoggerInterface;
use React\Cache\CacheInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;

/**
 * Coordinates ban, unban, bancheck, permabancheck, parole, permit, softban,
 * and panic-bunker operations across enabled GameServers.
 */
final class BanCoordinator
{
    public function __construct(
        private readonly ?Discord $discord,
        private readonly ?LoggerInterface $logger,
        private readonly ?LoopInterface $loop,
        private readonly DiscordRoleService $roles,
        private readonly DiscordMessagingService $messaging,
        private readonly \Closure $onRejectedDefault,
        private readonly string $guildId,
        private readonly string $discordFormatted,
    ) {
    }

    /**
     * @param array<GameServer> $enabledServers
     * @param array<string, mixed> $roleIds
     * @param array<string, mixed> $channelIds
     * @param array<string, TimerInterface> &$timers
     */
    public function runBancheckTimer(
        array $enabledServers,
        ?Verifier $verifier,
        array $roleIds,
        array $channelIds,
        bool $canWriteRoles,
        array &$timers,
        callable $reschedule,
        callable $bancheckFn,
    ): TimerInterface|false {
        if ($verifier !== null && ($verifier->readOnly ?? false)) {
            return false;
        }
        if ($enabledServers === []) {
            return false;
        }
        $hasBanFile = false;
        foreach ($enabledServers as $gameserver) {
            $path = $gameserver->basedir . Civ13::bans;
            if (! @file_exists($path) || ! @touch($path)) {
                $this->logger->warning("unable to open `$path`");
                continue;
            }
            $hasBanFile = true;
        }
        if (! $hasBanFile) {
            return false;
        }
        if (! $this->executeBancheckPass($enabledServers, $verifier, $roleIds, $channelIds, $canWriteRoles, $timers, $bancheckFn)) {
            return false;
        }
        if (! isset($timers['bancheck_timer']) || ! $timers['bancheck_timer'] instanceof TimerInterface) {
            $timers['bancheck_timer'] = $this->loop->addPeriodicTimer(43200, $reschedule);
        }

        return $timers['bancheck_timer'];
    }

    /**
     * @param array<GameServer> $enabledServers
     * @param array<string, mixed> $roleIds
     * @param array<string, mixed> $channelIds
     * @param array<string, TimerInterface> &$timers
     */
    private function executeBancheckPass(
        array $enabledServers,
        ?Verifier $verifier,
        array $roleIds,
        array $channelIds,
        bool $canWriteRoles,
        array &$timers,
        callable $bancheckFn,
    ): bool {
        $cancel = function () use (&$timers): bool {
            if (isset($timers['bancheck_timer']) && $timers['bancheck_timer'] instanceof TimerInterface) {
                $this->loop->cancelTimer($timers['bancheck_timer']);
            }
            unset($timers['bancheck_timer']);

            return false;
        };
        if ($verifier === null) {
            return $cancel();
        }
        if ($cacheConfig = $this->discord->getCacheConfig()) {
            $interface = $cacheConfig->interface;
            $this->logger->info('Cache type: ' . get_class($interface));
            if ($interface instanceof CacheInterface) {
                $this->logger->info('Redis cache is being used, cancelling periodic banchecks.');

                return $cancel();
            }
        }

        $this->logger->debug('Running periodic bancheck...');
        foreach ($enabledServers as $gameserver) {
            $gameserver->cleanupLogs();
        }
        if (isset($roleIds['Banished'], $roleIds['Permabanished']) && $guild = $this->discord->guilds->get('id', $this->guildId)) {
            $verifiedItems = $verifier->getVerifiedMemberItems();
            foreach ($guild->members as $member) {
                if (! $item = $verifiedItems->get('discord', $member->id)) {
                    continue;
                }
                if (! isset($item['ss13'])) {
                    continue;
                }
                $banned = $bancheckFn($item['ss13'], true, false);
                if ($banned && ! ($member->roles->has($roleIds['Banished']) || $member->roles->has($roleIds['Permabanished']))) {
                    if ($canWriteRoles) {
                        $member->addRole($roleIds['Banished'], 'bancheck timer');
                    }
                    if (isset($channelIds['staff_bot']) && $channel = $this->discord->getChannel($channelIds['staff_bot'])) {
                        $this->messaging->sendMessage($channel, "Added the banished role to $member.");
                    }
                } elseif (! $banned && ($member->roles->has($roleIds['Banished']) || $member->roles->has($roleIds['Permabanished']))) {
                    if ($canWriteRoles) {
                        $member->removeRole($roleIds['Banished'], 'bancheck timer');
                        $member->removeRole($roleIds['Permabanished'], 'bancheck timer');
                    }
                    if (isset($channelIds['staff_bot']) && $channel = $this->discord->getChannel($channelIds['staff_bot'])) {
                        $this->messaging->sendMessage($channel, "Removed the banished role from $member.");
                    }
                }
            }
        }
        $this->logger->debug('Periodic bancheck complete.');

        return true;
    }

    /**
     * @param array<GameServer>    $enabledServers
     * @param array<string, mixed> $roleIds
     */
    public function bancheck(
        string $ckey,
        array $enabledServers,
        ?Verifier $verifier,
        array $roleIds,
        bool $canWriteRoles,
        bool $bypass = false,
        bool $useCache = false,
    ): bool {
        if (! $ckey = Civ13::sanitizeInput($ckey)) {
            return false;
        }
        $banned = false;
        foreach ($enabledServers as $gameserver) {
            if ($gameserver->bancheck($ckey, false, $useCache)) {
                $banned = true;
                break;
            }
        }
        if ($bypass || ! $canWriteRoles || $verifier === null || ! $member = $verifier->getVerifiedMember($ckey)) {
            return $banned;
        }
        if ($banned && ! $member->roles->has($roleIds['Banished']) && ! $member->roles->has($roleIds['Admin'])) {
            $member->addRole($roleIds['Banished'], "bancheck ($ckey)");
        } elseif (! $banned && $member->roles->has($roleIds['Banished'])) {
            $member->removeRole($roleIds['Banished'], "bancheck ($ckey)");
        }

        return $banned;
    }

    /**
     * @param array<GameServer>    $enabledServers
     * @param array<string, mixed> $roleIds
     */
    public function permabancheck(
        string $ckey,
        array $enabledServers,
        ?Verifier $verifier,
        array $roleIds,
        bool $canWriteRoles,
        bool $bypass = false,
    ): bool {
        if (! $ckey = Civ13::sanitizeInput($ckey)) {
            return false;
        }
        $permabanned = false;
        foreach ($enabledServers as $gameserver) {
            if ($gameserver->permabancheck($ckey)) {
                $permabanned = true;
                break;
            }
        }
        if ($bypass || ! $canWriteRoles || $verifier === null || ! $member = $verifier->getVerifiedMember($ckey)) {
            return $permabanned;
        }
        if ($permabanned && ! $member->roles->has($roleIds['Permabanished']) && ! $member->roles->has($roleIds['Admin'])) {
            $member->setRoles([$roleIds['Banished'], $roleIds['Permabanished']], "permabancheck ($ckey)");
        } elseif (! $permabanned && $member->roles->has($roleIds['Permabanished'])) {
            $member->removeRole($roleIds['Permabanished'], "permabancheck ($ckey)");
        }

        return $permabanned;
    }

    /**
     * @param array<GameServer>    $enabledServers
     * @param array<string, mixed> $roleIds
     */
    public function ban(
        array $array,
        array $enabledServers,
        ?Verifier $verifier,
        array $roleIds,
        bool $canWriteRoles,
        callable $banAccountFn,
        ?string $admin = null,
        string|int|null $server = null,
        bool $permanent = false,
    ): string {
        if (! isset($array['ckey'])) {
            return 'You must specify a ckey to ban.';
        }
        if (! is_numeric($array['ckey']) && ! is_string($array['ckey'])) {
            return 'The ckey must be a Byond username or Discord ID.';
        }
        if (! isset($array['duration'])) {
            return 'You must specify a duration to ban for.';
        }
        if ($array['duration'] === '999 years') {
            $permanent = true;
        }
        if (! isset($array['reason'])) {
            return 'You must specify a reason for the ban.';
        }
        $array['ckey'] = Civ13::sanitizeInput($array['ckey']);
        if (is_numeric($array['ckey'])) {
            if (! $account = $banAccountFn($array['ckey'])) {
                return "Unable to find a ckey for <@{$array['ckey']}>. Please use the ckey instead of the Discord ID.";
            }
            $array['ckey'] = $account;
        }
        if ($canWriteRoles && $verifier !== null && $member = $verifier->getVerifiedMember($array['ckey'])) {
            if (! $member->roles->has($roleIds['Banished'])) {
                $reasonText = "Banned for {$array['duration']} with the reason {$array['reason']}";
                if (! $permanent) {
                    $member->addRole($roleIds['Banished'], $reasonText);
                } else {
                    $member->setRoles([$roleIds['Banished'], $roleIds['Permabanished']], $reasonText);
                }
            }
        }
        $return = '';
        if ($server === null) {
            foreach ($enabledServers as $gameserver) {
                $return .= $gameserver->ban($array, $admin, $permanent);
            }
        } elseif (isset($enabledServers[$server])) {
            $return .= $enabledServers[$server]->ban($array, $admin, $permanent);
        } else {
            $return .= 'Invalid server specified for ban.';
        }

        return $return;
    }

    /**
     * @param array<GameServer> $enabledServers
     */
    public function unban(string $ckey, array $enabledServers, ?string $admin = null, string|array|null $gameserver = null): PromiseInterface
    {
        $keys = $gameserver === null ? array_keys($enabledServers) : (is_array($gameserver) ? $gameserver : [$gameserver]);
        foreach ($keys as $key) {
            if (! is_string($key) || ! isset($enabledServers[$key])) {
                return reject(new \InvalidArgumentException('Invalid server specified for unban.'));
            }
        }

        return \React\Promise\all(array_map(static fn ($key) => $enabledServers[$key]->unban($ckey, $admin), $keys));
    }

    /**
     * @param array<GameServer>   $enabledServers
     * @param array<string, bool> &$panicBans
     */
    public function panicBan(string $ckey, array $enabledServers, array &$panicBans, JsonStateStore $store, callable $bancheckFn): void
    {
        if (! $bancheckFn($ckey, true)) {
            foreach ($enabledServers as $gameserver) {
                if (! $gameserver->panic_bunker) {
                    continue;
                }
                $gameserver->ban([
                    'ckey' => $ckey,
                    'duration' => '1 hour',
                    'reason' => "The server is currently restricted. You must come to Discord and link your byond account before you can play: {$this->discordFormatted}",
                ]);
                $panicBans[$ckey] = true;
            }
            $store->save('panic_bans.json', $panicBans, true);
        }
    }

    /**
     * @param array<GameServer>   $enabledServers
     * @param array<string, bool> &$panicBans
     */
    public function panicUnban(string $ckey, array $enabledServers, array &$panicBans, JsonStateStore $store): void
    {
        $servers = array_filter($enabledServers, static fn (GameServer $server): bool => $server->panic_bunker);
        if ($servers === []) {
            return;
        }
        \React\Promise\all(array_map(static fn (GameServer $server) => $server->unban($ckey), $servers))->then(
            function () use ($ckey, &$panicBans, $store): void {
                $previous = $panicBans;
                unset($panicBans[$ckey]);
                if (! $store->save('panic_bans.json', $panicBans, true)) {
                    $panicBans = $previous;
                    throw new \RuntimeException('Unable to persist panic unban.');
                }
            }
        )->then(null, $this->onRejectedDefault);
    }
}
