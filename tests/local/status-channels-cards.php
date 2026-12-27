<?php

declare(strict_types=1);

// Offline Components V2 status card & message persistence contract test for StatusChannelWatcher.
// Uses explicit DiscordPHP dependencies via autoloader with temporary files and fake Discord channels.
// Never loads .env or connects to Discord. Its only socket is a stand-in card game server on 127.0.0.1.
$loader = require ($argv[1] ?? __DIR__.'/../../vendor/autoload.php');
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\StatusChannelWatcher;
use Discord\Builders\MessageBuilder;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

function cardCheck(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

final class FakeStatusMessage
{
    public int $edits = 0;
    public int $deletes = 0;
    /** @var list<array<string, mixed>> */
    public array $editedPayloads = [];
    public bool $failEdit = false;

    public function __construct(public string $id) {}

    public function edit(MessageBuilder $builder): PromiseInterface
    {
        if ($this->failEdit) {
            return reject(new RuntimeException('Simulated legacy-to-V2 edit rejection'));
        }
        $this->edits++;
        $this->editedPayloads[] = json_decode(json_encode($builder, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return resolve($this);
    }

    public function delete(): PromiseInterface
    {
        $this->deletes++;

        return resolve(null);
    }
}

final class FakeStatusChannelMessages
{
    /** @var array<string, FakeStatusMessage> */
    public array $store = [];
    public int $fetches = 0;

    public function fetch(string $id): PromiseInterface
    {
        $this->fetches++;
        if (! isset($this->store[$id])) {
            return reject(new RuntimeException("Unknown Message {$id}"));
        }

        return resolve($this->store[$id]);
    }
}

final class FakeStatusChannel
{
    public bool $created = true;
    public FakeStatusChannelMessages $messages;
    public int $sends = 0;
    /** @var list<array<string, mixed>> */
    public array $sentPayloads = [];
    public bool $failSend = false;
    private int $nextId = 100000000000000000;

    public function __construct(public string $id, public string $name)
    {
        $this->messages = new FakeStatusChannelMessages();
    }

    public function sendMessage(MessageBuilder $builder): PromiseInterface
    {
        if ($this->failSend) {
            return reject(new RuntimeException('Simulated missing Send Messages permission'));
        }
        $this->sends++;
        $payload = json_decode(json_encode($builder, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        $this->sentPayloads[] = $payload;
        $msgId = (string) (++$this->nextId);
        $msg = new FakeStatusMessage($msgId);
        $this->messages->store[$msgId] = $msg;

        return resolve($msg);
    }
}

$dumpDir = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--dump-dir=')) {
        $dumpDir = substr($arg, strlen('--dump-dir='));
    }
}

$root = sys_get_temp_dir().'/bot-status-cards-'.bin2hex(random_bytes(8));
mkdir($root.'/fortress/lobby', 0700, true);
mkdir($root.'/fortress/fort1', 0700, true);
mkdir($root.'/hotel/hotel', 0700, true);
mkdir($root.'/outbreak/outbreak', 0700, true);

try {
    $fortGroup = $root.'/fortress.json';
    file_put_contents($fortGroup, json_encode([
        'group' => 'fortress',
        'root' => $root.'/fortress',
        'public_host' => 'play.valzargaming.com',
        'game' => 'ps13',
        'regions' => [
            ['id' => 'lobby', 'name' => 'Fortress Lobby', 'kind' => 'PS13_LOBBY'],
            ['id' => 'fort1', 'name' => 'Fortress 1', 'kind' => 'PS13_FORT'],
        ],
    ]));

    $hotelGroup = $root.'/hotel.json';
    file_put_contents($hotelGroup, json_encode([
        'group' => 'hotel',
        'root' => $root.'/hotel',
        'public_host' => 'play.valzargaming.com',
        'regions' => [
            ['id' => 'hotel', 'name' => 'Hotel Delphine', 'kind' => 'HOTEL'],
        ],
    ]));

    $outbreakGroup = $root.'/outbreak.json';
    file_put_contents($outbreakGroup, json_encode([
        'group' => 'outbreak',
        'root' => $root.'/outbreak',
        'public_host' => 'play.valzargaming.com',
        'regions' => [
            ['id' => 'outbreak', 'name' => 'Outbreak', 'kind' => 'OUTBREAK', 'keep_down' => true],
        ],
    ]));

    $now = 100.0;
    $clock = static function () use (&$now): float {
        return $now;
    };

    $writeFortLobby = static function (int $rt, string $ckeys) use ($root): void {
        file_put_contents(
            $root.'/fortress/lobby/serverdata.txt',
            "<b>Server Status</b>: Online;<b>Address</b>: byond://72.218.249.221:2001;<b>Map</b>: Fortress lobby;<b>Gamemode</b>: Fortress Mode;<b>Players</b>: 1;realtime={$rt};world.address=127.0.0.1;round_timer=00:12;map=Fortress lobby;epoch=Fortress Mode;season=-;ckey_list={$ckeys};allow_vote_restart=0;game=ps13;"
        );
    };
    $writeFort1 = static function (int $rt, string $ckeys) use ($root): void {
        file_put_contents(
            $root.'/fortress/fort1/serverdata.txt',
            "<b>Server Status</b>: Online;<b>Address</b>: byond://72.218.249.221:2002;<b>Map</b>: Boatmurdered;<b>Gamemode</b>: Fortress Mode;<b>Players</b>: 1;realtime={$rt};world.address=127.0.0.1;round_timer=02:05;map=Boatmurdered;epoch=Fortress Mode;season=Spring;ckey_list={$ckeys};allow_vote_restart=0;game=ps13;"
        );
    };
    $writeHotel = static function (int $rt, string $ckeys, string $towns = '') use ($root): void {
        $count = $ckeys === '' ? 0 : count(explode('&', $ckeys));
        file_put_contents(
            $root.'/hotel/hotel/serverdata.txt',
            "<b>Server Status</b>: Online;<b>Address</b>: byond://72.218.249.221:2021;<b>Map</b>: Hotel Delphine;<b>Gamemode</b>: Hotel Delphine;<b>Players</b>: {$count};realtime={$rt};world.address=127.0.0.1;round_timer=00:25;map=Hotel Delphine;epoch=1713;season=Spring;ckey_list={$ckeys};allow_vote_restart=1;<b>Joining</b>: Opens at round start;towns={$towns};"
        );
    };

    $writeFortLobby(1000, 'alice');
    $writeFort1(2000, 'bob');
    $writeHotel(3000, '');

    $keplerState = [
        'players' => 4,
        'map_name' => 'Romulus Facility',
        'mode' => 'extended',
        'round_id' => '91',
        'round_duration' => 3720,
        'security_level' => 'green',
        'gamestate' => 3,
        'map_age' => 'Nominal (100/100)',
        'host' => 'play.valzargaming.com',
        'enter' => true,
    ];
    $topicProbe = static function (string $host, int $port) use (&$keplerState): PromiseInterface {
        cardCheck($host === '127.0.0.1' && $port === 1925, 'Unexpected BYOND topic target');

        return resolve($keplerState);
    };

    $targets = [
        ['channel' => '1586543188116504619', 'region_group' => $fortGroup, 'play' => ['url' => 'https://civ13.com/fortress/']],
        ['channel' => '1586543190067118204', 'region_group' => $hotelGroup],
        ['channel' => '1586543192176852992', 'region_group' => $outbreakGroup],
        ['channel' => '1586543195129647114', 'byond_topic' => ['host' => '127.0.0.1', 'port' => 1925], 'name' => 'Kepler Station'],
    ];

    $watcher = new StatusChannelWatcher($targets, $clock, null, $topicProbe);

    // Baseline poll then second poll so live heartbeats advance.
    $watcher->pollHeartbeats();
    $now = 115.0;
    $writeFortLobby(1100, 'alice');
    $writeFort1(2100, 'alice&bob');
    $writeHotel(3100, '', 'Grand+Lobby');
    $watcher->pollHeartbeats();

    $channels = [
        '1586543188116504619' => new FakeStatusChannel('1586543188116504619', 'fortress-2'),
        '1586543190067118204' => new FakeStatusChannel('1586543190067118204', 'hotel-0'),
        '1586543192176852992' => new FakeStatusChannel('1586543192176852992', 'outbreak-offline'),
        '1586543195129647114' => new FakeStatusChannel('1586543195129647114', 'kepler-4'),
    ];
    /** @var array<string, string> */
    $savedIds = [];
    /** @var list<array{0: string, 1: string}> */
    $errors = [];

    $getChannel = static fn (string $id): ?object => $channels[$id] ?? null;
    $loadId = static fn (string $id): ?string => $savedIds[$id] ?? null;
    $saveId = static function (string $id, string $msgId) use (&$savedIds): void {
        $savedIds[$id] = $msgId;
    };
    $onError = static function (string $id, Throwable $e) use (&$errors): void {
        $errors[] = [$id, $e->getMessage()];
    };

    // 1. First card update sends fresh CV2 messages to every watched channel and persists their IDs.
    $watcher->updateStatusCards($getChannel, $loadId, $saveId, $onError);
    cardCheck($errors === [], 'Unexpected card update errors: '.json_encode($errors));
    foreach ($channels as $id => $ch) {
        cardCheck($ch->sends === 1, "Channel {$id} should have sent 1 initial CV2 card");
        cardCheck(isset($savedIds[$id]), "Channel {$id} should have persisted its message ID");
        $payload = $ch->sentPayloads[0];
        cardCheck((($payload['flags'] ?? 0) & 32768) === 32768, "Channel {$id} card must set IS_COMPONENTS_V2 flag");
        cardCheck(($payload['allowed_mentions']['parse'] ?? null) === [], "Channel {$id} card must disable mentions");
        cardCheck(($payload['components'][0]['type'] ?? null) === 17, "Channel {$id} root component must be a Container (17)");
    }

    // Verify per-channel CV2 card content
    $fortJson = json_encode($channels['1586543188116504619']->sentPayloads[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($fortJson, '## Fortress') && str_contains($fortJson, '🟢 **Online**'), 'Fortress card must show Online header');
    cardCheck(str_contains($fortJson, 'https://civ13.com/fortress/') && str_contains($fortJson, '"type":9'), 'Fortress card must include Play Section accessory');
    cardCheck(str_contains($fortJson, 'Servers (2/2 online)') && str_contains($fortJson, 'Online Players (2)'), 'Fortress card must list regions and deduplicated player roster');

    $hotelJson = json_encode($channels['1586543190067118204']->sentPayloads[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($hotelJson, '## Hotel Delphine') && str_contains($hotelJson, '🟢 **Online**'), 'Hotel card must show Hotel Delphine Online');
    cardCheck(str_contains($hotelJson, '1713') && str_contains($hotelJson, 'Spring') && str_contains($hotelJson, '25m') && str_contains($hotelJson, 'Joining: Opens at round start'), 'Hotel card must include epoch, season, timer, and joining state');
    cardCheck(str_contains($hotelJson, 'Online Players (0)') && str_contains($hotelJson, 'Grand Lobby'), 'Hotel card must show 0 online players and towns');

    $outbreakJson = json_encode($channels['1586543192176852992']->sentPayloads[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($outbreakJson, '## Outbreak') && str_contains($outbreakJson, '⚫ **Offline**'), 'Outbreak card must show Offline');
    cardCheck(($channels['1586543192176852992']->sentPayloads[0]['components'][0]['accent_color'] ?? null) === 0x4f545c, 'Offline card must use 0x4f545c accent');

    $keplerJson = json_encode($channels['1586543195129647114']->sentPayloads[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($keplerJson, '## Kepler Station') && str_contains($keplerJson, 'Romulus Facility') && str_contains($keplerJson, 'Extended') && str_contains($keplerJson, '1h2m'), 'Kepler card must include map, mode, and formatted round duration');
    cardCheck(str_contains($keplerJson, 'Online Players (4)') && str_contains($keplerJson, 'In progress') && str_contains($keplerJson, 'Green') && str_contains($keplerJson, 'Nominal (100/100)'), 'Kepler card must include player count and status details');
    cardCheck(str_contains($keplerJson, 'Round `91`') && str_contains($keplerJson, 'Host: play.valzargaming.com'), 'Kepler card must include round ID and host footer');

    if ($dumpDir !== null) {
        if (! is_dir($dumpDir)) {
            mkdir($dumpDir, 0700, true);
        }
        file_put_contents($dumpDir.'/fortress.json', $fortJson);
        file_put_contents($dumpDir.'/hotel.json', $hotelJson);
        file_put_contents($dumpDir.'/outbreak.json', $outbreakJson);
        file_put_contents($dumpDir.'/kepler-online.json', $keplerJson);
    }

    // 2. Second tick with unchanged state must not resend or edit any message.
    $watcher->updateStatusCards($getChannel, $loadId, $saveId, $onError);
    foreach ($channels as $id => $ch) {
        cardCheck($ch->sends === 1 && $ch->messages->fetches === 0, "Unchanged channel {$id} must skip redundant Discord API calls");
    }

    // 3. State changes (players join Hotel via & delimiter; Kepler goes offline) edit existing messages in place.
    $now = 130.0;
    $writeHotel(3200, 'alice&bob', 'Grand+Lobby');
    $keplerState = null;
    $watcher->pollHeartbeats();
    $watcher->updateStatusCards($getChannel, $loadId, $saveId, $onError);

    $hotelMsg = $channels['1586543190067118204']->messages->store[$savedIds['1586543190067118204']];
    cardCheck($channels['1586543190067118204']->sends === 1 && $hotelMsg->edits === 1, 'Hotel update must edit persisted message in place');
    $hotelEditedJson = json_encode($hotelMsg->editedPayloads[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($hotelEditedJson, 'Online Players (2)') && str_contains($hotelEditedJson, 'alice, bob'), 'Edited Hotel card must show 2 &-delimited players');

    $keplerMsg = $channels['1586543195129647114']->messages->store[$savedIds['1586543195129647114']];
    cardCheck($channels['1586543195129647114']->sends === 1 && $keplerMsg->edits === 1, 'Kepler offline update must edit persisted message in place');
    $keplerOfflineJson = json_encode($keplerMsg->editedPayloads[0], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($keplerOfflineJson, '⚫ **Offline**'), 'Edited Kepler card must show Offline');
    if ($dumpDir !== null) {
        file_put_contents($dumpDir.'/kepler-offline.json', $keplerOfflineJson);
    }

    // 4. Edit failure (e.g. legacy non-V2 message) deletes old message and sends a fresh CV2 card.
    $keplerMsg->failEdit = true;
    $oldKeplerId = $savedIds['1586543195129647114'];
    $keplerState = 5; // Also exercises integer-only topicProbe backwards compatibility
    $watcher->updateStatusCards($getChannel, $loadId, $saveId, $onError);
    cardCheck($keplerMsg->deletes === 1, 'Failed edit must delete old message before re-sending');
    cardCheck($channels['1586543195129647114']->sends === 2, 'Failed edit must send replacement CV2 card');
    cardCheck($savedIds['1586543195129647114'] !== $oldKeplerId, 'Replacement CV2 card must persist new message ID');
    $keplerIntJson = json_encode($channels['1586543195129647114']->sentPayloads[1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($keplerIntJson, 'Online Players (5)'), 'Integer topicProbe result must render Online Players (5)');

    // 5. Missing/deleted persisted message (fetch fails) recovers by sending fresh message.
    $deletedId = $savedIds['1586543190067118204'];
    unset($channels['1586543190067118204']->messages->store[$deletedId]);
    $now = 145.0;
    $writeHotel(3300, 'alice', 'Grand+Lobby');
    $watcher->pollHeartbeats();
    $watcher->updateStatusCards($getChannel, $loadId, $saveId, $onError);
    cardCheck($channels['1586543190067118204']->sends === 2 && $savedIds['1586543190067118204'] !== $deletedId, 'Missing message must re-send and persist new ID');

    // The card game server's card, from its real answer over loopback HTTP; then the same after it stops.
    $loop = React\EventLoop\Loop::get();
    $socket = new React\Socket\SocketServer('127.0.0.1:0', [], $loop);
    $answer = json_encode(['ok' => true, 'matches' => [
        ['stage' => 'waiting', 'players' => [['id' => 'dana', 'name' => 'Dana']]],
        ['stage' => 'main', 'practice' => true, 'players' => [['id' => 'erin', 'name' => 'Erin'], ['id' => 'practice-bot', 'name' => 'Practice Bot']]],
    ]]);
    $asked = [];
    (new React\Http\HttpServer($loop, static function ($request) use ($answer, &$asked) {
        $asked[] = $request->getMethod().' '.$request->getUri()->getPath();

        return new React\Http\Message\Response(200, ['Content-Type' => 'application/json'], $answer);
    }))->listen($socket);
    $cardPort = (int) parse_url((string) $socket->getAddress(), PHP_URL_PORT);
    $ask = new ReflectionMethod(StatusChannelWatcher::class, 'probeCardServerAsync');
    $wait = static function (PromiseInterface $promise) use ($loop): mixed {
        $result = 'no answer';
        $promise->then(static function (mixed $value) use (&$result, $loop): void {
            $result = $value;
            $loop->stop();
        });
        $guard = $loop->addTimer(10, static fn () => $loop->stop());
        $loop->run();
        $loop->cancelTimer($guard);

        return $result;
    };
    $cardStatus = $wait($ask->invoke(null, $loop, '127.0.0.1', $cardPort));
    cardCheck($cardStatus === ['players' => 2, 'games' => 1, 'waiting' => 1], 'Card server answer must be counted: '.json_encode($cardStatus));
    cardCheck($asked === ['GET /api/v1/matches'], 'Card server must only be asked for its matches');
    $cardTarget = ['channel' => '1586891906141397185', 'card_server' => ['host' => '127.0.0.1', 'port' => $cardPort], 'name' => 'MTG'];
    $cardJson = json_encode($watcher->createStatusMessageBuilder($cardTarget, 'mtg-2', $cardStatus), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($cardJson, '## MTG') && str_contains($cardJson, '🟢 **Online**') && str_contains($cardJson, 'Online Players (2)'), 'MTG card must show Online with its players');
    cardCheck(str_contains($cardJson, '**Games:** 1') && str_contains($cardJson, '**Waiting for an opponent:** 1'), 'MTG card must show games and open tables');
    cardCheck(! str_contains($cardJson, 'Dana') && ! str_contains($cardJson, 'erin'), 'MTG card must not name players');
    $socket->close();
    cardCheck($wait($ask->invoke(null, $loop, '127.0.0.1', $cardPort)) === null, 'A stopped card server must read as offline');
    $cardJson = json_encode($watcher->createStatusMessageBuilder($cardTarget, 'mtg-offline', null), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    cardCheck(str_contains($cardJson, '⚫ **Offline**'), 'MTG card must show Offline when the server is stopped');

    // 6. Send failure reports error and retries cleanly on next tick.
    $failChannel = new FakeStatusChannel('1586543199999999999', 'retry-0');
    $failChannel->failSend = true;
    $retryWatcher = new StatusChannelWatcher([
        ['channel' => '1586543199999999999', 'region_group' => $outbreakGroup],
    ], $clock);
    $retryWatcher->pollHeartbeats();
    $retryErrors = [];
    $retrySaved = [];
    $retryWatcher->updateStatusCards(
        static fn (): object => $failChannel,
        static fn (): ?string => null,
        static function (string $id, string $msgId) use (&$retrySaved): void {
            $retrySaved[$id] = $msgId;
        },
        static function (string $id, Throwable $e) use (&$retryErrors): void {
            $retryErrors[] = [$id, $e->getMessage()];
        }
    );
    cardCheck(count($retryErrors) === 1 && $retrySaved === [], 'Failed send must invoke onError and not save message ID');
    $failChannel->failSend = false;
    $retryWatcher->updateStatusCards(
        static fn (): object => $failChannel,
        static fn (): ?string => null,
        static function (string $id, string $msgId) use (&$retrySaved): void {
            $retrySaved[$id] = $msgId;
        },
        static function (string $id, Throwable $e) use (&$retryErrors): void {
            $retryErrors[] = [$id, $e->getMessage()];
        }
    );
    cardCheck($failChannel->sends === 1 && isset($retrySaved['1586543199999999999']), 'Channel must recover and send after transient failure');

    echo "StatusChannelWatcher CV2 status card contracts passed\n";
} finally {
    $rm = static function (string $path) use (&$rm): void {
        if (! file_exists($path)) {
            return;
        }
        if (is_dir($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $child) {
                $rm($path.'/'.$child);
            }
            rmdir($path);
        } else {
            unlink($path);
        }
    };
    $rm($root);
}
