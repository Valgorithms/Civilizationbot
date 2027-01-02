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

namespace Civ13\Lifecycle;

use Civ13\Civ13;
use Civ13\Exceptions\PartException;
use Civ13\GameGroupSwitch;
use Civ13\PlayercountChannel;
use Civ13\RegionRoster;
use Civ13\ServerHeartbeat;
use Civ13\TownListing;
use Discord\Discord;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Passive ServerHeartbeat observation, shard-group discovery, player roster tracking,
 * and player-count channel updates for a GameServer.
 */
final class ServerStatusService
{
    public const string NOT_RUNNING = 'Not running';

    /** @var array<string, array<string, mixed>> Bounded cache of parsed serverdata payloads */
    private array $parsedServerdataCache = [];

    /** @var array<string, list<string>> Bounded cache of TownListing results by raw payload */
    private array $townsCache = [];

    public function __construct(
        private readonly string $key,
        private readonly string $name,
        private readonly string $ip,
        private readonly string $basedir,
        private readonly LoggerInterface $logger,
        private readonly ?LoopInterface $loop,
        private readonly \Closure $externalIpFn,
    ) {
    }

    /**
     * @param  array<string, mixed> $s Alias map of GameServer status fields
     * @return array{state:string, reason:string, age:?float, data:?string}
     */
    public function refreshLocalServerStatus(array &$s): array
    {
        if (! $s['enabled'] || $this->ip !== ($this->externalIpFn)()) {
            $s['worlds'] = $s['servers'] = [];

            return ['state' => 'unknown', 'reason' => 'No enabled local heartbeat observation', 'age' => null, 'data' => null];
        }

        $this->loadRegionGroup($s);
        $off = $s['following'] !== '' ? $s['frontKeptDown'] : $s['keptDown'];
        if ($off) {
            $s['heartbeat'] = null;
            $status = self::keptDownStatus();
        } else {
            $path = $s['heartbeatPath'] !== '' ? $s['heartbeatPath'] : $s['serverdata'];
            $status = ($s['heartbeat'] ??= new ServerHeartbeat($path))->poll();
        }

        $primaryName = $s['regionName'] !== '' ? $s['regionName'] : $this->name;
        $worlds = [['name' => $primaryName, 'state' => $status['state'], 'reason' => $status['reason'], 'players' => $this->heartbeatPlayers($status)]];
        $servers = [$worlds[0] + ['age' => $status['age']]];
        $towns = [$primaryName => $this->cachedTowns($status['data'])];

        $s['shardStatus'] = [];
        foreach ($s['shardHeartbeats'] as $directory => $heartbeat) {
            $shard = $s['shardStatus'][$directory] = isset($s['keptDownShards'][$directory]) ? self::keptDownStatus() : $heartbeat->poll();
            $label = $s['shardNames'][$directory] ?? self::regionLabel((string) $directory);
            $worlds[] = ['name' => $label, 'state' => $shard['state'], 'reason' => $shard['reason'], 'players' => $this->heartbeatPlayers($shard)];
            $servers[] = end($worlds) + ['age' => $shard['age']];
            $towns[$label] = $this->cachedTowns($shard['data']);
        }
        $s['towns'] = $towns;

        foreach ($s['otherRegions'] as $directory => $region) {
            if ($region['off']) {
                $other = self::keptDownStatus();
            } else {
                $other = ($s['otherHeartbeats'][$directory] ??= new ServerHeartbeat($directory . Civ13::serverdata))->poll();
            }
            $servers[] = ['name' => $region['name'], 'state' => $other['state'], 'reason' => $other['reason'], 'players' => $this->heartbeatPlayers($other), 'age' => $other['age']];
        }

        $s['servers'] = $servers;
        if ($off && ! $s['shardHeartbeats']) {
            $s['roster'] = null;
            $s['worlds'] = $worlds;
            $s['players'] = [];

            return $status;
        }

        $s['worlds'] = ($s['roster'] ??= new RegionRoster())->observe($worlds, hrtime(true) / 1e9);
        $s['players'] = $s['shardHeartbeats'] ? self::rosterPlayers($s['worlds']) : $worlds[0]['players'];
        if ($s['following'] !== '') {
            $s['players'] = [];
        }

        return $status;
    }

    public function localServerPlayerCount(array &$s): int
    {
        $this->refreshLocalServerStatus($s);
        if (! $s['enabled'] || $this->ip !== ($this->externalIpFn)()) {
            return 0;
        }

        return count($s['players']);
    }

    public function loadRegionGroup(array &$s): void
    {
        RegionGroupLoader::load($s, $this->key, $this->basedir, $this->logger);
    }

    public function displayData(array $s, array $status): ?string
    {
        if ($s['mainlandDirectory'] !== '' && ($mainland = $s['shardStatus'][$s['mainlandDirectory']]['data'] ?? null) !== null) {
            return $mainland;
        }

        return $status['data'];
    }

    public function displayHost(bool $isLocal): string
    {
        $base = str_replace('\\', '/', $this->basedir);
        if (! $isLocal || $base === '' || str_starts_with($base, '//') || str_contains($base, '://')) {
            return 'Unavailable';
        }
        $path = rtrim($this->basedir, '/\\') . '/config/host.txt';
        if (! @is_file($path) || ($value = @file_get_contents($path, false, null, 0, 1025)) === false
            || strlen($value) > 1024 || preg_match('//u', $value) !== 1) {
            return 'Unavailable';
        }

        return trim($value) === '' ? 'Unavailable' : trim($value);
    }

    public function playercountChannelUpdate(array &$s, ?Discord $discord, string $playercountChannelId, string $shardOf): PromiseInterface
    {
        $this->refreshLocalServerStatus($s);
        if ($shardOf !== '') {
            return resolve(null);
        }
        if (($label = PlayercountChannel::label($s['worlds'])) === null) {
            return resolve(null);
        }
        if (! $channel = $discord?->getChannel($playercountChannelId)) {
            $this->logger->warning($err = "Channel {$playercountChannelId} doesn't exist!");

            return reject(new PartException($err));
        }
        if (! $channel->created) {
            $this->logger->warning($err = "Channel {$channel->name} hasn't been created!");

            return reject(new PartException($err));
        }
        if (($name = PlayercountChannel::rename($channel->name, $label)) !== null) {
            $channel->name = $name;

            return $channel->guild->channels->save($channel);
        }

        return resolve(null);
    }

    /** @return list<string> */
    public function chatDirectories(array &$s): array
    {
        $this->loadRegionGroup($s);
        if ($s['following'] !== '' && $s['followingDirectories'] !== []) {
            return $s['followingDirectories'];
        }
        $group = GameGroupSwitch::read($s['ipcGroupFile']);
        if ($group !== null && ($awake = GameGroupSwitch::directories($group, true)) !== []) {
            return $awake;
        }

        return [$this->basedir];
    }

    /** @return list<string> */
    public function extraBanDirectories(array &$s): array
    {
        $this->loadRegionGroup($s);
        $group = GameGroupSwitch::read($s['ipcGroupFile']);
        $extra = [];
        foreach (array_merge($group !== null ? GameGroupSwitch::directories($group) : [], $s['alternateBanDirectories']) as $directory) {
            if (self::samePath($directory, $this->basedir)) {
                continue;
            }
            foreach ($extra as $known) {
                if (self::samePath($directory, $known)) {
                    continue 2;
                }
            }
            $extra[] = $directory;
        }

        return $extra;
    }

    public function serverinfoPlayers(array $serverinfo, array &$players, array &$rounds, string $currentRound): array
    {
        if (empty($serverinfo)) {
            return [];
        }
        $players = [];
        foreach ($serverinfo as $server) {
            if (array_key_exists('ERROR', $server)) {
                continue;
            }
            foreach (array_keys($server) as $key) {
                if (($p = explode('player', (string) $key)) && isset($p[1]) && is_numeric($p[1])) {
                    $players[] = $ckey = Civ13::sanitizeInput(urldecode((string) $server[$key]));
                    if (! array_key_exists($ckey, $rounds[$currentRound]['players'])) {
                        $rounds[$currentRound]['players'][$ckey] = [];
                    }
                }
            }
        }

        return $players;
    }

    public function heartbeatTimer(array &$timers, callable $refreshFn): TimerInterface
    {
        return $timers['heartbeat_timer'] ??= $this->loop->addPeriodicTimer(15, $refreshFn);
    }

    public function playercountTimer(array &$timers, callable $updateFn): TimerInterface
    {
        if (! isset($timers['playercount_timer'])) {
            $timers['playercount_timer'] = $this->loop->addPeriodicTimer(
                600,
                fn () => $updateFn()->then(null, fn (\Throwable $e) => $this->logger->debug("Playercount channel update skipped for {$this->key}: {$e->getMessage()}"))
            );
        }

        return $timers['playercount_timer'];
    }

    public function serverinfoTimer(array &$timers, ?Discord $discord, callable $playerCountFn, callable $getPlayersFn, callable $scrutinizeFn): TimerInterface
    {
        if (! isset($timers['serverinfo_timer'])) {
            $loop = $this->loop ?? $discord->getLoop();
            $timers['serverinfo_timer'] = $loop->addPeriodicTimer(180, function () use ($playerCountFn, $getPlayersFn, $scrutinizeFn): void {
                if (! $playerCountFn()) {
                    return;
                }
                foreach ($getPlayersFn() as $ckey) {
                    if ($ckey === null) {
                        continue;
                    }
                    try {
                        $scrutinizeFn($ckey);
                    } catch (\Throwable $e) {
                        $this->logger->warning("Skipped scrutinizing `$ckey`: {$e->getMessage()}");
                    }
                }
            });
        }

        return $timers['serverinfo_timer'];
    }

    public function heartbeatServerdata(string $data): array
    {
        if (isset($this->parsedServerdataCache[$data])) {
            return $this->parsedServerdataCache[$data];
        }
        $normalized = str_contains($data, 'Approved only')
            ? (preg_replace('/;<b>Approved only<\/b>: [^;]*/', '', $data) ?? $data)
            : $data;
        $parsed = self::explodeServerdata($normalized);
        if (count($this->parsedServerdataCache) >= 8) {
            array_shift($this->parsedServerdataCache);
        }

        return $this->parsedServerdataCache[$data] = $parsed;
    }

    /** @return list<string> */
    private function heartbeatPlayers(array $status): array
    {
        if ($status['data'] === null) {
            return [];
        }
        $ckeyList = $this->heartbeatServerdata($status['data'])['ckey_list'] ?? '';
        if ($ckeyList === '' || $ckeyList === 'N/A') {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (string $player): string => Civ13::sanitizeInput($player),
            explode('&', $ckeyList)
        )));
    }

    /** @return list<string> */
    private function cachedTowns(?string $data): array
    {
        if ($data === null || $data === '') {
            return [];
        }
        if (isset($this->townsCache[$data])) {
            return $this->townsCache[$data];
        }
        if (count($this->townsCache) >= 8) {
            array_shift($this->townsCache);
        }

        return $this->townsCache[$data] = TownListing::fromServerdata($data);
    }

    public static function samePath(string $a, string $b): bool
    {
        return RegionGroupLoader::samePath($a, $b);
    }

    private static function regionLabel(string $directory): string
    {
        return ucfirst(basename(str_replace('\\', '/', $directory)));
    }

    /** @return array{state:'off', reason:string, age:null, data:null} */
    private static function keptDownStatus(): array
    {
        return ['state' => 'off', 'reason' => self::NOT_RUNNING, 'age' => null, 'data' => null];
    }

    /** @return list<string> */
    private static function rosterPlayers(array $worlds): array
    {
        $players = [];
        foreach ($worlds as $world) {
            if ($world['state'] === 'advancing') {
                foreach ($world['players'] as $ckey) {
                    $players[$ckey] = true;
                }
            }
        }

        return array_map('strval', array_keys($players));
    }

    public static function parseRoundTime(string $time): string
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time) + [0, 0]);
        $days = floor($hours / 24);
        $hours %= 24;

        return ($days ? $days . 'd' : '') . ($hours ? $hours . 'h' : '') . $minutes . 'm';
    }

    public static function statusLabel(array $status): string
    {
        return match ($status['state'] ?? '') {
            'advancing' => 'Online',
            'stale', 'off' => 'Offline',
            default => ($status['reason'] ?? '') === ServerHeartbeat::MISSING ? 'Offline' : 'Unknown',
        };
    }

    public static function serversSummary(array $servers): string
    {
        $online = count(array_filter($servers, static fn (array $server): bool => ($server['state'] ?? '') === 'advancing'));

        return "{$online} of " . count($servers) . ' servers online';
    }

    public static function serverObservation(array $server): string
    {
        return match ($server['state'] ?? '') {
            'advancing' => 'Online, ' . count($server['players'] ?? []) . (count($server['players'] ?? []) === 1 ? ' player' : ' players'),
            'stale', 'off' => 'Offline',
            default => ($server['reason'] ?? '') === ServerHeartbeat::MISSING ? 'Offline' : 'Unknown',
        };
    }

    /** @return list<array{0:string, 1:string, 2:bool}> */
    public static function serverFields(array $servers): array
    {
        $cleanName = static function (array $server): string {
            $raw = trim((string) ($server['name'] ?? ''));
            $plain = str_replace(['\\', '*', '_', '~', '`', '|', '>'], '', $raw !== '' ? $raw : 'Server');

            return mb_strcut($plain !== '' ? $plain : 'Server', 0, 128, 'UTF-8');
        };

        $online = $checking = $offline = [];
        foreach (array_values($servers) as $index => $server) {
            $state = $server['state'] ?? '';
            if ($state === 'advancing') {
                $online[] = ['index' => $index, 'name' => $cleanName($server), 'players' => count($server['players'] ?? [])];
            } elseif ($state === 'off' || $state === 'stale' || ($server['reason'] ?? '') === ServerHeartbeat::MISSING) {
                $offline[] = $cleanName($server);
            } else {
                $checking[] = $cleanName($server);
            }
        }
        usort($online, static fn (array $a, array $b): int => ($b['players'] <=> $a['players']) ?: ($a['index'] <=> $b['index']));

        $lines = [];
        foreach ($online as $entry) {
            $count = $entry['players'];
            $lines[] = "🟢 **{$entry['name']}** — {$count} " . ($count === 1 ? 'player' : 'players');
        }
        if ($checking !== []) {
            $lines[] = self::compactServerGroup('⚪', 'Checking', $checking);
        }
        if ($offline !== []) {
            $lines[] = self::compactServerGroup('⚫', 'Offline', $offline);
        }
        if ($lines === []) {
            $lines[] = 'No servers configured.';
        }

        $fields = [];
        $value = '';
        foreach ($lines as $line) {
            if ($value !== '' && strlen($value) + 1 + strlen($line) > 1024) {
                $fields[] = $value;
                $value = '';
            }
            $value = $value === '' ? mb_strcut($line, 0, 1024, 'UTF-8') : $value . "\n" . $line;
        }
        if ($value !== '') {
            $fields[] = $value;
        }
        $fields = array_slice($fields, 0, 3);
        $header = 'Servers (' . count($online) . '/' . count($servers) . ' online)';

        return array_map(
            static fn (string $chunk, int $index): array => [$index === 0 ? $header : "\u{200B}", $chunk, false],
            $fields,
            array_keys($fields)
        );
    }

    private static function compactServerGroup(string $dot, string $label, array $names): string
    {
        $prefix = "{$dot} **{$label} (" . count($names) . '):** ';
        $full = $prefix . implode(', ', $names);
        if (strlen($full) <= 1024) {
            return $full;
        }
        $shown = [];
        $total = count($names);
        foreach ($names as $i => $name) {
            $remaining = $total - ($i + 1);
            $suffix = $remaining > 0 ? " (+{$remaining} more)" : '';
            $candidate = $prefix . implode(', ', [...$shown, $name]) . $suffix;
            if (strlen($candidate) > 1024) {
                $rest = $total - count($shown);
                $line = $shown === [] ? mb_strcut($prefix . "{$total} servers", 0, 1024, 'UTF-8') : $prefix . implode(', ', $shown) . " (+{$rest} more)";

                return mb_strcut($line, 0, 1024, 'UTF-8');
            }
            $shown[] = $name;
        }

        return mb_strcut($prefix . implode(', ', $shown), 0, 1024, 'UTF-8');
    }

    public static function explodeServerdata(string $data): array
    {
        if (! $data) {
            return [];
        }

        $data = explode(';', str_replace([
            '<b>Server Status</b>: ',
            '<b>Address</b>: ',
            '<b>Map</b>: ',
            '<b>Gamemode</b>: ',
            '<b>Players</b>: ',
            'round_timer=',
            'map=',
            'epoch=',
            'season=',
            'ckey_list=',
            'allow_vote_restart=',
            '</b>',
            '<b>',
        ], '', $data));

        $return = [];
        $return[0] = $return['status'] = $data[0] ?? 'N/A';
        $return[1] = $return['ip'] = $data[1] ?? 'N/A';
        $return[2] = $return['map'] = $data[2] ?? 'N/A';
        $return[3] = $return['gamemode'] = $data[3] ?? 'N/A';
        $return[4] = $return['playercount'] = $data[4] ?? 'N/A';
        $return[5] = $return['realtime'] = $data[5] ?? 'N/A';
        $return[6] = $return['world_address'] = $data[6] ?? 'N/A';
        $return[7] = $return['round_timer'] = $data[7] ?? 'N/A';
        $return[8] = $return['map_name'] = $data[8] ?? 'N/A';
        $return[9] = $return['epoch'] = $data[9] ?? 'N/A';
        $return[10] = $return['season'] = $data[10] ?? 'N/A';
        $return[11] = $return['ckey_list'] = $data[11] ?? 'N/A';
        $return[12] = $return['allow_vote_restart'] = $data[12] ?? 1;

        return $return;
    }
}
