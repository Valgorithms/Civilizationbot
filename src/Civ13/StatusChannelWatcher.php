<?php

declare(strict_types=1);

namespace Civ13;

use React\Promise\PromiseInterface;
use React\Socket\Connector;

use function React\Promise\resolve;

/**
 * Keeps Discord player-count status channels updated for extra/beside servers that are not
 * full GameServer instances (for example Aurora's Fortress Mode, Hotel Delphine, Outbreak,
 * Deep Crew shard groups, and single-world BYOND Topic servers such as Kepler Station).
 */
final class StatusChannelWatcher
{
    /** @var array<int, array<string, mixed>> */
    private array $targets;
    /** @var array<string, array{stamp: string, directories: list<string>, keptDown: array<string, bool>, heartbeats: array<string, ServerHeartbeat>, worlds: list<array{state: string, reason: string, players: list<string>}>}> */
    private array $groups = [];
    /** @var ?\Closure(): float */
    private ?\Closure $clock;
    /** @var ?\Closure(string): (string|false|null) */
    private ?\Closure $reader;
    /** @var ?\Closure(string, int): PromiseInterface */
    private ?\Closure $topicProbe;

    /**
     * @param list<array<string, mixed>> $targets
     * @param ?\Closure(): float $clock
     * @param ?\Closure(string): (string|false|null) $reader
     * @param ?\Closure(string, int): PromiseInterface $topicProbe Returns PromiseInterface<?int> (player count or null when offline).
     */
    public function __construct(array $targets, ?\Closure $clock = null, ?\Closure $reader = null, ?\Closure $topicProbe = null)
    {
        $this->targets = array_values($targets);
        $this->clock = $clock;
        $this->reader = $reader;
        $this->topicProbe = $topicProbe;
    }

    /** Attach passive heartbeat polling (15s) and Discord channel updates (30s initial + 600s periodic). */
    public static function attach(Civ13 $civ13, array $targets): ?self
    {
        if ($targets === []) {
            return null;
        }
        $watcher = new self($targets, null, null, static fn (string $host, int $port): PromiseInterface => self::probeByondTopicAsync($civ13->loop, $host, $port));
        $watcher->pollHeartbeats();
        $civ13->loop->addPeriodicTimer(15, static function () use ($watcher): void {
            $watcher->pollHeartbeats();
        });
        $rename = static function () use ($watcher, $civ13): void {
            $watcher->updateChannels(
                static fn (string $channelId) => $civ13->discord->getChannel($channelId),
                static function (object $channel, string $newName) use ($civ13): PromiseInterface {
                    $channel->name = $newName;
                    if (! isset($channel->guild) || ! isset($channel->guild->channels)) {
                        return resolve(null);
                    }

                    return $channel->guild->channels->save($channel)->then(null, static function (\Throwable $e) use ($civ13, $newName): void {
                        $civ13->logger->warning("StatusChannelWatcher rename to {$newName} failed: {$e->getMessage()}");
                    });
                }
            );
        };
        // Initial update after two heartbeat ticks (30s) so advancing worlds have a baseline.
        $civ13->loop->addTimer(30, $rename);
        $civ13->loop->addPeriodicTimer(600, $rename);

        return $watcher;
    }

    /** Advance passive ServerHeartbeat observations for every region_group target. */
    public function pollHeartbeats(): void
    {
        foreach ($this->targets as $target) {
            $groupFile = $target['region_group'] ?? null;
            if (! is_string($groupFile) || $groupFile === '') {
                continue;
            }
            $this->pollRegionGroup($groupFile);
        }
    }

    /**
     * Evaluate every configured target and invoke $rename($channel, $newName) when a channel name changes.
     *
     * @param callable(string): ?object $getChannel
     * @param callable(object, string): mixed $rename
     */
    public function updateChannels(callable $getChannel, callable $rename): void
    {
        foreach ($this->targets as $target) {
            $channelId = $target['channel'] ?? '';
            if (! is_string($channelId) || $channelId === '') {
                continue;
            }
            $channel = $getChannel($channelId);
            if ($channel === null || ! is_string($channel->name ?? null)) {
                continue;
            }
            if (isset($channel->created) && ! $channel->created) {
                continue;
            }
            if (is_string($target['region_group'] ?? null)) {
                $worlds = $this->groups[$target['region_group']]['worlds'] ?? [];
                $label = PlayercountChannel::label($worlds);
                if ($label !== null && ($newName = PlayercountChannel::rename($channel->name, $label)) !== null) {
                    $rename($channel, $newName);
                }
                continue;
            }
            if (is_array($target['byond_topic'] ?? null) && $this->topicProbe !== null) {
                $host = (string) ($target['byond_topic']['host'] ?? '127.0.0.1');
                $port = (int) ($target['byond_topic']['port'] ?? 0);
                if ($port < 1 || $port > 65535) {
                    continue;
                }
                ($this->topicProbe)($host, $port)->then(static function (?int $players) use ($channel, $rename): void {
                    $label = $players === null ? PlayercountChannel::OFFLINE : (string) max(0, $players);
                    if (($newName = PlayercountChannel::rename($channel->name, $label)) !== null) {
                        $rename($channel, $newName);
                    }
                });
            }
        }
    }

    /** Parse distinct ckeys from a valid ServerHeartbeat serverdata.txt payload. */
    public static function parseServerdataPlayers(?string $data): array
    {
        if (! is_string($data) || preg_match('/(?:^|;)ckey_list=([^;]*)(?=;)/', $data, $match) !== 1) {
            return [];
        }
        $raw = trim($match[1]);
        if ($raw === '') {
            return [];
        }
        $players = [];
        foreach (explode(',', $raw) as $ckey) {
            $ckey = strtolower(trim($ckey));
            if ($ckey !== '') {
                $players[$ckey] = true;
            }
        }

        return array_keys($players);
    }

    /** Encode a BYOND Topic query packet (e.g. "?status"). */
    public static function encodeByondTopic(string $query): string
    {
        return "\x00\x83".pack('n', strlen($query) + 6)."\x00\x00\x00\x00\x00".$query."\x00";
    }

    /** Parse player count from a raw BYOND Topic response (TG/SS13 "?status"), or null if invalid. */
    public static function parseByondTopicPlayers(?string $raw): ?int
    {
        if (! is_string($raw) || strlen($raw) < 6) {
            return null;
        }
        if (substr($raw, 0, 2) !== "\x00\x83") {
            return null;
        }
        $unpacked = unpack('nsize', substr($raw, 2, 2));
        $size = is_array($unpacked) ? (int) ($unpacked['size'] ?? 0) : 0;
        if ($size < 2 || strlen($raw) < 4 + $size) {
            return null;
        }
        $type = ord($raw[4]);
        // 0x06 = ASCII string response
        if ($type !== 0x06) {
            return null;
        }
        $payload = rtrim(substr($raw, 5, $size - 1), "\x00");
        if ($payload === '') {
            return null;
        }
        parse_str($payload, $fields);
        if (! isset($fields['players']) || ! is_string($fields['players']) || ! preg_match('/^[0-9]{1,5}$/D', $fields['players'])) {
            return null;
        }

        return (int) $fields['players'];
    }

    /** Non-blocking BYOND Topic "?status" probe via React\Socket\Connector. */
    private static function probeByondTopicAsync(\React\EventLoop\LoopInterface $loop, string $host, int $port, float $timeout = 3.0): PromiseInterface
    {
        $connector = new Connector(['timeout' => $timeout, 'dns' => false], $loop);
        $deferred = new \React\Promise\Deferred();
        $settled = false;
        $finish = static function (?int $players) use (&$settled, $deferred): void {
            if (! $settled) {
                $settled = true;
                $deferred->resolve($players);
            }
        };
        $timer = $loop->addTimer($timeout, static function () use ($finish): void {
            $finish(null);
        });
        $connector->connect("tcp://{$host}:{$port}")->then(
            static function (\React\Socket\ConnectionInterface $conn) use ($loop, $timer, $finish): void {
                $buffer = '';
                $conn->on('data', static function (string $chunk) use (&$buffer, $conn, $loop, $timer, $finish): void {
                    $buffer .= $chunk;
                    if (strlen($buffer) >= 4) {
                        $unpacked = unpack('nsize', substr($buffer, 2, 2));
                        $size = is_array($unpacked) ? (int) ($unpacked['size'] ?? 0) : 0;
                        if ($size > 0 && strlen($buffer) >= 4 + $size) {
                            $loop->cancelTimer($timer);
                            $conn->close();
                            $finish(self::parseByondTopicPlayers($buffer));
                        }
                    }
                    if (strlen($buffer) > 65536) {
                        $loop->cancelTimer($timer);
                        $conn->close();
                        $finish(null);
                    }
                });
                $conn->on('close', static function () use (&$buffer, $loop, $timer, $finish): void {
                    $loop->cancelTimer($timer);
                    $finish(self::parseByondTopicPlayers($buffer));
                });
                $conn->on('error', static function () use ($loop, $timer, $finish): void {
                    $loop->cancelTimer($timer);
                    $finish(null);
                });
                $conn->write(self::encodeByondTopic('?status'));
            },
            static function () use ($loop, $timer, $finish): void {
                $loop->cancelTimer($timer);
                $finish(null);
            }
        );

        return $deferred->promise();
    }

    private function pollRegionGroup(string $groupFile): void
    {
        $state = $this->groups[$groupFile] ?? [
            'stamp' => '',
            'directories' => [],
            'keptDown' => [],
            'heartbeats' => [],
            'worlds' => [],
        ];
        $stamp = GameGroupSwitch::stamp($groupFile);
        if ($stamp !== $state['stamp']) {
            $group = GameGroupSwitch::read($groupFile);
            if ($group !== null) {
                $root = rtrim($group['root'], '/\\');
                $dirs = [];
                $keptDown = [];
                foreach (GameGroupSwitch::regions($group) as $region) {
                    $dir = $root.'/'.$region['id'];
                    $dirs[] = $dir;
                    if (GameGroupSwitch::keptDown($region)) {
                        $keptDown[$dir] = true;
                    }
                }
                $state['directories'] = $dirs;
                $state['keptDown'] = $keptDown;
                // Prune removed region heartbeats
                foreach (array_keys($state['heartbeats']) as $dir) {
                    if (! in_array($dir, $dirs, true)) {
                        unset($state['heartbeats'][$dir]);
                    }
                }
            }
            $state['stamp'] = $stamp;
        }
        $worlds = [];
        foreach ($state['directories'] as $dir) {
            if (isset($state['keptDown'][$dir])) {
                unset($state['heartbeats'][$dir]);
                $worlds[] = ['state' => 'off', 'reason' => 'Not running', 'players' => []];
                continue;
            }
            $hb = $state['heartbeats'][$dir] ??= new ServerHeartbeat($dir.'/serverdata.txt', $this->clock, $this->reader);
            $obs = $hb->poll();
            $worlds[] = [
                'state' => $obs['state'],
                'reason' => $obs['reason'],
                'players' => $obs['state'] === 'advancing' ? self::parseServerdataPlayers($obs['data']) : [],
            ];
        }
        $state['worlds'] = $worlds;
        $this->groups[$groupFile] = $state;
    }
}
