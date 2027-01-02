<?php

declare(strict_types=1);

namespace Civ13\Benchmarks;

use Civ13\Civ13;
use Civ13\GameServer;
use Civ13\HttpHandler;
use Civ13\HttpServiceManager;
use Civ13\Moderator;
use Civ13\PromiseMiddleware;
use Civ13\Verifier;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Helpers\Collection;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message;
use Discord\Parts\Embed\Embed;
use Discord\Parts\Guild\Guild;
use Discord\Parts\User\Member;
use Discord\Parts\User\User;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

final class BenchmarkHarness
{
    public static function createTempDir(string $prefix): string
    {
        $dir = rtrim(sys_get_temp_dir(), "\\/") . DIRECTORY_SEPARATOR . $prefix . '-' . bin2hex(random_bytes(6));
        if (! mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Failed to create temp directory: {$dir}");
        }

        return $dir;
    }

    public static function removeDir(string $path): void
    {
        if (! file_exists($path) && ! is_link($path)) {
            return;
        }
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        $items = @scandir($path);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                self::removeDir($path . DIRECTORY_SEPARATOR . $item);
            }
        }
        @rmdir($path);
    }

    /**
     * Deterministic pseudo-random integer in [$min, $max] using LCG.
     */
    public static function nextInt(int &$seed, int $min, int $max): int
    {
        $seed = ($seed * 1103515245 + 12345) & 0x7FFFFFFF;
        $span = $max - $min + 1;

        return $min + ($seed % $span);
    }

    /**
     * Measures a benchmark workload using hrtime(true) and memory deltas.
     *
     * @param callable():void       $fn            Executed $iterations times; each call performs $opsPerCall logical ops.
     * @param callable(int):void    $perIterFn     Optional: receives 0-based iteration index.
     */
    public static function measure(
        string $name,
        int $iterations,
        int $opsPerCall,
        callable $fn,
        int $warmup = 0,
        array $assertions = [],
        array $extra = []
    ): array {
        if ($iterations < 1 || $opsPerCall < 1) {
            throw new \InvalidArgumentException('Iterations and opsPerCall must be >= 1');
        }
        for ($w = 0; $w < $warmup; $w++) {
            $fn($w);
        }

        gc_collect_cycles();
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $memBefore = memory_get_usage(false);
        $peakBefore = memory_get_peak_usage(false);

        $latenciesNs = [];
        $latenciesNs = array_fill(0, $iterations, 0);
        $totalStart = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            $t0 = hrtime(true);
            $fn($i);
            $latenciesNs[$i] = hrtime(true) - $t0;
        }
        $totalNs = hrtime(true) - $totalStart;

        $memAfter = memory_get_usage(false);
        $peakAfter = memory_get_peak_usage(false);

        $latenciesMs = array_map(static fn (int $ns): float => $ns / 1_000_000.0, $latenciesNs);
        sort($latenciesMs);

        $count = count($latenciesMs);
        $sumMs = array_sum($latenciesMs);
        $elapsedMs = $totalNs / 1_000_000.0;
        $totalOps = $iterations * $opsPerCall;
        $throughput = $elapsedMs > 0.0 ? ($totalOps / ($elapsedMs / 1000.0)) : 0.0;

        $percentile = static function (array $sorted, float $p) use ($count): float {
            if ($count === 0) {
                return 0.0;
            }
            $idx = ($count - 1) * $p;
            $lo = (int) floor($idx);
            $hi = (int) ceil($idx);
            if ($lo === $hi) {
                return $sorted[$lo];
            }
            $frac = $idx - $lo;

            return $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * $frac;
        };

        return [
            'name' => $name,
            'iterations' => $iterations,
            'ops_per_call' => $opsPerCall,
            'total_ops' => $totalOps,
            'elapsed_ms' => round($elapsedMs, 4),
            'throughput_ops_per_sec' => round($throughput, 2),
            'latency_ms' => [
                'mean' => round($sumMs / $count, 4),
                'p50' => round($percentile($latenciesMs, 0.50), 4),
                'p95' => round($percentile($latenciesMs, 0.95), 4),
                'p99' => round($percentile($latenciesMs, 0.99), 4),
                'min' => round($latenciesMs[0], 4),
                'max' => round($latenciesMs[$count - 1], 4),
            ],
            'memory' => [
                'delta_bytes' => $memAfter - $memBefore,
                'peak_delta_bytes' => max(0, $peakAfter - $peakBefore),
                'peak_bytes' => $peakAfter,
            ],
            'assertions' => $assertions,
            'extra' => $extra,
        ];
    }

    public static function assertTrue(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new \RuntimeException('Benchmark parity assertion failed: ' . $message);
        }
    }

    public static function inert(string $class): object
    {
        return (new \ReflectionClass($class))->newInstanceWithoutConstructor();
    }

    public static function createNullLogger(string $name = 'benchmark'): Logger
    {
        return new Logger($name, [new NullHandler()]);
    }

    public static function createFakeDiscord(string $guildId = '468979034571931648', string $ownerId = '999999999999999999', array $channels = []): BenchmarkFakeDiscord
    {
        return new BenchmarkFakeDiscord($guildId, $ownerId, $channels);
    }

    public static function createBaseCiv13(string $tempDir, ?BenchmarkFakeDiscord $discord = null, ?Logger $logger = null): BenchmarkCiv13
    {
        if (! is_dir($tempDir . DIRECTORY_SEPARATOR . 'json')) {
            mkdir($tempDir . DIRECTORY_SEPARATOR . 'json', 0700, true);
        }
        $logger ??= self::createNullLogger();
        $discord ??= self::createFakeDiscord();

        $civ13 = self::inert(BenchmarkCiv13::class);
        $civ13->discord = $discord;
        $civ13->logger = $logger;
        $civ13->loop = Loop::get();
        if (! $civ13->loop instanceof StreamSelectLoop) {
            $civ13->loop = new StreamSelectLoop();
        }
        if ((new \ReflectionClass(Civ13::class))->hasProperty('then')) {
            (new \ReflectionProperty(Civ13::class, 'then'))->setValue($civ13, new PromiseMiddleware(null, null));
        }
        $civ13->ready = false;
        $civ13->passive_guild_events = false;
        $civ13->civ13_guild_id = '468979034571931648';
        $civ13->owner_id = '999999999999999999';
        $civ13->technician_id = '888888888888888888';
        $civ13->command_symbol = '!';
        $civ13->allow_mention_prefix = false;
        $civ13->filecache_path = rtrim($tempDir, "\\/") . DIRECTORY_SEPARATOR . 'json' . DIRECTORY_SEPARATOR;
        $civ13->discord_formatted = 'discord.gg/civ13';
        $civ13->role_ids = [
            'Owner' => '100000000000000001',
            'Chief Technical Officer' => '100000000000000002',
            'Ambassador' => '100000000000000003',
            'Admin' => '100000000000000004',
            'Verified' => '100000000000000005',
            'SS14 Verified' => '100000000000000006',
            'Banished' => '100000000000000007',
            'Permabanished' => '100000000000000008',
            'Paroled' => '100000000000000009',
        ];
        $civ13->channel_ids = [
            'staff_bot' => '200000000000000001',
            'parole_logs' => '200000000000000002',
        ];
        $civ13->enabled_gameservers = [];
        $civ13->gameservers = [];
        $civ13->civ14_enabled_gameservers = [];
        $civ13->permitted = [];
        $civ13->softbanned = [];
        $civ13->paroled = [];
        $civ13->seen_players = [];
        $civ13->ages = [];
        $civ13->ip_data = [];
        $civ13->blacklisted_regions = [];
        $civ13->ooc_badwords = [];
        $civ13->ic_badwords = [];
        $civ13->ooc_badwords_warnings = [];
        $civ13->ic_badwords_warnings = [];
        $civ13->functions = ['message' => []];
        $civ13->folders = [];
        $civ13->files = [];
        $civ13->ss14verifier = null;
        $civ13->calendarSync = null;
        $civ13->options = [
            'http_key' => 'benchmark-secret-key',
            'http_whitelist' => ['127.0.0.1'],
            'discover_external_ip' => false,
        ];

        $verifier = new BenchmarkFakeVerifier();
        $civ13->verifier = $verifier;

        $moderator = self::inert(Moderator::class);
        $moderator->civ13 = $civ13;
        $moderator->discord = $discord;
        $moderator->logger = $logger;
        $moderator->ready = true;
        $civ13->moderator = $moderator;

        $httpHandler = self::inert(HttpHandler::class);
        $httpHandler->civ13 = $civ13;
        $httpHandler->discord = $discord;
        $httpHandler->logger = $logger;
        $httpHandler->external_ip = '127.0.0.1';
        (new \ReflectionProperty(HttpHandler::class, 'key'))->setValue($httpHandler, 'benchmark-secret-key');
        (new \ReflectionProperty(HttpHandler::class, 'attributes'))->setValue($httpHandler, [
            'handlers' => [],
            'whitelisted' => [],
            'match_methods' => [],
            'descriptions' => [],
            'whitelist' => ['127.0.0.1'],
            'ratelimits' => [],
        ]);
        (new \ReflectionMethod(HttpHandler::class, 'afterConstruct'))->invoke($httpHandler);

        $httpService = self::inert(HttpServiceManager::class);
        $httpService->civ13 = $civ13;
        $httpService->discord = $discord;
        $httpService->logger = $logger;
        $httpService->httpHandler = $httpHandler;
        $civ13->httpServiceManager = $httpService;

        return $civ13;
    }

    public static function createGameServer(Civ13 $civ13, string $key, string $name, string $baseDir, array $overrides = []): GameServer
    {
        if (! is_dir($baseDir . DIRECTORY_SEPARATOR . 'SQL')) {
            mkdir($baseDir . DIRECTORY_SEPARATOR . 'SQL', 0700, true);
        }
        if (! is_dir($baseDir . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'logs')) {
            mkdir($baseDir . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'logs', 0700, true);
        }
        $options = array_merge([
            'key' => $key,
            'name' => $name,
            'ip' => '127.0.0.1',
            'port' => '1714',
            'host' => 'local',
            'basedir' => $baseDir,
            'enabled' => true,
            'supported' => true,
            'legacy' => true,
            'moderate' => true,
            'panic_bunker' => false,
            'log_attacks' => true,
            'legacy_relay' => false,
            'playercount' => '',
            'discussion' => '',
            'ooc' => '',
            'lobby' => '',
            'asay' => '',
            'ic' => '',
            'transit' => '',
            'adminlog' => '',
            'debug' => '',
            'garbage' => '',
            'runtime' => '',
            'attack' => '',
        ], $overrides);

        $gs = new GameServer($civ13, $options);
        $civ13->enabled_gameservers[$key] = $gs;
        $civ13->gameservers[$key] = $gs;

        return $gs;
    }
}

class BenchmarkCiv13 extends Civ13
{
    public array $sentMessages = [];
    public array $replyMessages = [];

    public function createEmbed(?bool $footer = true, int $color = 0xE1452D): Embed
    {
        $discord = BenchmarkHarness::inert(Discord::class);
        (new \ReflectionProperty(Discord::class, 'collectionClass'))->setValue($discord, Collection::class);
        $embed = BenchmarkHarness::inert(Embed::class);
        (new \ReflectionProperty(Embed::class, 'discord'))->setValue($embed, $discord);

        return $embed;
    }

    public function sendMessage(Channel|\Discord\Parts\Thread\Thread|string $channel, MessageBuilder|string $content, string $file_name = 'message.txt', bool $prevent_mentions = false): PromiseInterface
    {
        $this->sentMessages[] = [$channel, $content, $prevent_mentions];

        return resolve(null);
    }

    public function reply(Message|\Discord\Parts\Thread\Thread $message, string $content, string $file_name = 'message.txt', bool $prevent_mentions = false): PromiseInterface
    {
        $this->replyMessages[] = [$message, $content, $prevent_mentions];

        return resolve(null);
    }

    public function getIpData(string $ip): array
    {
        return ['countryCode' => 'US'];
    }

    public function getByondAge(string $ckey): string|false
    {
        return '2020-01-01';
    }
}

final class BenchmarkFakeVerifier extends Verifier
{
    /** @var array<string, array{ss13: string, discord: string}> */
    public array $bySs13 = [];
    /** @var array<string, array{ss13: string, discord: string}> */
    public array $byDiscord = [];

    public function __construct()
    {
    }

    public function seed(string $ckey, string $discordId): void
    {
        $item = ['ss13' => $ckey, 'discord' => $discordId];
        $this->bySs13[$ckey] = $item;
        $this->byDiscord[$discordId] = $item;
    }

    public function get(string $discrim, $key): mixed
    {
        return match ($discrim) {
            'ss13' => $this->bySs13[(string) $key] ?? null,
            'discord' => $this->byDiscord[(string) $key] ?? null,
            default => null,
        };
    }

    public function getVerifiedItem(Member|User|array|string $input): ?array
    {
        if (is_string($input)) {
            $clean = Civ13::sanitizeInput($input);

            return $this->byDiscord[$clean] ?? $this->bySs13[$clean] ?? null;
        }
        if ($input instanceof Member || $input instanceof User) {
            return $this->byDiscord[$input->id] ?? null;
        }
        if (is_array($input)) {
            if (isset($input['discord'])) {
                return $this->byDiscord[(string) $input['discord']] ?? null;
            }
            if (isset($input['ss13'])) {
                return $this->bySs13[(string) $input['ss13']] ?? null;
            }
        }

        return null;
    }

    public function getVerifiedUser(Member|User|array|string|null $input): ?User
    {
        return null;
    }

    public function getVerifiedMember(Member|User|array|string|null $input): ?Member
    {
        return null;
    }
}

final class BenchmarkFakeMessage extends Message
{
    public array $fixture = [];
    public int $replyCount = 0;
    public int $reactCount = 0;

    public static function make(array $props): self
    {
        $m = BenchmarkHarness::inert(self::class);
        $m->fixture = $props;

        return $m;
    }

    public function __get(string $name): mixed
    {
        return $this->fixture[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->fixture[$name]);
    }

    public function reply($message): PromiseInterface
    {
        $this->replyCount++;

        return resolve(null);
    }

    public function react($emoticon): PromiseInterface
    {
        $this->reactCount++;

        return resolve(null);
    }
}

final class BenchmarkFakeUser extends User
{
    public array $fixture = [];

    public static function make(string $id, string $username = 'user', bool $bot = false): self
    {
        $u = BenchmarkHarness::inert(self::class);
        $u->fixture = [
            'id' => $id,
            'username' => $username,
            'global_name' => $username,
            'bot' => $bot,
        ];

        return $u;
    }

    public function __get(string $name): mixed
    {
        return $this->fixture[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->fixture[$name]);
    }
}

final class BenchmarkFakeMember extends Member
{
    public array $fixture = [];

    public static function make(string $id, array $roleIds = [], string $nick = 'Member'): self
    {
        $m = BenchmarkHarness::inert(self::class);
        $roles = new Collection([], 'id');
        foreach ($roleIds as $rid) {
            $roles->pushItem((object) ['id' => $rid]);
        }
        $m->fixture = [
            'id' => $id,
            'nick' => $nick,
            'displayname' => $nick,
            'roles' => $roles,
        ];

        return $m;
    }

    public function __get(string $name): mixed
    {
        return $this->fixture[$name] ?? null;
    }

    public function __isset(string $name): bool
    {
        return isset($this->fixture[$name]);
    }
}

final class BenchmarkFakeChannel extends Channel
{
    public int $sends = 0;
    public int $fetches = 0;
    public object $messages;
    public ?BenchmarkFakeStoredMessage $stored = null;

    public static function make(string $id, string $name = 'channel'): self
    {
        $ch = BenchmarkHarness::inert(self::class);
        $ch->attributes['id'] = $id;
        $ch->attributes['name'] = $name;
        $ch->messages = new class($ch) {
            public function __construct(private BenchmarkFakeChannel $ch) {}

            public function fetch(string $id): PromiseInterface
            {
                $this->ch->fetches++;

                return resolve($this->ch->stored);
            }
        };

        return $ch;
    }

    public function sendMessage($message, bool $tts = false, $embed = null, $allowed_mentions = null, $replyTo = null): PromiseInterface
    {
        $this->sends++;
        $this->stored = BenchmarkFakeStoredMessage::make('158670745800000000' . $this->sends);

        return resolve($this->stored);
    }
}

final class BenchmarkFakeStoredMessage extends Message
{
    public int $edits = 0;

    public static function make(string $id): self
    {
        $m = BenchmarkHarness::inert(self::class);
        $m->attributes['id'] = $id;

        return $m;
    }

    public function edit(MessageBuilder $message): PromiseInterface
    {
        $this->edits++;

        return resolve($this);
    }
}

final class BenchmarkFakeDiscord extends Discord
{
    public string $id = '777777777777777777';
    public string $username = 'CivilizationBot';
    /** @var array<string, list<callable>> */
    public array $eventListeners = [];
    public object $guilds;
    public object $users;
    /** @var array<string, Channel> */
    public array $channelsById = [];
    public object $fakeGuild;

    public function __construct(string $guildId, string $ownerId, array $channels = [])
    {
        $this->channelsById = $channels;
        $channelsRepo = new class($this) {
            public function __construct(private BenchmarkFakeDiscord $discord) {}

            public function get(string $key, string $val): ?Channel
            {
                return $this->discord->channelsById[$val] ?? null;
            }
        };
        $membersRepo = new class {
            public array $items = [];

            public function get(string $key, string $val): mixed
            {
                return $this->items[$val] ?? null;
            }

            public function filter(callable $cb): array
            {
                return array_filter($this->items, $cb);
            }
        };
        $this->fakeGuild = new class($guildId, $ownerId, $channelsRepo, $membersRepo) {
            public function __construct(
                public string $id,
                public string $owner_id,
                public object $channels,
                public object $members
            ) {}
        };
        $this->guilds = new class($this->fakeGuild) {
            public function __construct(private object $guild) {}

            public function get(string $key, string $val): ?object
            {
                return $val === $this->guild->id ? $this->guild : null;
            }
        };
        $this->users = new class {
            public function get(string $key, string $val): mixed
            {
                return null;
            }
        };
    }

    public function addChannel(Channel $channel): void
    {
        $this->channelsById[(string) $channel->id] = $channel;
    }

    public function getChannel($channel_id): ?Channel
    {
        return $this->channelsById[(string) $channel_id] ?? null;
    }

    public function on($event, callable $listener)
    {
        $this->eventListeners[(string) $event][] = $listener;

        return $this;
    }

    public function once($event, callable $listener)
    {
        return $this->on($event, $listener);
    }

    public function dispatchEvent(string $event, mixed ...$args): void
    {
        foreach ($this->eventListeners[$event] ?? [] as $listener) {
            $listener(...$args);
        }
    }
}
