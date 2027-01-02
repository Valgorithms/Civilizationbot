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

namespace Civ13\Command;

use Byond\Byond;
use Civ13\Character\CharacterRecords;
use Civ13\Civ13;
use Civ13\Exceptions\VerifierException;
use Civ13\GameGroupSwitch;
use Civ13\InGameVerification;
use Civ13\MessageCommand\Commands\Civ14Verify;
use Civ13\Panels;
use Civ13\World\AgentBridge;
use Civ13\World\FortressPlay;
use Civ13\World\PlayerHelp;
use Civ13\World\WorldStatus;
use Discord\Discord;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

use function React\Promise\all;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Builds the injected operation maps for `/civ` and `/civstaff` actions from a live {@see Civ13} instance.
 */
final class StaffOpsFactory
{
    /** @return array<string, string> Game server key => name, Civ13 and SS14. */
    public static function serverNames(Civ13 $civ13): array
    {
        $names = [];
        foreach ([...array_values($civ13->enabled_gameservers ?? []), ...array_values($civ13->civ14_enabled_gameservers ?? [])] as $server) {
            if (isset($server->key)) {
                $names[(string) $server->key] = (string) ($server->name ?? $server->key);
            }
        }

        return $names;
    }

    /** @return list<array{key: string, name: string}> */
    public static function civ13Servers(Civ13 $civ13): array
    {
        $out = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (isset($server->key) && is_string($server->key) && $server->key !== '') {
                $out[] = ['key' => $server->key, 'name' => (string) ($server->name ?? $server->key)];
            }
        }

        return $out;
    }

    public static function charactersFor(Civ13 $civ13, string $discordId): PromiseInterface
    {
        return self::groupRoot($civ13)->then(static function (?string $root) use ($civ13, $discordId): PromiseInterface {
            if (! $root) {
                throw new \InvalidArgumentException("Character cards aren't available on this bot.");
            }
            $ckey = self::lookupCkey($civ13, 'discord', $discordId);
            $found = CharacterRecords::validCkey($ckey) ? resolve($ckey) : CharacterRecords::accountCkey($root, $discordId);

            return $found->then(static function (?string $resolved) use ($root): PromiseInterface {
                if (! $resolved) {
                    throw new \InvalidArgumentException("Your Discord account isn't linked to a game account yet. Use Verify Discord in game, or `/civ verify`.");
                }

                return CharacterRecords::slots($root, $resolved)->then(static fn (array $slots): array => ['ckey' => $resolved, 'slots' => $slots]);
            });
        });
    }

    public static function playerHelp(Civ13 $civ13): PlayerHelp
    {
        $help = new PlayerHelp($civ13->loop, static fn (): array => self::groupFiles($civ13), getenv('PLAYER_HELP_SPOOL') ?: null);
        $help->useContext(static fn (): PromiseInterface => self::groupRoot($civ13)
            ->then(static fn (?string $root) => $root ? WorldStatus::read($root) : null)
            ->then(static fn (?array $world) => PlayerHelp::liveContext($world, self::helpServers($civ13), time())));

        return $help;
    }

    /** @return list<array{name: string, players: int, play: ?string}> */
    private static function helpServers(Civ13 $civ13): array
    {
        $servers = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            $servers[] = ['name' => (string) $server->name, 'players' => count((array) ($server->players ?? [])), 'play' => $server->playLink?->url];
        }

        return $servers;
    }

    /** @return list<string> */
    public static function groupFiles(Civ13 $civ13): array
    {
        $files = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            foreach (['regionGroupFile', 'shardGroupFile'] as $method) {
                if (method_exists($server, $method) && ($file = (string) $server->{$method}()) !== '') {
                    $files[] = $file;
                }
            }
        }

        return array_values(array_unique($files));
    }

    public static function groupRoot(Civ13 $civ13): PromiseInterface
    {
        $files = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'regionGroupFile') && ($file = (string) $server->regionGroupFile()) !== '') {
                $files[] = $file;
            }
        }

        return self::firstValidRoot($files);
    }

    public static function hasFortressServer(Civ13 $civ13): bool
    {
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'game') && $server->game() === 'ps13') {
                return true;
            }
            if (method_exists($server, 'alternateGroupFile') && ($file = (string) $server->alternateGroupFile()) !== '') {
                $group = GameGroupSwitch::read($file);
                if ($group !== null && GameGroupSwitch::game($group) === 'ps13') {
                    return true;
                }
            }
        }

        return false;
    }

    public static function fortressGroupRoot(Civ13 $civ13): PromiseInterface
    {
        $files = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'game') && $server->game() === 'ps13') {
                foreach (['ipcGroupFile', 'shardGroupFile', 'regionGroupFile'] as $method) {
                    if (method_exists($server, $method) && ($file = (string) $server->{$method}()) !== '') {
                        $files[] = $file;
                    }
                }
            }
        }
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'alternateGroupFile') && ($file = (string) $server->alternateGroupFile()) !== '') {
                $files[] = $file;
            }
        }

        return self::firstValidRoot(array_values(array_unique($files)));
    }

    public static function fortressLobbyDir(Civ13 $civ13): ?string
    {
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'game') && $server->game() === 'ps13' && is_string($server->basedir ?? null) && $server->basedir !== '') {
                return $server->basedir;
            }
        }

        return null;
    }

    public static function fortressPlay(Civ13 $civ13): FortressPlay
    {
        $root = static fn (): PromiseInterface => self::fortressGroupRoot($civ13);
        $bridge = AgentBridge::create($civ13->loop, $root);

        return FortressPlay::create(
            $civ13->loop,
            $bridge,
            $root,
            static fn (): ?string => self::fortressLobbyDir($civ13),
            static function (string $discordId) use ($civ13): ?string {
                try {
                    $ckey = ($civ13->verifier ?? null)?->get('discord', $discordId)['ss13'] ?? null;
                } catch (\Throwable) {
                    return null;
                }

                return is_string($ckey) ? $ckey : null;
            }
        );
    }

    public static function staffPanelOps(Civ13 $civ13): array
    {
        return [
            'servers' => static function () use ($civ13): array {
                $out = [];
                foreach ($civ13->enabled_gameservers as $server) {
                    $status = $server->refreshLocalServerStatus();
                    $out[] = [
                        'key' => (string) $server->key,
                        'name' => (string) $server->name,
                        'status' => \Civ13\GameServer::statusLabel($status),
                        'host' => (string) ($server->host ?? 'Unavailable'),
                        'players' => (int) $server->localServerPlayerCount(),
                        'gaia' => $server->hasGaiaHost(),
                    ];
                }

                return $out;
            },
            'maps' => static function () use ($civ13): array {
                $path = ($civ13->gitdir ?? '') . Civ13::maps;
                if (! is_file($path) || ! ($raw = @file_get_contents($path))) {
                    return [];
                }

                return Panels::parseMaps($raw);
            },
            'panic_bunker' => static fn (): bool => (bool) ($civ13->panic_bunker ?? false),
            'can_control' => static fn (?Member $member): bool => $member !== null && CommandService::memberHasRank($civ13->role_ids ?? [], $member, ['Owner', 'Chief Technical Officer', 'Ambassador', 'Admin']),
            'lifecycle' => static function (string $key, string $method) use ($civ13): PromiseInterface {
                $server = $civ13->enabled_gameservers[$key] ?? null;
                if ($server === null || ! in_array($method, ['Host', 'Restart', 'Kill'], true)) {
                    return reject(new \RuntimeException("Server `$key` is not available."));
                }

                return resolve(null)->then(static fn () => $server->{$method}(null, true));
            },
            'map_swap' => static function (string $key, string $map, string $actor) use ($civ13): PromiseInterface {
                $server = $civ13->enabled_gameservers[$key] ?? null;
                if ($server === null) {
                    return reject(new \RuntimeException("Server `$key` is not available."));
                }

                return resolve(null)->then(static fn () => $server->MapSwap($map, $actor));
            },
            'toggle_bunker' => static fn (): bool => $civ13->panic_bunker = ! ($civ13->panic_bunker ?? false),
            'refresh_admins' => static fn (): PromiseInterface => resolve(null)->then(static fn () => $civ13->adminlistUpdate()),
            'sync_bans' => static function () use ($civ13): PromiseInterface {
                $promises = [];
                foreach ($civ13->enabled_gameservers as $server) {
                    $promises[] = $server->banlog_update();
                }

                return all($promises);
            },
            'fix_roles' => static fn (): PromiseInterface => method_exists($civ13, 'fixroles') ? resolve($civ13->fixroles()) : resolve(null),
        ];
    }

    public static function staffPlayerOps(Civ13 $civ13): array
    {
        return [
            'inspect' => static fn (string $query): ?array => self::inspectPlayer($civ13, $query),
            'centcom' => static function (string $ckey): array {
                $raw = Byond::bansearch_centcom($ckey, false);
                if (! is_string($raw) || $raw === '' || ! is_array($decoded = json_decode($raw, true))) {
                    return ['status' => 'error', 'entries' => [], 'raw' => is_string($raw) && $raw !== '' ? $raw : null];
                }
                if ($decoded === []) {
                    return ['status' => 'empty', 'entries' => [], 'raw' => $raw];
                }
                $entries = [];
                foreach ($decoded as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $entries[] = [
                        'server' => (string) ($row['server'] ?? $row['sourceName'] ?? $row['serverName'] ?? 'Unknown'),
                        'reason' => (string) ($row['reason'] ?? ''),
                        'bannedOn' => (string) ($row['bannedOn'] ?? $row['date'] ?? ''),
                        'expires' => (string) ($row['expires'] ?? $row['expiration'] ?? ''),
                        'active' => (bool) ($row['active'] ?? false),
                    ];
                }

                return ['status' => $entries === [] ? 'empty' : 'ok', 'entries' => $entries, 'raw' => $raw];
            },
            'toggle_parole' => static function (string $ckey, string $staffId, bool $enable) use ($civ13): string {
                $civ13->paroleCkey($ckey, $staffId, $enable);
                $admin = $staffId;
                try {
                    $staffItem = ($civ13->verifier ?? null)?->getVerifiedItem($staffId);
                    if (is_array($staffItem) && ! empty($staffItem['ss13'])) {
                        $admin = (string) $staffItem['ss13'];
                    }
                    if ($civ13->canWriteDiscordRoles() && ($member = ($civ13->verifier ?? null)?->getVerifiedMember($ckey))) {
                        $roleId = $civ13->role_ids['Paroled'] ?? null;
                        if ($roleId) {
                            if ($enable && ! $member->roles->has($roleId)) {
                                $civ13->addDiscordRole($member, $roleId, "`{$admin}` paroled `{$ckey}`");
                            } elseif (! $enable && $member->roles->has($roleId)) {
                                $civ13->removeDiscordRole($member, $roleId, "`{$admin}` released `{$ckey}`");
                            }
                        }
                    }
                    $logChannelId = $civ13->channel_ids['parole_logs'] ?? null;
                    if ($logChannelId && ($channel = $civ13->discord->getChannel($logChannelId))) {
                        $verb = $enable ? 'placed on parole' : 'released from parole';
                        $channel->sendMessage("`{$ckey}` has been {$verb} by `{$admin}` (<@{$staffId}>).");
                    }
                } catch (\Throwable) {
                }

                return $enable ? "`{$ckey}` has been placed on parole." : "`{$ckey}` has been released from parole.";
            },
            'toggle_permit' => static function (string $ckey, bool $enable) use ($civ13): string {
                $civ13->permitCkey($ckey, $enable);

                return $enable ? "`{$ckey}` is now permitted to bypass BYOND account restrictions." : "Permit revoked for `{$ckey}`.";
            },
            'unban' => static fn (string $ckey, string $staffName): PromiseInterface => $civ13->unban($ckey, $staffName),
        ];
    }

    public static function staffLogsOps(Civ13 $civ13): array
    {
        $resolvePath = static function (string $serverKey, array $segments) use ($civ13): ?string {
            $server = $civ13->enabled_gameservers[$serverKey] ?? null;
            if ($server === null || ! isset($server->basedir)) {
                return null;
            }
            $baseReal = realpath($server->basedir . Civ13::log_basedir);
            if ($baseReal === false || ! is_dir($baseReal)) {
                return null;
            }
            $path = $baseReal;
            foreach ($segments as $seg) {
                if (! is_string($seg) || ! Actions\StaffLogs::validSegment($seg)) {
                    return null;
                }
                $path .= DIRECTORY_SEPARATOR . $seg;
            }
            $targetReal = realpath($path);
            if ($targetReal === false) {
                return null;
            }

            return ($targetReal === $baseReal || str_starts_with($targetReal, $baseReal . DIRECTORY_SEPARATOR)) ? $targetReal : null;
        };

        return [
            'servers' => static fn (): array => self::civ13Servers($civ13),
            'list' => static function (string $serverKey, array $segments) use ($resolvePath): array {
                $dir = $resolvePath($serverKey, $segments);
                if ($dir === null || ! is_dir($dir)) {
                    return ['dirs' => [], 'files' => []];
                }
                $dirs = $files = [];
                foreach (array_diff(@scandir($dir) ?: [], ['.', '..']) as $entry) {
                    if (! Actions\StaffLogs::validSegment($entry)) {
                        continue;
                    }
                    $full = $dir . DIRECTORY_SEPARATOR . $entry;
                    if (is_dir($full)) {
                        $dirs[] = $entry;
                    } elseif (is_file($full)) {
                        $files[] = $entry;
                    }
                }
                rsort($dirs, SORT_NATURAL | SORT_FLAG_CASE);
                rsort($files, SORT_NATURAL | SORT_FLAG_CASE);

                return ['dirs' => $dirs, 'files' => $files];
            },
            'read_file' => static function (string $serverKey, array $segments) use ($resolvePath): ?array {
                if ($segments === [] || ($file = $resolvePath($serverKey, $segments)) === null || ! is_file($file) || ! is_readable($file)) {
                    return null;
                }
                $maxBytes = 8 * 1024 * 1024;
                $size = @filesize($file);
                if (($fh = @fopen($file, 'rb')) === false) {
                    return null;
                }
                try {
                    if (is_int($size) && $size > $maxBytes) {
                        fseek($fh, -$maxBytes, SEEK_END);
                    }
                    $bytes = (string) stream_get_contents($fh, $maxBytes);
                } finally {
                    fclose($fh);
                }

                return ['name' => basename($file), 'bytes' => $bytes];
            },
        ];
    }

    public static function staffListsOps(Civ13 $civ13): array
    {
        return [
            'servers' => static function () use ($civ13): array {
                $out = [];
                foreach ($civ13->enabled_gameservers ?? [] as $server) {
                    $admins = $server->listadmins();
                    $bans = $server->listbans();
                    $out[] = [
                        'key' => (string) $server->key,
                        'name' => (string) ($server->name ?: $server->key),
                        'admins' => is_string($admins) && $admins !== '' ? $admins : null,
                        'bans' => is_string($bans) && $bans !== '' ? $bans : null,
                    ];
                }

                return $out;
            },
            'verified_count' => static function () use ($civ13): int {
                try {
                    return isset($civ13->verifier, $civ13->verifier->verified) ? $civ13->verifier->verified->count() : 0;
                } catch (\Throwable) {
                    return 0;
                }
            },
        ];
    }

    public static function verifyOps(Civ13 $civ13): array
    {
        return [
            'status' => static function (string $userId, ?Member $member) use ($civ13): array {
                $entry = self::safeVerifierGet($civ13, 'discord', $userId);
                $civ13Ckey = (is_array($entry) && is_string($entry['ss13'] ?? null) && trim($entry['ss13']) !== '') ? trim($entry['ss13']) : null;
                $verifiedRoleId = $civ13->role_ids['Verified'] ?? null;
                $civ13Role = $member !== null && is_string($verifiedRoleId) && $verifiedRoleId !== '' && self::memberHasRoleId($civ13, $member, 'Verified', $verifiedRoleId);

                $ss14RoleId = $civ13->role_ids['SS14 Verified'] ?? null;
                $ss14Available = isset($civ13->ss14verifier) && is_string($ss14RoleId) && $ss14RoleId !== '';
                $ss14Linked = false;
                $ss14Steps = ['discord' => false, 'ss14' => false, 'medal' => false];
                $dwaUrl = $ss14Url = '';

                if ($ss14Available) {
                    $civ14Cmd = new Civ14Verify($civ13);
                    $dwaUrl = $civ14Cmd->dwaOAuthUrl();
                    $ss14Url = $civ14Cmd->ss14OAuthUrl();
                    $hasSs14Role = $member !== null && self::memberHasRoleId($civ13, $member, 'SS14 Verified', $ss14RoleId);
                    $inEndpoint = false;
                    try {
                        $inEndpoint = $civ13->ss14verifier->getEndpoint()->getIndex($userId) !== false;
                    } catch (\Throwable) {
                    }
                    $ss14Linked = $hasSs14Role || ($member === null && $inEndpoint);
                    if (! $ss14Linked) {
                        $ss14Steps = $inEndpoint ? ['discord' => true, 'ss14' => true, 'medal' => true] : $civ14Cmd->stepsFor($userId);
                    }
                }

                $softbanned = isset($civ13->softbanned[$userId]) || ($civ13Ckey !== null && isset($civ13->softbanned[$civ13Ckey]));

                return [
                    'civ13_ckey' => $civ13Ckey,
                    'civ13_role' => $civ13Role,
                    'ss14_linked' => $ss14Linked,
                    'ss14_available' => $ss14Available,
                    'read_only' => (bool) ($civ13->verifier->readOnly ?? false),
                    'softbanned' => $softbanned,
                    'dwa_url' => $dwaUrl,
                    'ss14_url' => $ss14Url,
                    'ss14_steps' => $ss14Steps,
                ];
            },
            'issue_code' => static function (string $userId) use ($civ13): string {
                if (! isset($civ13->verifier, $civ13->verifier->inGame)) {
                    throw new \RuntimeException('In-game verification is not available right now.');
                }

                return InGameVerification::codeMessage($civ13->verifier->inGame->issue($userId));
            },
            'restore_civ13_role' => static function (?Member $member, string $ckey) use ($civ13): PromiseInterface {
                $roleId = $civ13->role_ids['Verified'] ?? null;
                if ($member === null || ! is_string($roleId) || $roleId === '') {
                    return reject(new \RuntimeException('Verified role is unavailable.'));
                }

                return $civ13->replaceDiscordRoles($member, [$roleId], "civ verify {$ckey}");
            },
            'process_byond' => static function (string $ckey, string $userId, ?Member $member) use ($civ13): string {
                if (! isset($civ13->verifier)) {
                    return 'Verification is not available right now.';
                }
                $sanitized = Civ13::sanitizeInput($ckey);
                if ($sanitized === '') {
                    return 'Invalid ckey.';
                }
                if (isset($civ13->softbanned[$userId]) || isset($civ13->softbanned[$sanitized])) {
                    return 'This account is currently under investigation.';
                }

                return (string) $civ13->verifier->process($sanitized, $userId, $member);
            },
            'process_ss14' => static function (?Member $member) use ($civ13): PromiseInterface {
                if ($member === null) {
                    return resolve('Run `/civ verify` inside the Civ13 Discord server to complete SS14 verification.');
                }
                $roleId = $civ13->role_ids['SS14 Verified'] ?? null;
                $roleLabel = is_string($roleId) && $roleId !== '' ? '<@&' . $roleId . '>' : '**SS14 Verified**';
                if (isset($civ13->ss14verifier) && is_string($roleId) && $roleId !== '') {
                    try {
                        if ($civ13->ss14verifier->getEndpoint()->getIndex($member->id) !== false) {
                            return $civ13->addRoles($member, $roleId)->then(static fn (): string => 'You have been granted the ' . $roleLabel . ' role.');
                        }
                    } catch (\Throwable) {
                    }
                }

                return (new Civ14Verify($civ13))->processAsync($member, $roleLabel);
            },
        ];
    }

    public static function profileOps(Civ13 $civ13): array
    {
        return [
            'resolve' => static fn (string $callerId, ?string $query): ?array => self::resolveProfile($civ13, $callerId, $query),
            'servers' => static fn (): array => self::civ13Servers($civ13),
            'stats' => static function (string $ckey, string $serverKey) use ($civ13): array {
                $server = $civ13->enabled_gameservers[$serverKey] ?? null;
                $basedir = ($server !== null && isset($server->basedir) && is_string($server->basedir) && $server->basedir !== '') ? $server->basedir : null;
                $rankScore = $rankPos = null;
                $rankTotal = 0;
                $medals = [];
                $roundsPlayed = 0;

                if ($basedir !== null) {
                    $entries = self::readRankingEntries($basedir . Civ13::ranking_path);
                    $rankTotal = count($entries);
                    foreach ($entries as $i => $entry) {
                        if ($entry['ckey'] === $ckey) {
                            $rankScore = $entry['score'];
                            $rankPos = $i + 1;
                            break;
                        }
                    }
                    $medals = self::readMedals($basedir . Civ13::awards, $ckey);
                }
                if ($server !== null && method_exists($server, 'getRounds')) {
                    try {
                        $roundsPlayed = count($server->getRounds([$ckey]));
                    } catch (\Throwable) {
                    }
                }

                return [
                    'rank_score' => $rankScore,
                    'rank_position' => $rankPos,
                    'rank_total' => $rankTotal,
                    'medals' => $medals,
                    'rounds_played' => $roundsPlayed,
                    'activity_hours' => null,
                    'karma' => null,
                ];
            },
        ];
    }

    public static function leaderboardOps(Civ13 $civ13): array
    {
        return [
            'servers' => static fn (): array => self::civ13Servers($civ13),
            'entries' => static function (string $serverKey) use ($civ13): array {
                $server = $civ13->enabled_gameservers[$serverKey] ?? null;
                if ($server === null || ! isset($server->basedir) || ! is_string($server->basedir) || $server->basedir === '') {
                    return [];
                }

                return self::readRankingEntries($server->basedir . Civ13::ranking_path);
            },
            'caller_ckey' => static fn (string $userId): ?string => self::lookupCkey($civ13, 'discord', $userId) ?: null,
        ];
    }

    /** @return list<array{ckey: string, score: float}> */
    public static function readRankingEntries(string $path): array
    {
        if (! is_file($path) || ! ($fh = @fopen($path, 'r'))) {
            return [];
        }
        $byCkey = [];
        while (($line = fgets($fh, 4096)) !== false) {
            $fields = explode(';', trim($line));
            if (count($fields) !== 2 || ! is_numeric($fields[0]) || preg_match('/^[a-z0-9]{1,64}$/D', $fields[1]) !== 1) {
                continue;
            }
            $score = (float) $fields[0];
            $ckey = $fields[1];
            if (! isset($byCkey[$ckey]) || $score > $byCkey[$ckey]) {
                $byCkey[$ckey] = $score;
            }
        }
        fclose($fh);

        $entries = [];
        foreach ($byCkey as $ckey => $score) {
            $entries[] = ['ckey' => $ckey, 'score' => $score];
        }
        usort($entries, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp($a['ckey'], $b['ckey']));

        return $entries;
    }

    /** @return list<array{name: string, detail?: string, date?: string}> */
    public static function readMedals(string $path, string $ckey): array
    {
        if (! is_file($path) || ! ($fh = @fopen($path, 'r'))) {
            return [];
        }
        $medals = [];
        while (($line = fgets($fh, 4096)) !== false) {
            $fields = explode(';', trim($line));
            if (! isset($fields[5]) || $fields[0] !== $ckey || ($name = trim($fields[2])) === '') {
                continue;
            }
            $item = ['name' => $name];
            $detailParts = array_values(array_filter([trim($fields[1]), trim($fields[4])], static fn (string $v): bool => $v !== ''));
            if ($detailParts !== []) {
                $item['detail'] = implode(' — ', $detailParts);
            }
            if (($date = trim($fields[5])) !== '') {
                $item['date'] = $date;
            }
            $medals[] = $item;
        }
        fclose($fh);

        return $medals;
    }

    private static function inspectPlayer(Civ13 $civ13, string $query): ?array
    {
        $clean = Civ13::sanitizeInput($query);
        if ($clean === '') {
            return null;
        }
        $verificationUnavailable = false;
        if (ctype_digit($clean)) {
            $item = null;
            try {
                $item = ($civ13->verifier ?? null)?->get('discord', $clean) ?: null;
            } catch (VerifierException) {
                $verificationUnavailable = true;
            } catch (\Throwable) {
            }
            if (! is_array($item) || empty($item['ss13'])) {
                return null;
            }
            $ckey = Civ13::sanitizeInput((string) $item['ss13']);
        } else {
            $ckey = $clean;
        }
        if ($ckey === '') {
            return null;
        }

        $info = $civ13->ckeyinfo($ckey);
        $directVerified = null;
        if (! $verificationUnavailable) {
            try {
                $directVerified = ($civ13->verifier ?? null)?->get('ss13', $ckey) ?: null;
            } catch (VerifierException) {
                $verificationUnavailable = true;
            } catch (\Throwable) {
            }
        }

        $bans = [];
        $lowerCkey = strtolower($ckey);
        foreach ($civ13->enabled_gameservers ?? [] as $gameserver) {
            $basedir = (string) ($gameserver->basedir ?? '');
            if ($basedir === '' || ! is_file($banPath = $basedir . Civ13::bans)) {
                continue;
            }
            $serverBans = $civ13->logIndex()->getMergedIndex([$basedir])['banByCkey'][$lowerCkey] ?? [];
            foreach ($serverBans as $row) {
                $bans[] = [
                    'server' => (string) ($gameserver->name ?: $gameserver->key),
                    'type' => (string) ($row['type'] ?? ''),
                    'admin' => (string) ($row['admin'] ?? ''),
                    'date' => (string) ($row['date'] ?? ''),
                    'duration' => (string) ($row['expires'] ?? ''),
                    'reason' => (string) ($row['reason'] ?? ''),
                ];
            }
        }

        $rounds = [];
        foreach ($civ13->enabled_gameservers ?? [] as $gameserver) {
            if (($count = count($gameserver->getRounds([$ckey]))) > 0) {
                $rounds[(string) ($gameserver->name ?: $gameserver->key)] = $count;
            }
        }

        $ckeys = array_values(array_unique(array_map('strval', (array) ($info['ckeys'] ?? []))));
        $discords = array_values(array_unique(array_map('strval', (array) ($info['discords'] ?? []))));
        if (is_array($directVerified) && ! empty($directVerified['discord']) && ! in_array((string) $directVerified['discord'], $discords, true)) {
            $discords[] = (string) $directVerified['discord'];
        }

        $permitted = isset($civ13->permitted[$ckey]);
        $paroled = isset($civ13->paroled[$ckey]);
        $banned = (bool) ($info['banned'] ?? false) || $bans !== [];
        if ($ckeys === [] && $discords === [] && ! $banned && ! $permitted && ! $paroled && $rounds === [] && ! isset($civ13->ages[$ckey])) {
            return null;
        }
        $ckeys = $ckeys ?: [$ckey];
        $ages = [];
        foreach ($ckeys as $c) {
            if (isset($civ13->ages[$c]) && is_string($civ13->ages[$c])) {
                $ages[$c] = $civ13->ages[$c];
            }
        }
        $ips = array_values(array_unique(array_map('strval', (array) ($info['ips'] ?? []))));
        $regions = [];
        foreach ($ips as $ip) {
            $cc = $civ13->ip_data[$ip]['countryCode'] ?? ($civ13->getIpData($ip)['countryCode'] ?? null);
            if (is_string($cc) && $cc !== '') {
                $regions[] = $cc;
            }
        }
        $avatarUrl = null;
        try {
            $user = ($civ13->verifier ?? null)?->getVerifiedUser($ckey);
            if ($user !== null && is_string($user->avatar ?? null) && $user->avatar !== '') {
                $avatarUrl = $user->avatar;
            }
        } catch (\Throwable) {
        }

        return [
            'ckey' => $ckey,
            'ckeys' => $ckeys,
            'discords' => $discords,
            'ips' => $ips,
            'cids' => array_values(array_unique(array_map('strval', (array) ($info['cids'] ?? [])))),
            'regions' => array_values(array_unique($regions)),
            'verified' => $discords !== [] || (bool) ($info['verified'] ?? false),
            'verification_unavailable' => $verificationUnavailable || (bool) ($info['verification_unavailable'] ?? false),
            'banned' => $banned,
            'altbanned' => (bool) ($info['altbanned'] ?? false),
            'permitted' => $permitted,
            'paroled' => $paroled,
            'age' => $ages[$ckey] ?? null,
            'ages' => $ages,
            'avatar_url' => $avatarUrl,
            'bans' => $bans,
            'rounds' => $rounds,
        ];
    }

    private static function resolveProfile(Civ13 $civ13, string $callerId, ?string $query): ?array
    {
        $ckey = $discordId = null;
        if ($query === null || trim($query) === '') {
            $entry = self::safeVerifierGet($civ13, 'discord', $callerId);
            if (is_array($entry) && is_string($entry['ss13'] ?? null) && trim($entry['ss13']) !== '') {
                $ckey = Civ13::sanitizeInput($entry['ss13']);
                $discordId = $callerId;
            }
        } else {
            $raw = trim($query);
            if (preg_match('/^(?:<@!?)?([0-9]{17,20})>?$/D', $raw, $m) === 1) {
                $discordId = $m[1];
                $entry = self::safeVerifierGet($civ13, 'discord', $discordId);
                if (is_array($entry) && is_string($entry['ss13'] ?? null) && trim($entry['ss13']) !== '') {
                    $ckey = Civ13::sanitizeInput($entry['ss13']);
                }
            } else {
                $ckey = Civ13::sanitizeInput($raw);
                if ($ckey === '') {
                    return null;
                }
                $entry = self::safeVerifierGet($civ13, 'ss13', $ckey);
                if (is_array($entry) && is_string($entry['discord'] ?? null) && preg_match('/^[0-9]{17,20}$/D', $entry['discord']) === 1) {
                    $discordId = $entry['discord'];
                }
            }
        }
        if ($ckey === null || $ckey === '') {
            return null;
        }
        $age = isset($civ13->ages[$ckey]) && is_string($civ13->ages[$ckey]) && trim($civ13->ages[$ckey]) !== '' ? trim($civ13->ages[$ckey]) : null;
        $faction = $avatarUrl = null;
        if ($discordId !== null && isset($civ13->discord, $civ13->discord->guilds) && ($civ13->civ13_guild_id ?? '') !== '') {
            $guild = $civ13->discord->guilds->get('id', $civ13->civ13_guild_id);
            $member = ($guild !== null && is_object($guild->members ?? null) && method_exists($guild->members, 'get')) ? $guild->members->get('id', $discordId) : null;
            if ($member !== null) {
                $candidateAvatar = $member->user->avatar ?? $member->avatar ?? null;
                if (is_string($candidateAvatar) && preg_match('#^https?://#i', $candidateAvatar) === 1) {
                    $avatarUrl = $candidateAvatar;
                }
                foreach (Civ13::faction_teams as $teamName) {
                    $teamRoleId = $civ13->role_ids[$teamName] ?? null;
                    if (is_string($teamRoleId) && $teamRoleId !== '' && self::memberHasRoleId($civ13, $member, $teamName, $teamRoleId)) {
                        $faction = $teamName;
                        break;
                    }
                }
            }
        }

        return ['ckey' => $ckey, 'discord_id' => $discordId, 'age' => $age, 'faction' => $faction, 'avatar_url' => $avatarUrl];
    }

    /** @param list<string> $files */
    private static function firstValidRoot(array $files): PromiseInterface
    {
        $next = static function (int $i) use (&$next, $files): PromiseInterface {
            if (! isset($files[$i])) {
                return resolve(null);
            }

            return CharacterRecords::root($files[$i])->then(static fn (?string $root) => $root ?? $next($i + 1));
        };

        return $next(0);
    }

    private static function lookupCkey(Civ13 $civ13, string $discrim, string $id): string
    {
        $entry = self::safeVerifierGet($civ13, $discrim, $id);

        return is_array($entry) && is_string($entry['ss13'] ?? null) ? Civ13::sanitizeInput($entry['ss13']) : '';
    }

    private static function safeVerifierGet(Civ13 $civ13, string $discrim, string $key): mixed
    {
        try {
            return ($civ13->verifier ?? null)?->get($discrim, $key) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    private static function memberHasRoleId(Civ13 $civ13, Member $member, string $roleName, string $roleId): bool
    {
        return CommandService::memberHasRank($civ13->role_ids ?? [], $member, [$roleName])
            || (isset($member->roles) && is_object($member->roles) && method_exists($member->roles, 'has') && $member->roles->has($roleId));
    }
}
