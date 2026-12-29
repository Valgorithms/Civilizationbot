<?php

declare(strict_types=1);

// Offline contract test for GameServer status card stateless Log button + payload deduplication.
// Uses explicit DiscordPHP dependencies via autoloader with temporary storage and fake Discord objects.
$loader = require ($argv[1] ?? __DIR__.'/../../vendor/autoload.php');
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Civ13;
use Civ13\GameServer;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message;
use Discord\Parts\Interactions\Interaction;
use Discord\WebSockets\Event;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

function gsPerfCheck(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

final class PerfFakeDiscord extends Discord
{
    /** @var array<string, list<callable>> */
    public array $eventListeners = [];
    public object $guilds;

    public function __construct(object $guilds)
    {
        $this->guilds = $guilds;
    }

    public function on($event, callable $listener)
    {
        $this->eventListeners[(string) $event][] = $listener;

        return $this;
    }

    public function emitInteraction(Interaction $interaction): void
    {
        foreach ($this->eventListeners[Event::INTERACTION_CREATE] ?? [] as $listener) {
            $listener($interaction);
        }
    }
}

final class PerfFakeMessage extends Message
{
    public int $edits = 0;

    public static function make(string $id): self
    {
        $m = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $m->attributes['id'] = $id;

        return $m;
    }

    public function edit(MessageBuilder $message): PromiseInterface
    {
        $this->edits++;

        return resolve($this);
    }
}

final class PerfFakeChannel extends Channel
{
    public int $sends = 0;
    public int $fetches = 0;
    public object $messages;
    public ?PerfFakeMessage $stored = null;

    public static function make(string $id): self
    {
        $ch = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $ch->attributes['id'] = $id;
        $ch->messages = new class($ch) {
            public function __construct(private PerfFakeChannel $ch) {}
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
        $this->stored = PerfFakeMessage::make('158670745800000000'.$this->sends);

        return resolve($this->stored);
    }
}

final class PerfFakeInteraction extends Interaction
{
    public int $acks = 0;
    /** @var list<string> */
    public array $followUps = [];
    private array $rawData = [];
    private object $fakeMember;

    public static function make(string $channelId, string $customId, bool $isAdmin): self
    {
        $i = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $i->attributes['channel_id'] = $channelId;
        $i->rawData = ['custom_id' => $customId];
        $i->fakeMember = (object) [
            'roles' => new class($isAdmin) {
                public function __construct(private bool $isAdmin) {}
                public function has(string $roleId): bool { return $this->isAdmin; }
            },
        ];

        return $i;
    }

    public function __get(string $name)
    {
        if ($name === 'data') {
            return $this->rawData;
        }
        if ($name === 'member') {
            return $this->fakeMember;
        }
        if ($name === 'channel_id') {
            return $this->attributes['channel_id'] ?? null;
        }

        return null;
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['data', 'member', 'channel_id'], true);
    }

    public function acknowledge(): PromiseInterface
    {
        $this->acks++;

        return resolve(null);
    }

    public function sendFollowUpMessage(MessageBuilder $builder, bool $ephemeral = false): PromiseInterface
    {
        $this->followUps[] = (string) ($builder->getContent() ?? 'file');

        return resolve(null);
    }
}

$root = sys_get_temp_dir().'/bot-gs-perf-'.bin2hex(random_bytes(8));
mkdir($root.'/json', 0700, true);
mkdir($root.'/server/data/logs', 0700, true);

try {
    $channel = PerfFakeChannel::make('1564841220583460895');
    $guild = (object) [
        'channels' => new class($channel) {
            public function __construct(private PerfFakeChannel $ch) {}
            public function get(string $key, string $val): ?PerfFakeChannel { return $val === $this->ch->id ? $this->ch : null; }
        },
    ];
    $guilds = new class($guild) {
        public function __construct(private object $guild) {}
        public function get(string $key, string $val): ?object { return $val === '468979034571931648' ? $this->guild : null; }
    };

    $discord = new PerfFakeDiscord($guilds);
    $logger = new Logger('perf-test', [new NullHandler()]);
    $civ13 = (new ReflectionClass(Civ13::class))->newInstanceWithoutConstructor();
    $civ13->discord = $discord;
    $civ13->logger = $logger;
    $civ13->loop = Loop::get();
    (new ReflectionProperty(Civ13::class, 'then'))->setValue($civ13, new \Civ13\PromiseMiddleware(null, null));
    $civ13->civ13_guild_id = '468979034571931648';
    $civ13->filecache_path = $root.'/json/';
    $civ13->role_ids = ['Admin' => '468982360659066912'];
    $civ13->gameservers = [];
    $civ13->enabled_gameservers = [];
    $httpHandler = (new ReflectionClass(\Civ13\HttpHandler::class))->newInstanceWithoutConstructor();
    $httpHandler->external_ip = '127.0.0.1';
    $httpService = (new ReflectionClass(\Civ13\HttpServiceManager::class))->newInstanceWithoutConstructor();
    $httpService->httpHandler = $httpHandler;
    $civ13->httpServiceManager = $httpService;
    $civ13->verifier = new class extends \Civ13\Verifier {
        public function __construct() {}
        public function get(string $discrim, $key): mixed { return null; }
    };

    $options = [
        'key' => 'test1714',
        'name' => 'Persistence',
        'ip' => '127.0.0.1',
        'port' => '1714',
        'host' => 'local',
        'basedir' => $root.'/server',
        'enabled' => true,
        'supported' => true,
        'playercount' => '1564841220583460895',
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
    ];
    $gs = new GameServer($civ13, $options);
    $gs->current_round = 'round-1';
    $gs->rounds = [
        'round-1' => [
            'start' => '[10:00:00]',
            'end' => null,
            'players' => [],
            'log' => '/2026/12/29/round-1.txt',
        ],
    ];

    // 1. Repeated createStatusCard() calls must NOT register any per-render listeners on $discord.
    $status = ['state' => 'advancing', 'reason' => 'ok', 'age' => 1.0, 'data' => '<b>Server Status</b>: Online;<b>Address</b>: byond://127.0.0.1:1714;<b>Map</b>: Gaia;<b>Gamemode</b>: Persistent;<b>Players</b>: 0;realtime=100;world.address=127.0.0.1;round_timer=00:10;map=Gaia;epoch=5000 B.C.;season=Fall;ckey_list=;allow_vote_restart=0;'];
    for ($i = 0; $i < 10; $i++) {
        $card = $gs->createStatusCard($status, $gs->rounds['round-1'], $status['data'], true);
        $json = json_encode($card, JSON_UNESCAPED_SLASHES);
        gsPerfCheck(str_contains($json, 'logs test1714;2026;12;29;round-1.txt'), 'Status card must keep Log button custom_id');
    }
    gsPerfCheck(($discord->eventListeners[Event::INTERACTION_CREATE] ?? []) === [], 'createStatusCard() must not leak INTERACTION_CREATE listeners');

    // 2. registerLogButtonListener() registers exactly ONE stateless listener and scopes it to the status channel.
    $gs->registerLogButtonListener();
    $gs->registerLogButtonListener();
    gsPerfCheck(count($discord->eventListeners[Event::INTERACTION_CREATE] ?? []) === 1, 'registerLogButtonListener() must be idempotent');

    // Interaction in a different channel (e.g. !getround in staff channel) must be ignored.
    $otherChannelClick = PerfFakeInteraction::make('999999999999999999', 'logs test1714;2026;12;29;round-1.txt', true);
    $discord->emitInteraction($otherChannelClick);
    gsPerfCheck($otherChannelClick->acks === 0, 'Stateless listener must ignore Log buttons outside playercount channel');

    // Interaction for a different server key must be ignored.
    $otherServerClick = PerfFakeInteraction::make('1564841220583460895', 'logs other;2026;12;29;round-1.txt', true);
    $discord->emitInteraction($otherServerClick);
    gsPerfCheck($otherServerClick->acks === 0, 'Stateless listener must ignore Log buttons for other servers');

    // Valid interaction in playercount channel is acknowledged once and handled.
    $validClick = PerfFakeInteraction::make('1564841220583460895', 'logs test1714;2026;12;29;round-1.txt', false);
    $discord->emitInteraction($validClick);
    gsPerfCheck($validClick->acks === 1 && count($validClick->followUps) === 1, 'Valid Log button click must be acknowledged once and replied to');

    // 3. updateCurrentRoundEmbedMessageBuilder() skips redundant Discord edits when payload is unchanged.
    $gs->updateCurrentRoundEmbedMessageBuilder();
    gsPerfCheck($channel->sends === 1 && $channel->fetches === 0, 'First status card update must send once');

    $gs->updateCurrentRoundEmbedMessageBuilder();
    gsPerfCheck($channel->sends === 1 && $channel->fetches === 0 && $channel->stored->edits === 0, 'Unchanged second update must skip fetch and edit');

    // Changing heartbeat state (offline -> advancing with round timer) triggers an in-place edit.
    $sdPath = $root.'/server/serverdata.txt';
    file_put_contents($sdPath, '<b>Server Status</b>: Online;<b>Address</b>: byond://127.0.0.1:1714;<b>Map</b>: Gaia;<b>Gamemode</b>: Persistent;<b>Players</b>: 0;realtime=100;world.address=127.0.0.1;round_timer=00:10;map=Gaia;epoch=5000 B.C.;season=Fall;ckey_list=;allow_vote_restart=0;');
    $gs->localServerPlayerCount(); // baseline
    file_put_contents($sdPath, '<b>Server Status</b>: Online;<b>Address</b>: byond://127.0.0.1:1714;<b>Map</b>: Gaia;<b>Gamemode</b>: Persistent;<b>Players</b>: 1;realtime=200;world.address=127.0.0.1;round_timer=00:11;map=Gaia;epoch=5000 B.C.;season=Fall;ckey_list=alice;allow_vote_restart=0;');
    $gs->updateCurrentRoundEmbedMessageBuilder();
    gsPerfCheck($channel->sends === 1 && $channel->fetches === 1 && $channel->stored->edits === 1, 'Changed status card must edit existing message in place');

    echo "GameServer status card perf & stateless Log button contracts passed\n";
} finally {
    $rm = static function (string $path) use (&$rm): void {
        if (! file_exists($path)) { return; }
        if (is_dir($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $child) { $rm($path.'/'.$child); }
            rmdir($path);
        } else {
            unlink($path);
        }
    };
    $rm($root);
}
