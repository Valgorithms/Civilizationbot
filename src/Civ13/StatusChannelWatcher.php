<?php

declare(strict_types=1);

namespace Civ13;

use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message\AllowedMentions;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Socket\Connector;

use function React\Promise\resolve;

/**
 * Keeps Discord player-count status channels and live Components V2 status cards updated for
 * extra/beside servers that are not full GameServer instances (for example Aurora's Fortress Mode,
 * Hotel Delphine, Outbreak, Deep Crew shard groups, and single-world BYOND Topic servers such as
 * Kepler Station, and the Magic card game server, which answers over loopback HTTP).
 */
final class StatusChannelWatcher
{
    /** How the card game server's ids for its computer opponent begin: it is no player. */
    private const CARD_SERVER_COMPUTER = 'practice-bot';

    /** @var array<int, array<string, mixed>> */
    private array $targets;
    /**
     * @var array<string, array{
     *     stamp: string,
     *     groupName: string,
     *     publicHost: string,
     *     frontDoorDir: string,
     *     regions: list<array{id: string, name: string, dir: string}>,
     *     keptDown: array<string, bool>,
     *     heartbeats: array<string, ServerHeartbeat>,
     *     roster: RegionRoster,
     *     servers: list<array{name: string, state: string, reason: string, players: list<string>}>,
     *     worlds: list<array{name?: string, state: string, reason: string, players: list<string>}>,
     *     towns: array<string, list<string>>,
     *     frontData: ?string
     * }>
     */
    private array $groups = [];
    /** @var array<string, ?string> channelId => cached persisted status message ID */
    private array $messageIds = [];
    /** @var array<string, bool> channelId => whether the message ID has been loaded from storage */
    private array $messageIdLoaded = [];
    /** @var array<string, string> channelId => sha256 of last successfully posted/edited CV2 payload */
    private array $lastCardHash = [];
    /** @var array<string, bool> channelId => update currently in flight */
    private array $cardUpdateInFlight = [];
    /** @var ?\Closure(): float */
    private ?\Closure $clock;
    /** @var ?\Closure(string): (string|false|null) */
    private ?\Closure $reader;
    /** @var ?\Closure(string, int): PromiseInterface */
    private ?\Closure $topicProbe;
    /** @var ?\Closure(string, int): PromiseInterface */
    private ?\Closure $cardServerProbe;

    /**
     * @param list<array<string, mixed>> $targets
     * @param ?\Closure(): float $clock
     * @param ?\Closure(string): (string|false|null) $reader
     * @param ?\Closure(string, int): PromiseInterface $topicProbe Returns PromiseInterface<array<string, mixed>|int|null> (status array or player count, or null when offline).
     * @param ?\Closure(string, int): PromiseInterface $cardServerProbe The same for card_server targets.
     */
    public function __construct(array $targets, ?\Closure $clock = null, ?\Closure $reader = null, ?\Closure $topicProbe = null, ?\Closure $cardServerProbe = null)
    {
        $this->targets = array_values($targets);
        $this->clock = $clock;
        $this->reader = $reader;
        $this->topicProbe = $topicProbe;
        $this->cardServerProbe = $cardServerProbe;
    }

    /** Attach passive heartbeat polling (15s), channel renames (30s initial + 600s), and live CV2 status cards (30s initial + 60s). */
    public static function attach(Civ13 $civ13, array $targets): ?self
    {
        if ($targets === []) {
            return null;
        }
        $watcher = new self(
            $targets,
            null,
            null,
            static fn (string $host, int $port): PromiseInterface => self::probeByondTopicAsync($civ13->loop, $host, $port),
            static fn (string $host, int $port): PromiseInterface => self::probeCardServerAsync($civ13->loop, $host, $port),
        );
        $watcher->pollHeartbeats();
        $civ13->loop->addPeriodicTimer(15, static function () use ($watcher): void {
            $watcher->pollHeartbeats();
        });
        $getChannel = static fn (string $channelId) => $civ13->discord->getChannel($channelId);
        $rename = static function () use ($watcher, $civ13, $getChannel): void {
            $watcher->updateChannels(
                $getChannel,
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
        $updateCards = static function () use ($watcher, $civ13, $getChannel): void {
            $watcher->updateStatusCards(
                $getChannel,
                static function (string $channelId) use ($civ13): ?string {
                    $saved = $civ13->VarLoad(self::messageIdFileName($channelId));
                    $id = is_array($saved) ? ($saved[0] ?? null) : null;

                    return is_string($id) && preg_match('/^[0-9]{17,20}$/D', $id) === 1 ? $id : null;
                },
                static function (string $channelId, string $messageId) use ($civ13): void {
                    $civ13->VarSave(self::messageIdFileName($channelId), [$messageId]);
                },
                static function (string $channelId, \Throwable $e) use ($civ13): void {
                    $civ13->logger->warning("StatusChannelWatcher CV2 status card update for channel {$channelId} failed: {$e->getMessage()}");
                }
            );
        };
        // Initial update after two heartbeat ticks (30s) so advancing worlds have a baseline.
        $civ13->loop->addTimer(30, static function () use ($rename, $updateCards): void {
            $rename();
            $updateCards();
        });
        $civ13->loop->addPeriodicTimer(600, $rename);
        $civ13->loop->addPeriodicTimer(60, $updateCards);

        return $watcher;
    }

    /** Storage filename for one status channel's persisted CV2 card message ID. */
    public static function messageIdFileName(string $channelId): string
    {
        return "status_channel_{$channelId}_message_id.json";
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
            if (($probe = $this->probeFor($target)) !== null) {
                $probe()->then(static function (int|array|null $status) use ($channel, $rename): void {
                    $players = is_array($status) ? ($status['players'] ?? null) : $status;
                    $label = is_int($players) ? (string) max(0, $players) : PlayercountChannel::OFFLINE;
                    if (($newName = PlayercountChannel::rename($channel->name, $label)) !== null) {
                        $rename($channel, $newName);
                    }
                });
            }
        }
    }

    /**
     * The status question for a target that is asked over the network, or null when it has none.
     *
     * @param array<string, mixed> $target
     */
    private function probeFor(array $target): ?\Closure
    {
        foreach (['byond_topic' => $this->topicProbe, 'card_server' => $this->cardServerProbe] as $source => $probe) {
            if ($probe === null || ! is_array($target[$source] ?? null)) {
                continue;
            }
            $host = (string) ($target[$source]['host'] ?? '127.0.0.1');
            $port = (int) ($target[$source]['port'] ?? 0);

            return $port < 1 || $port > 65535 ? null : static fn () => $probe($host, $port);
        }

        return null;
    }

    /**
     * Send or edit each configured target's live Components V2 status card in its Discord channel.
     *
     * @param callable(string): ?object $getChannel
     * @param callable(string): ?string $loadMessageId
     * @param callable(string, string): void $saveMessageId
     * @param ?callable(string, \Throwable): void $onError
     */
    public function updateStatusCards(
        callable $getChannel,
        callable $loadMessageId,
        callable $saveMessageId,
        ?callable $onError = null,
    ): void {
        foreach ($this->targets as $target) {
            $channelId = $target['channel'] ?? '';
            if (! is_string($channelId) || $channelId === '') {
                continue;
            }
            if ($this->cardUpdateInFlight[$channelId] ?? false) {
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
                $builder = $this->createStatusMessageBuilder($target, $channel->name);
                $this->upsertStatusCard($channel, $channelId, $builder, $loadMessageId, $saveMessageId, $onError);
                continue;
            }
            if (($probe = $this->probeFor($target)) !== null) {
                $this->cardUpdateInFlight[$channelId] = true;
                $probe()->then(
                    function (int|array|null $status) use ($target, $channel, $channelId, $loadMessageId, $saveMessageId, $onError): void {
                        unset($this->cardUpdateInFlight[$channelId]);
                        $builder = $this->createStatusMessageBuilder($target, $channel->name, $status);
                        $this->upsertStatusCard($channel, $channelId, $builder, $loadMessageId, $saveMessageId, $onError);
                    },
                    function (\Throwable $e) use ($channelId, $onError): void {
                        unset($this->cardUpdateInFlight[$channelId]);
                        if ($onError !== null) {
                            $onError($channelId, $e);
                        }
                    }
                );
            }
        }
    }

    /**
     * Build a Components V2 MessageBuilder (IS_COMPONENTS_V2 + AllowedMentions::none) for one target.
     *
     * @param array<string, mixed> $target
     * @param int|array<string, mixed>|null $topicObservation
     */
    public function createStatusMessageBuilder(array $target, ?string $channelName = null, int|array|null $topicObservation = null): MessageBuilder
    {
        return MessageBuilder::new()
            ->setAllowedMentions(AllowedMentions::none())
            ->setIsComponentsV2Flag(true)
            ->addComponent($this->createStatusCard($target, $channelName, $topicObservation));
    }

    /**
     * Build a Components V2 Container card for one watched status channel target.
     *
     * @param array<string, mixed> $target
     * @param int|array<string, mixed>|null $topicObservation
     */
    public function createStatusCard(array $target, ?string $channelName = null, int|array|null $topicObservation = null): Container
    {
        $playUrl = self::resolvePlayUrl($target);
        if (is_string($target['region_group'] ?? null)) {
            return $this->buildRegionGroupCard($target, $channelName, $playUrl);
        }

        return $this->buildByondTopicCard($target, $channelName, $topicObservation, $playUrl);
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
        foreach (preg_split('/[&,]+/', $raw) ?: [] as $ckey) {
            $ckey = strtolower(trim($ckey));
            if ($ckey !== '') {
                $players[$ckey] = true;
            }
        }

        return array_keys($players);
    }

    /**
     * Extract named status metadata from a Civ13/PS13 serverdata.txt payload.
     *
     * @return array{map:?string, gamemode:?string, epoch:?string, season:?string, round_timer:?string, joining:?string}
     */
    public static function parseServerdataFields(?string $data): array
    {
        $result = [
            'map' => null,
            'gamemode' => null,
            'epoch' => null,
            'season' => null,
            'round_timer' => null,
            'joining' => null,
        ];
        if (! is_string($data) || $data === '') {
            return $result;
        }
        $extract = static function (string $pattern) use ($data): ?string {
            if (preg_match($pattern, $data, $match) !== 1) {
                return null;
            }
            $value = self::cleanText($match[1], 120);

            return $value === '' || $value === 'N/A' ? null : $value;
        };
        $result['map'] = $extract('/(?:^|;)map=([^;]*)(?=;)/') ?? $extract('/(?:^|;)<b>Map<\/b>:\s*([^;]*)(?=;)/');
        $result['gamemode'] = $extract('/(?:^|;)<b>Gamemode<\/b>:\s*([^;]*)(?=;)/');
        $result['epoch'] = $extract('/(?:^|;)epoch=([^;]*)(?=;)/');
        $result['season'] = $extract('/(?:^|;)season=([^;]*)(?=;)/');
        $result['round_timer'] = $extract('/(?:^|;)round_timer=([^;]*)(?=;)/');
        $result['joining'] = $extract('/(?:^|;)<b>Joining<\/b>:\s*([^;]*)(?=;)/');

        return $result;
    }

    /** Encode a BYOND Topic query packet (e.g. "?status"). */
    public static function encodeByondTopic(string $query): string
    {
        return "\x00\x83".pack('n', strlen($query) + 6)."\x00\x00\x00\x00\x00".$query."\x00";
    }

    /**
     * Parse structured status fields from a raw BYOND Topic response (TG/SS13/Kepler "?status"),
     * or null if invalid or missing a numeric players field.
     *
     * @return ?array{
     *     players: int,
     *     map_name: ?string,
     *     mode: ?string,
     *     round_id: ?string,
     *     round_duration: ?int,
     *     security_level: ?string,
     *     gamestate: ?int,
     *     map_age: ?string,
     *     host: ?string,
     *     enter: ?bool
     * }
     */
    public static function parseByondTopicStatus(?string $raw): ?array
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
        if (! isset($fields['players']) || ! is_string($fields['players']) || preg_match('/^[0-9]{1,5}$/D', $fields['players']) !== 1) {
            return null;
        }
        $str = static function (string $key, int $limit = 120) use ($fields): ?string {
            if (! isset($fields[$key]) || ! is_string($fields[$key])) {
                return null;
            }
            $cleaned = self::cleanText($fields[$key], $limit);

            return $cleaned === '' || $cleaned === 'N/A' ? null : $cleaned;
        };
        $intField = static function (string $key) use ($fields): ?int {
            if (! isset($fields[$key]) || ! is_string($fields[$key]) || preg_match('/^[0-9]{1,9}$/D', $fields[$key]) !== 1) {
                return null;
            }

            return (int) $fields[$key];
        };
        $enter = null;
        if (isset($fields['enter']) && is_string($fields['enter'])) {
            if ($fields['enter'] === '1' || strtolower($fields['enter']) === 'true') {
                $enter = true;
            } elseif ($fields['enter'] === '0' || strtolower($fields['enter']) === 'false') {
                $enter = false;
            }
        }

        return [
            'players' => (int) $fields['players'],
            'map_name' => $str('map_name'),
            'mode' => $str('map_gamemode') ?? $str('mode'),
            'round_id' => $str('round_id', 64) ?? $str('game_id', 64),
            'round_duration' => $intField('round_duration'),
            'security_level' => $str('security_level', 40),
            'gamestate' => $intField('gamestate'),
            'map_age' => $str('map_age', 80),
            'host' => $str('host', 80),
            'enter' => $enter,
        ];
    }

    /** Parse player count from a raw BYOND Topic response (TG/SS13 "?status"), or null if invalid. */
    public static function parseByondTopicPlayers(?string $raw): ?int
    {
        $status = self::parseByondTopicStatus($raw);

        return $status === null ? null : $status['players'];
    }

    /**
     * Count the people and games in the card game server's list of matches, or null if it isn't one.
     * Names and ids in the list are only counted, never kept.
     *
     * @return ?array{players: int, games: int, waiting: int}
     */
    public static function parseCardServerMatches(?string $raw): ?array
    {
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data) || ($data['ok'] ?? null) !== true || ! is_array($data['matches'] ?? null)) {
            return null;
        }
        $people = [];
        $games = $waiting = 0;
        foreach ($data['matches'] as $match) {
            if (! is_array($match)) {
                continue;
            }
            ($match['stage'] ?? null) === 'waiting' ? $waiting++ : $games++;
            foreach (is_array($match['players'] ?? null) ? $match['players'] : [] as $player) {
                $id = is_array($player) ? ($player['id'] ?? null) : null;
                if (is_string($id) && $id !== '' && ! str_starts_with($id, self::CARD_SERVER_COMPUTER)) {
                    $people[strtolower($id)] = true;
                }
            }
        }

        return ['players' => count($people), 'games' => $games, 'waiting' => $waiting];
    }

    /** Ask the card game server on this machine for its matches. The list needs no token. */
    private static function probeCardServerAsync(\React\EventLoop\LoopInterface $loop, string $host, int $port, float $timeout = 3.0): PromiseInterface
    {
        $browser = (new Browser(new Connector(['tcp' => true, 'tls' => false, 'unix' => false, 'dns' => false, 'timeout' => $timeout], $loop), $loop))
            ->withTimeout($timeout)
            ->withFollowRedirects(false)
            ->withResponseBuffer(1048576);

        return $browser->get("http://{$host}:{$port}/api/v1/matches")->then(
            static fn (ResponseInterface $response): ?array => $response->getStatusCode() === 200 ? self::parseCardServerMatches((string) $response->getBody()) : null,
            static fn (\Throwable $e): ?array => null,
        );
    }

    /** Non-blocking BYOND Topic "?status" probe via React\Socket\Connector. */
    private static function probeByondTopicAsync(\React\EventLoop\LoopInterface $loop, string $host, int $port, float $timeout = 3.0): PromiseInterface
    {
        $connector = new Connector(['timeout' => $timeout, 'dns' => false], $loop);
        $deferred = new \React\Promise\Deferred();
        $settled = false;
        $finish = static function (?array $status) use (&$settled, $deferred): void {
            if (! $settled) {
                $settled = true;
                $deferred->resolve($status);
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
                            $finish(self::parseByondTopicStatus($buffer));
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
                    $finish(self::parseByondTopicStatus($buffer));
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

    /**
     * @param callable(string): ?string $loadMessageId
     * @param callable(string, string): void $saveMessageId
     * @param ?callable(string, \Throwable): void $onError
     */
    private function upsertStatusCard(
        object $channel,
        string $channelId,
        MessageBuilder $builder,
        callable $loadMessageId,
        callable $saveMessageId,
        ?callable $onError,
    ): void {
        $serialized = json_encode($builder->jsonSerialize(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $hash = hash('sha256', is_string($serialized) ? $serialized : '');
        if (! ($this->messageIdLoaded[$channelId] ?? false)) {
            $this->messageIds[$channelId] = $loadMessageId($channelId);
            $this->messageIdLoaded[$channelId] = true;
        }
        $existingId = $this->messageIds[$channelId] ?? null;
        if ($existingId !== null && ($this->lastCardHash[$channelId] ?? null) === $hash) {
            return;
        }
        $this->cardUpdateInFlight[$channelId] = true;

        $fail = function (\Throwable $e) use ($channelId, $onError): void {
            unset($this->lastCardHash[$channelId], $this->cardUpdateInFlight[$channelId]);
            if ($onError !== null) {
                $onError($channelId, $e);
            }
        };
        $sendFresh = function () use ($channel, $channelId, $builder, $hash, $saveMessageId, $fail): void {
            $channel->sendMessage($builder)->then(
                function (object $sent) use ($channelId, $hash, $saveMessageId): void {
                    $id = (string) ($sent->id ?? '');
                    if ($id !== '') {
                        $this->messageIds[$channelId] = $id;
                        $saveMessageId($channelId, $id);
                    }
                    $this->lastCardHash[$channelId] = $hash;
                    unset($this->cardUpdateInFlight[$channelId]);
                },
                $fail
            );
        };

        if ($existingId === null || ! isset($channel->messages)) {
            $sendFresh();

            return;
        }

        $channel->messages->fetch($existingId)->then(
            function (?object $message) use ($builder, $channelId, $hash, $sendFresh): void {
                if ($message === null) {
                    $sendFresh();

                    return;
                }
                $message->edit($builder)->then(
                    function () use ($channelId, $hash): void {
                        $this->lastCardHash[$channelId] = $hash;
                        unset($this->cardUpdateInFlight[$channelId]);
                    },
                    function () use ($message, $sendFresh): void {
                        // Legacy non-V2 messages cannot be edited into IS_COMPONENTS_V2; delete and re-send.
                        $delete = $message->delete();
                        if ($delete instanceof PromiseInterface) {
                            $delete->then(null, static fn (): null => null);
                        }
                        $sendFresh();
                    }
                );
            },
            static function () use ($sendFresh): void {
                $sendFresh();
            }
        );
    }

    /** @param array<string, mixed> $target */
    private function buildRegionGroupCard(array $target, ?string $channelName, ?string $playUrl): Container
    {
        $groupFile = (string) $target['region_group'];
        $state = $this->groups[$groupFile] ?? null;
        $servers = $state['servers'] ?? [];
        $worlds = $state['worlds'] ?? [];
        $stateLabel = self::regionGroupStateLabel($worlds);
        [$accent, $dot] = self::stateVisuals($stateLabel);

        $title = self::resolveTitle($target, $state['groupName'] ?? '', $channelName);
        $fields = $stateLabel === 'Online' ? self::parseServerdataFields($state['frontData'] ?? null) : [];
        $meta = [];
        if (($fields['map'] ?? null) !== null && strcasecmp($fields['map'], $title) !== 0) {
            $meta[] = $fields['map'];
        }
        if (($fields['epoch'] ?? null) !== null && $fields['epoch'] !== '-' && strcasecmp($fields['epoch'], $title) !== 0) {
            $meta[] = $fields['epoch'];
        }
        if (($fields['season'] ?? null) !== null && $fields['season'] !== '-') {
            $meta[] = $fields['season'];
        }
        if (($fields['round_timer'] ?? null) !== null) {
            $meta[] = self::formatRoundTimer($fields['round_timer']);
        }
        if (($fields['joining'] ?? null) !== null) {
            $meta[] = 'Joining: '.$fields['joining'];
        }

        $header = "## {$title}\n{$dot} **{$stateLabel}**".($meta !== [] ? ' · '.implode(' · ', $meta) : '');
        $budget = 3800;
        $clip = self::makeClipper($budget);

        $container = self::startCardContainer($accent, $clip($header, 500), $playUrl);

        if (count($servers) >= 2) {
            foreach (self::formatRegionSummary($servers) as $index => [$fieldName, $fieldValue]) {
                if ($index === 0) {
                    $container->addComponent(Separator::new());
                }
                $block = ($index === 0 ? "### {$fieldName}\n" : '').$fieldValue;
                if (($text = $clip($block, 1100)) !== '') {
                    $container->addComponent(TextDisplay::new($text));
                }
            }
        }

        $addedWorldInfo = false;
        if ($stateLabel === 'Online' && isset($state['roster']) && $state['roster'] instanceof RegionRoster) {
            $grouped = count($servers) >= 2;
            [$rosterName, $rosterValue] = $state['roster']->field($grouped);
            if (($text = $clip("### {$rosterName}\n{$rosterValue}", 1100)) !== '') {
                $container->addComponent(Separator::new())->addComponent(TextDisplay::new($text));
                $addedWorldInfo = true;
            }
        }

        $towns = $state['towns'] ?? [];
        if ($stateLabel === 'Online' && $towns !== [] && class_exists(TownListing::class)) {
            $townField = TownListing::field($towns, count($servers) >= 2);
            if ($townField !== null && ($text = $clip("### {$townField[0]}\n{$townField[1]}", 900)) !== '') {
                if (! $addedWorldInfo) {
                    $container->addComponent(Separator::new());
                }
                $container->addComponent(TextDisplay::new($text));
            }
        }

        $host = self::resolveHost($target, $state['publicHost'] ?? '');
        if ($host !== '' && ($footerText = $clip("-# Host: {$host}", 250)) !== '') {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($footerText));
        }

        return $container;
    }

    /**
     * @param array<string, mixed> $target
     * @param int|array<string, mixed>|null $topicObservation
     */
    private function buildByondTopicCard(array $target, ?string $channelName, int|array|null $topicObservation, ?string $playUrl): Container
    {
        $title = self::resolveTitle($target, '', $channelName);
        $status = is_int($topicObservation)
            ? ['players' => max(0, $topicObservation)]
            : (is_array($topicObservation) ? $topicObservation : null);
        $stateLabel = $status !== null ? 'Online' : 'Offline';
        [$accent, $dot] = self::stateVisuals($stateLabel);

        $meta = [];
        if ($status !== null) {
            if (is_string($status['map_name'] ?? null) && $status['map_name'] !== '') {
                $meta[] = $status['map_name'];
            }
            if (is_string($status['mode'] ?? null) && $status['mode'] !== '') {
                $mode = $status['mode'];
                $meta[] = strtolower($mode) === $mode ? ucfirst($mode) : $mode;
            }
            if (is_int($status['round_duration'] ?? null) && $status['round_duration'] >= 0) {
                $meta[] = self::formatDurationSeconds($status['round_duration']);
            }
        }

        $header = "## {$title}\n{$dot} **{$stateLabel}**".($meta !== [] ? ' · '.implode(' · ', $meta) : '');
        $budget = 3800;
        $clip = self::makeClipper($budget);

        $container = self::startCardContainer($accent, $clip($header, 500), $playUrl);

        if ($status !== null) {
            $players = max(0, (int) ($status['players'] ?? 0));
            $details = [];
            if (is_int($status['gamestate'] ?? null)) {
                $gameStateLabel = match ($status['gamestate']) {
                    0 => 'Starting',
                    1 => 'Pre-game lobby',
                    2 => 'Setting up',
                    3 => 'In progress',
                    4 => 'Round ending',
                    default => null,
                };
                if ($gameStateLabel !== null) {
                    $details[] = "**State:** {$gameStateLabel}";
                }
            }
            if (is_int($status['games'] ?? null)) {
                $details[] = "**Games:** {$status['games']}";
            }
            if (is_int($status['waiting'] ?? null) && $status['waiting'] > 0) {
                $details[] = "**Waiting for an opponent:** {$status['waiting']}";
            }
            if (is_string($status['security_level'] ?? null) && $status['security_level'] !== '') {
                $details[] = '**Security:** '.ucfirst($status['security_level']);
            }
            if (is_string($status['map_age'] ?? null) && $status['map_age'] !== '') {
                $details[] = "**Stability:** {$status['map_age']}";
            }
            if (($status['enter'] ?? null) === false) {
                $details[] = '**Joining:** Closed';
            }
            $body = "### Online Players ({$players})\n".($details !== [] ? implode(' · ', $details) : ($players === 0 ? 'None' : "{$players} online"));
            if (($text = $clip($body, 1100)) !== '') {
                $container->addComponent(Separator::new())->addComponent(TextDisplay::new($text));
            }
        }

        $footerParts = [];
        if ($status !== null && is_string($status['round_id'] ?? null) && $status['round_id'] !== '') {
            $footerParts[] = "Round `{$status['round_id']}`";
        }
        $host = self::resolveHost($target, is_string($status['host'] ?? null) ? $status['host'] : '');
        if ($host !== '') {
            $footerParts[] = "Host: {$host}";
        }
        if ($footerParts !== [] && ($footerText = $clip('-# '.implode(' · ', $footerParts), 250)) !== '') {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($footerText));
        }

        return $container;
    }

    private function pollRegionGroup(string $groupFile): void
    {
        if (! class_exists(RegionRoster::class)) {
            require_once __DIR__.'/RegionRoster.php';
        }
        if (! class_exists(TownListing::class)) {
            require_once __DIR__.'/TownListing.php';
        }
        $state = $this->groups[$groupFile] ?? [
            'stamp' => '',
            'groupName' => '',
            'publicHost' => '',
            'frontDoorDir' => '',
            'regions' => [],
            'keptDown' => [],
            'heartbeats' => [],
            'roster' => new RegionRoster(),
            'servers' => [],
            'worlds' => [],
            'towns' => [],
            'frontData' => null,
        ];
        $stamp = GameGroupSwitch::stamp($groupFile);
        if ($stamp !== $state['stamp']) {
            $group = GameGroupSwitch::read($groupFile);
            if ($group !== null) {
                $root = rtrim($group['root'], '/\\');
                $regions = [];
                $dirs = [];
                $keptDown = [];
                $rawRegions = GameGroupSwitch::regions($group);
                foreach ($rawRegions as $region) {
                    $dir = $root.'/'.$region['id'];
                    $dirs[] = $dir;
                    $regions[] = [
                        'id' => $region['id'],
                        'name' => GameGroupSwitch::name($region),
                        'dir' => $dir,
                    ];
                    if (GameGroupSwitch::keptDown($region)) {
                        $keptDown[$dir] = true;
                    }
                }
                $frontDoor = GameGroupSwitch::frontDoor($group);
                $state['frontDoorDir'] = $frontDoor !== null ? $root.'/'.$frontDoor['id'] : ($dirs[0] ?? '');
                $state['groupName'] = self::groupDisplayName($group, $rawRegions);
                $state['publicHost'] = is_string($group['public_host'] ?? null) ? self::cleanText($group['public_host'], 120) : '';
                $state['regions'] = $regions;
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
        $servers = [];
        $towns = [];
        $frontData = null;
        $fallbackData = null;
        foreach ($state['regions'] as $region) {
            $dir = $region['dir'];
            $name = $region['name'];
            if (isset($state['keptDown'][$dir])) {
                unset($state['heartbeats'][$dir]);
                $servers[] = ['name' => $name, 'state' => 'off', 'reason' => 'Not running', 'players' => []];
                continue;
            }
            $hb = $state['heartbeats'][$dir] ??= new ServerHeartbeat($dir.'/serverdata.txt', $this->clock, $this->reader);
            $obs = $hb->poll();
            $players = $obs['state'] === 'advancing' ? self::parseServerdataPlayers($obs['data']) : [];
            $servers[] = [
                'name' => $name,
                'state' => $obs['state'],
                'reason' => $obs['reason'],
                'players' => $players,
            ];
            if ($obs['state'] === 'advancing' && is_string($obs['data'])) {
                if ($dir === $state['frontDoorDir']) {
                    $frontData = $obs['data'];
                } elseif ($fallbackData === null) {
                    $fallbackData = $obs['data'];
                }
                if (($regionTowns = TownListing::fromServerdata($obs['data'])) !== []) {
                    $towns[$name] = $regionTowns;
                }
            }
        }
        $now = $this->clock ? ($this->clock)() : hrtime(true) / 1e9;
        $state['servers'] = $servers;
        $state['worlds'] = $state['roster']->observe($servers, $now);
        $state['towns'] = $towns;
        $state['frontData'] = $frontData ?? $fallbackData;
        $this->groups[$groupFile] = $state;
    }

    /** @param list<array{state: string, reason: string, players: list<string>}> $worlds */
    private static function regionGroupStateLabel(array $worlds): string
    {
        if ($worlds === []) {
            return 'Unknown';
        }
        $waiting = false;
        foreach ($worlds as $world) {
            if (($world['state'] ?? '') === 'advancing') {
                return 'Online';
            }
            if (($world['state'] ?? '') === 'unknown' && ($world['reason'] ?? '') !== ServerHeartbeat::MISSING) {
                $waiting = true;
            }
        }

        return $waiting ? 'Unknown' : 'Offline';
    }

    /** @return array{0: int, 1: string} Accent color and status emoji dot */
    private static function stateVisuals(string $stateLabel): array
    {
        return match ($stateLabel) {
            'Online' => [0x2ecc71, '🟢'],
            'Offline' => [0x4f545c, '⚫'],
            default => [0x95a5a6, '⚪'],
        };
    }

    private static function startCardContainer(int $accent, string $headerText, ?string $playUrl): Container
    {
        $container = Container::new()->setAccentColor($accent);
        if ($playUrl !== null) {
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($headerText))
                    ->setAccessory(Button::link($playUrl)->setLabel('Play'))
            );
        } else {
            $container->addComponent(TextDisplay::new($headerText));
        }

        return $container;
    }

    /**
     * Format multi-region Online / Checking / Offline summary chunks (mirrors GameServer::serverFields).
     *
     * @param list<array{name: string, state: string, reason: string, players: list<string>}> $servers
     * @return list<array{0: string, 1: string}>
     */
    private static function formatRegionSummary(array $servers): array
    {
        $cleanName = static function (array $server): string {
            $raw = trim((string) ($server['name'] ?? ''));
            $plain = str_replace(['\\', '*', '_', '~', '`', '|', '>'], '', $raw !== '' ? $raw : 'Server');

            return mb_strcut($plain !== '' ? $plain : 'Server', 0, 128, 'UTF-8');
        };

        $online = [];
        $checking = [];
        $offline = [];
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
            $lines[] = "🟢 **{$entry['name']}** — {$count} ".($count === 1 ? 'player' : 'players');
        }
        if ($checking !== []) {
            $lines[] = self::compactGroupLine('⚪', 'Checking', $checking);
        }
        if ($offline !== []) {
            $lines[] = self::compactGroupLine('⚫', 'Offline', $offline);
        }
        if ($lines === []) {
            $lines[] = 'No servers configured.';
        }

        $chunks = [];
        $value = '';
        foreach ($lines as $line) {
            if ($value !== '' && strlen($value) + 1 + strlen($line) > 1024) {
                $chunks[] = $value;
                $value = '';
            }
            $value = $value === '' ? mb_strcut($line, 0, 1024, 'UTF-8') : $value."\n".$line;
        }
        if ($value !== '') {
            $chunks[] = $value;
        }
        $chunks = array_slice($chunks, 0, 3);
        $header = 'Servers ('.count($online).'/'.count($servers).' online)';

        return array_map(
            static fn (string $chunk, int $index): array => [$index === 0 ? $header : "\u{200B}", $chunk],
            $chunks,
            array_keys($chunks)
        );
    }

    /** @param list<string> $names */
    private static function compactGroupLine(string $dot, string $label, array $names): string
    {
        $prefix = "{$dot} **{$label} (".count($names).'):** ';
        $full = $prefix.implode(', ', $names);
        if (strlen($full) <= 1024) {
            return $full;
        }
        $shown = [];
        $total = count($names);
        foreach ($names as $i => $name) {
            $remaining = $total - ($i + 1);
            $suffix = $remaining > 0 ? " (+{$remaining} more)" : '';
            $candidate = $prefix.implode(', ', [...$shown, $name]).$suffix;
            if (strlen($candidate) > 1024) {
                $rest = $total - count($shown);
                $line = $shown === []
                    ? mb_strcut($prefix."{$total} servers", 0, 1024, 'UTF-8')
                    : $prefix.implode(', ', $shown)." (+{$rest} more)";

                return mb_strcut($line, 0, 1024, 'UTF-8');
            }
            $shown[] = $name;
        }

        return mb_strcut($prefix.implode(', ', $shown), 0, 1024, 'UTF-8');
    }

    /** @param array<string, mixed> $group @param list<array<string, mixed>> $regions */
    private static function groupDisplayName(array $group, array $regions): string
    {
        if (is_string($group['name'] ?? null) && trim($group['name']) !== '') {
            return self::cleanText($group['name'], 80);
        }
        if (count($regions) === 1) {
            return self::cleanText(GameGroupSwitch::name($regions[0]), 80);
        }
        if (is_string($group['group'] ?? null) && trim($group['group']) !== '') {
            return self::cleanText(ucwords(str_replace(['-', '_'], ' ', trim($group['group']))), 80);
        }

        return '';
    }

    /** @param array<string, mixed> $target */
    private static function resolveTitle(array $target, string $groupName, ?string $channelName): string
    {
        if (is_string($target['name'] ?? null) && trim($target['name']) !== '') {
            return self::cleanText($target['name'], 80);
        }
        if ($groupName !== '') {
            return $groupName;
        }
        if (is_string($channelName) && trim($channelName) !== '') {
            $prefix = preg_match('/^(.*)-(?:[0-9]+|offline|unknown)$/sD', trim($channelName), $match) === 1
                ? $match[1]
                : trim($channelName);
            $pretty = self::cleanText(ucwords(str_replace(['-', '_'], ' ', $prefix)), 80);
            if ($pretty !== '') {
                return $pretty;
            }
        }

        return 'Server';
    }

    /** @param array<string, mixed> $target */
    private static function resolveHost(array $target, string $fallback): string
    {
        if (is_string($target['host'] ?? null) && trim($target['host']) !== '') {
            return self::cleanText($target['host'], 120);
        }

        return self::cleanText($fallback, 120);
    }

    /** @param array<string, mixed> $target */
    private static function resolvePlayUrl(array $target): ?string
    {
        if (! array_key_exists('play', $target) || $target['play'] === null || $target['play'] === []) {
            return null;
        }
        if (! class_exists(ServerPlayLink::class)) {
            require_once __DIR__.'/ServerPlayLink.php';
        }
        try {
            $link = ServerPlayLink::fromConfig($target['play'], (string) ($target['channel'] ?? 'status'), 'byond');

            return $link?->url;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private static function formatRoundTimer(string $time): string
    {
        [$hours, $minutes] = array_map('intval', explode(':', $time) + [0, 0]);
        $days = intdiv($hours, 24);
        $hours %= 24;

        return ($days > 0 ? $days.'d' : '').($hours > 0 ? $hours.'h' : '').$minutes.'m';
    }

    private static function formatDurationSeconds(int $seconds): string
    {
        $seconds = max(0, $seconds);
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return ($days > 0 ? $days.'d' : '').($hours > 0 ? $hours.'h' : '').$minutes.'m';
    }

    private static function cleanText(string $text, int $max): string
    {
        $text = trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text) ?? '');
        $text = str_replace(['`', '@', '<', '>'], '', $text);

        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, max(0, $max - 1))).'…';
    }

    /** @return \Closure(string, int): string */
    private static function makeClipper(int &$budget): \Closure
    {
        return static function (string $text, int $max) use (&$budget): string {
            $limit = min($max, $budget);
            if ($limit <= 0) {
                return '';
            }
            $out = mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, max(0, $limit - 1))).'…';
            $budget -= mb_strlen($out);

            return $out;
        };
    }
}
