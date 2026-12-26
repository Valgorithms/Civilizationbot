<?php

declare(strict_types=1);

namespace Civ13 {
    function fsockopen(...$arguments): never { throw new \RuntimeException('Status attempted a network probe'); }
    function touch(...$arguments): never { throw new \RuntimeException('Status attempted to touch game data'); }
    function file_get_contents($filename, ...$arguments): string|false {
        if (($GLOBALS['host_read_forbidden'] ?? null) === $filename) { throw new \RuntimeException('Remote host file was read'); }
        if (($GLOBALS['host_read_failure'] ?? null) === $filename) { return false; }
        return \file_get_contents($filename, ...$arguments);
    }
    function is_file($filename): bool {
        if (str_starts_with(str_replace('\\', '/', $filename), '//')) { throw new \RuntimeException('UNC path was probed'); }
        return \is_file($filename);
    }
}

namespace {
    // Explicit dependencies only. tests/bootstrap.php loads .env and is deliberately excluded.
    $loader = require ($argv[1] ?? __DIR__.'/../../vendor/autoload.php');
    $loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);
    $loader->addPsr4('Civ14\\', __DIR__.'/../../src/Civ14/', true);

    function check(bool $ok, string $message): void {
        if (! $ok) { throw new RuntimeException($message); }
    }
    function record(string $time, string $players = '', bool $approved = false, string $map = 'fixture'): string {
        return '<b>Server Status</b>: Online;<b>Address</b>: byond://127.0.0.1:1715;<b>Map</b>: fixture;'
            .'<b>Gamemode</b>: fixture;<b>Players</b>: '.($players === '' ? '0' : '1').';'
            .($approved ? '<b>Approved only</b>: Enabled;' : '')
            .'realtime='.$time.';world.address=127.0.0.1;round_timer=01:00;map='.$map.';epoch=fixture;'
            .'season=fixture;ckey_list='.$players.';allow_vote_restart=0;';
    }
    final class HeartbeatCiv extends Civ13\Civ13 {
        public function createEmbed(?bool $footer = true, int $color = 0xE1452D): Discord\Parts\Embed\Embed {
            $discord = (new ReflectionClass(Discord\Discord::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty($discord, 'collectionClass'))->setValue($discord, Discord\Helpers\Collection::class);
            (new ReflectionProperty($discord, 'http'))->setValue($discord, (new ReflectionClass(Discord\Http\Http::class))->newInstanceWithoutConstructor());
            $factory = new Discord\Factory\Factory($discord);
            (new ReflectionProperty($discord, 'factory'))->setValue($discord, $factory);
            $embed = (new ReflectionClass(Discord\Parts\Embed\Embed::class))->newInstanceWithoutConstructor();
            (new ReflectionProperty($embed, 'discord'))->setValue($embed, $discord);
            (new ReflectionProperty($embed, 'factory'))->setValue($embed, $factory);

            return $embed;
        }
        public function __destruct() {}
    }
    final class HeartbeatChannel extends Discord\Parts\Channel\Channel {
        public array $fixture = [];
        public function __construct(Discord\Discord $discord, array $attributes = [], bool $created = false) { $this->created = true; }
        public function __get(string $name) { return $this->fixture[$name] ?? null; }
        public function __set(string $name, $value): void { $this->fixture[$name] = $value; }
    }
    final class HeartbeatDiscord extends Discord\Discord {
        public HeartbeatChannel $fixture;
        public function __construct() {}
        public function getChannel($channel_id): ?Discord\Parts\Channel\Channel { return $this->fixture; }
        public function __destruct() {}
    }
    function server(string $path, Closure $clock, string $ip = '127.0.0.1'): Civ13\GameServer {
        $bot = (new ReflectionClass(HeartbeatCiv::class))->newInstanceWithoutConstructor();
        $bot->httpServiceManager = (new ReflectionClass(Civ13\HttpServiceManager::class))->newInstanceWithoutConstructor();
        $bot->httpServiceManager->httpHandler = (new ReflectionClass(Civ13\HttpHandler::class))->newInstanceWithoutConstructor();
        $bot->httpServiceManager->httpHandler->external_ip = '127.0.0.1';
        $server = (new ReflectionClass(Civ13\GameServer::class))->newInstanceWithoutConstructor();
        $server->civ13 = $bot;
        foreach (['name' => 'Nomads', 'key' => 'nomads', 'ip' => $ip, 'port' => '1715', 'host' => 'fixture', 'basedir' => dirname($path)] as $property => $value) {
            (new ReflectionProperty($server, $property))->setValue($server, $value);
        }
        (new ReflectionProperty($server, 'serverdata'))->setValue($server, $path);
        (new ReflectionProperty($server, 'heartbeat'))->setValue($server, new Civ13\ServerHeartbeat($path, $clock));
        $server->enabled = true;
        $server->loop = new React\EventLoop\StreamSelectLoop();
        $server->discord = new HeartbeatDiscord();
        $server->logger = new Monolog\Logger('offline', [new Monolog\Handler\NullHandler()]);

        return $server;
    }
    function fields(Discord\Parts\Embed\Embed $embed): array {
        return array_column(json_decode(json_encode($embed, JSON_THROW_ON_ERROR), true)['fields'], 'value', 'name');
    }

    function checkRoundStartTimestamps(): void {
        $utc = new DateTimeZone('UTC');
        $expected = '<t:1700000000:F>';
        $valid = [
            1700000000, '1700000000', '1700000000000', '1700000000999',
            '22:13:20 11/14/2023', '2023-11-14T22:13:20Z',
            '2023-11-15T00:13:20+02:00', '2023-11-14T17:13:20-05:00',
            '2023-11-14T22:13:20.987Z', '2023-11-14T22:13:20.000001+00:00',
            new DateTimeImmutable('2023-11-15T00:13:20+02:00'),
        ];
        if (PHP_INT_SIZE >= 8) { $valid[] = 1700000000999; }
        foreach ($valid as $value) {
            check(Civ13\RoundStartTimestamp::format($value, $utc) === $expected, 'Valid round start lost its instant or Discord full-date style');
        }
        foreach ([0, '0', '00:00:00 01/01/1970'] as $value) {
            check(Civ13\RoundStartTimestamp::format($value, $utc) === '<t:0:F>', 'Epoch zero was replaced by missing/current time');
        }
        $invalid = [null, '', ' ', false, true, -1, 0.0, 1700000000.5, INF, NAN, [], new stdClass(),
            'Unknown', '22:13:20', 'tomorrow', '2023-11-14', '25:13:20 11/14/2023',
            '22:13:20 02/30/2023', '2023-02-30T22:13:20Z', '2023-11-14T22:13:20',
            '2023-11-14T22:13:20+25:00', '2023-11-14T22:13:20-00:00',
            '170000000000', '10000000000', '1.7e9', '01700000000', '17000000000000',
            str_repeat('x', 65), '<t:1700000000:F>'];
        foreach ($invalid as $value) {
            check(Civ13\RoundStartTimestamp::format($value, $utc) === 'Unknown', 'Invalid or ambiguous round start was guessed or echoed');
        }
        $ny = new DateTimeZone('America/New_York');
        check(Civ13\RoundStartTimestamp::format('01:30:00 11/05/2023', $ny) === 'Unknown', 'Repeated DST wall time invented an instant');
        check(Civ13\RoundStartTimestamp::format('02:30:00 03/12/2023', $ny) === 'Unknown', 'Nonexistent DST wall time was normalized');
        check(Civ13\RoundStartTimestamp::format('2023-11-05T01:30:00-04:00', $ny) === '<t:1699162200:F>', 'Explicit daylight offset was ignored');
        check(Civ13\RoundStartTimestamp::format('2023-11-05T01:30:00-05:00', $ny) === '<t:1699165800:F>', 'Explicit standard offset was ignored');
        $mutable = new DateTime('2023-11-15T00:13:20+02:00');
        $before = $mutable->format('c');
        check(Civ13\RoundStartTimestamp::format($mutable, $utc) === $expected && $mutable->format('c') === $before, 'Formatter mutated a date object');
        $originalTimezone = date_default_timezone_get();
        try {
            date_default_timezone_set('America/New_York');
            check(Civ13\RoundStartTimestamp::format('17:13:20 11/14/2023') === $expected, 'Legacy start did not use producer PHP timezone');
            date_default_timezone_set('Asia/Tokyo');
            check(Civ13\RoundStartTimestamp::format('07:13:20 11/15/2023') === $expected, 'Legacy timezone conversion changed the recorded instant');
            check(Civ13\RoundStartTimestamp::format('2023-11-14T22:13:20Z') === $expected, 'ISO offset depended on PHP default timezone');
        } finally {
            date_default_timezone_set($originalTimezone);
        }
        echo "Round-start timestamp normalization contracts passed\n";
    }

    checkRoundStartTimestamps();

    $root = sys_get_temp_dir().'/bot-heartbeat-integration-'.bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $now = 0.0;
    $clock = static function () use (&$now): float { return $now; };
    try {
        $path = $root.'/serverdata.txt';
        mkdir($root.'/config');
        $hostPath = $root.'/config/host.txt';
        file_put_contents($hostPath, "  AlphaHost \r\n");
        mkdir($root.'/other'); mkdir($root.'/other/config');
        $otherHostPath = $root.'/other/config/host.txt';
        file_put_contents($otherHostPath, "BetaHost\n");
        file_put_contents($path, record('100', 'player', true));
        touch($path, 1000000000);
        $server = server($path, $clock);
        $other = server($root.'/other/serverdata.txt', $clock);
        foreach ([[$server, 'AlphaHost'], [$other, 'BetaHost']] as [$fixtureServer, $expectedHost]) {
            check(fields($fixtureServer->generateServerstatusEmbed())['Host'] === $expectedHost, 'Heartbeat used another server or configured host');
            check(fields($fixtureServer->toEmbed())['Host'] === $expectedHost, 'Status embed used another server or configured host');
        }
        check(file_get_contents($hostPath) === "  AlphaHost \r\n" && file_get_contents($otherHostPath) === "BetaHost\n", 'Status rendering modified a host file');
        file_put_contents($hostPath, " ChangedHost \n");
        check(fields($server->toEmbed())['Host'] === 'ChangedHost' && fields($other->toEmbed())['Host'] === 'BetaHost', 'Host file changes did not stay per-server');
        file_put_contents($hostPath, " \xC3\x89lodie\r\n");
        check(fields($server->toEmbed())['Host'] === "\xC3\x89lodie" && fields($server->generateServerstatusEmbed())['Host'] === "\xC3\x89lodie", 'Valid non-ASCII host was not preserved');
        $invalidHost = "Bad\xC3\x28";
        file_put_contents($hostPath, $invalidHost);
        check(fields($server->toEmbed())['Host'] === 'Unavailable' && fields($server->generateServerstatusEmbed())['Host'] === 'Unavailable' && file_get_contents($hostPath) === $invalidHost, 'Invalid UTF-8 was not rejected unchanged');
        $GLOBALS['host_read_failure'] = $hostPath;
        check(fields($server->toEmbed())['Host'] === 'Unavailable' && fields($server->generateServerstatusEmbed())['Host'] === 'Unavailable', 'Unreadable host file used a fallback');
        unset($GLOBALS['host_read_failure']);
        file_put_contents($hostPath, " \r\n\t");
        check(fields($server->toEmbed())['Host'] === 'Unavailable' && fields($server->generateServerstatusEmbed())['Host'] === 'Unavailable', 'Empty host file used a fallback');
        file_put_contents($hostPath, str_repeat('x', 1025));
        check(fields($server->toEmbed())['Host'] === 'Unavailable', 'Oversized host file produced an invalid embed');
        unlink($hostPath);
        check(fields($server->toEmbed())['Host'] === 'Unavailable' && fields($server->generateServerstatusEmbed())['Host'] === 'Unavailable' && fields($other->toEmbed())['Host'] === 'BetaHost', 'Missing host file used another server or placeholder');
        file_put_contents($hostPath, "AlphaHost\n");
        $unc = server('//server/share/serverdata.txt', $clock);
        check(fields($unc->toEmbed())['Host'] === 'Unavailable', 'UNC host path should not be probed');
        $server->players = ['cached'];
        $initialEmbed = $server->generateServerstatusEmbed();
        $initialRaw = json_decode(json_encode($initialEmbed, JSON_THROW_ON_ERROR), true);
        $initial = fields($initialEmbed);
        check(($initialRaw['title'] ?? null) === 'Nomads' && ! array_key_exists('Nomads', $initial), 'Embed title was missing or duplicated as a field');
        check($initial['Status'] === 'Unknown' && ! array_key_exists('Observation', $initial) && ! isset($initial['Players (1)']), 'Initial status leaked Online or internal Observation field');
        check($server->players === [], 'Unknown heartbeat retained old player cache');
        clearstatcache(true, $path);
        check(filemtime($path) === 1000000000, 'Renderer mutated game heartbeat timestamp');
        $now = 15;
        file_put_contents($path, record('200', 'player', true));
        $activeEmbed = $server->generateServerstatusEmbed();
        $activeJson = json_encode($activeEmbed, JSON_THROW_ON_ERROR);
        $active = fields($activeEmbed);
        check($active['Status'] === 'Online' && ! array_key_exists('Connectivity', $active) && ! array_key_exists('Observation', $active), 'Active status or removed internal fields are incorrect');
        check(! str_contains($activeJson, 'Heartbeat advancing') && ! str_contains($activeJson, 'Observation'), 'Internal heartbeat jargon leaked into status embed');
        check($active['Players (1)'] === 'player' && $server->localServerPlayerCount() === 1, 'Optional Approved field corrupted player metadata');
        check($server->players === ['player'], 'Confirmed player cache not populated');
        $server->playLink = Civ13\ServerPlayLink::fromConfig(['url' => 'https://join.example.org/nomads/play'], 'nomads', 'byond');
        $withoutRound = json_decode(json_encode($server->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR), true);
        check((($withoutRound['flags'] ?? 0) & 32768) === 32768, 'Live round/status board must set IS_COMPONENTS_V2 flag');
        check(($withoutRound['components'][0]['type'] ?? null) === 17 && ($withoutRound['components'][0]['components'][0]['type'] ?? null) === 9 && ($withoutRound['components'][0]['components'][0]['accessory']['url'] ?? null) === $server->playLink->url, 'Fresh heartbeat without round metadata lost CV2 Section Play accessory');
        $server->current_round = 'fixture';
        $server->rounds = ['fixture' => ['start' => 'fixture', 'players' => [], 'log' => '/fixture']];
        $currentRoundWire = json_encode($server->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR);
        $currentRoundDecoded = json_decode($currentRoundWire, true);
        check((($currentRoundDecoded['flags'] ?? 0) & 32768) === 32768 && ($currentRoundDecoded['components'][0]['type'] ?? null) === 17, 'Current-round board must be a Components V2 Container');
        check(($currentRoundDecoded['components'][0]['accent_color'] ?? null) === 0x2ecc71, 'Online live board should use green accent color');
        $headerSection = $currentRoundDecoded['components'][0]['components'][0];
        check(($headerSection['type'] ?? null) === 9 && ($headerSection['accessory']['url'] ?? null) === 'https://join.example.org/nomads/play' && ($headerSection['accessory']['label'] ?? null) === 'Play', 'Round board header Section Play link button wrong');
        check(str_contains($headerSection['components'][0]['content'] ?? '', '## Nomads') && str_contains($headerSection['components'][0]['content'] ?? '', '**Online**'), 'Current-round header missing server name or Online status');
        check(str_contains($currentRoundWire, 'Round `fixture`') && ! str_contains($currentRoundWire, 'Heartbeat advancing') && ! str_contains($currentRoundWire, 'Observation'), 'Current-round board missing round id or leaked internal jargon');
        $lastChild = end($currentRoundDecoded['components'][0]['components']);
        check(($lastChild['type'] ?? null) === 9 && ($lastChild['accessory']['label'] ?? null) === 'Log', 'Existing Log button Section accessory lost');
        $server->civ13->enabled_gameservers = [$server];
        $server->civ13->civ14_enabled_gameservers = [];
        $aggregate = json_decode(json_encode($server->civ13->createServerstatusEmbed(), JSON_THROW_ON_ERROR), true);
        check($aggregate['components'][0]['components'][0]['label'] === 'Play Nomads', 'Aggregate Play button missing');
        $aggregateV2 = json_decode(json_encode($server->civ13->createServerstatusCard(), JSON_THROW_ON_ERROR), true);
        check((($aggregateV2['flags'] ?? 0) & 32768) === 32768 && ($aggregateV2['components'][0]['components'][0]['accessory']['url'] ?? null) === 'https://join.example.org/nomads/play', 'CV2 aggregate server status card missing Play Section accessory');

        $originalTimezone = date_default_timezone_get();
        try {
            date_default_timezone_set('UTC');
            foreach ([
                ['22:13:20 11/14/2023', '<t:1700000000:F>'],
                ['1700000000999', '<t:1700000000:F>'],
                ['2023-11-15T00:13:20+02:00', '<t:1700000000:F>'],
                ['', 'Unknown'], ['invalid', 'Unknown'],
            ] as [$start, $expected]) {
                $server->rounds['fixture']['start'] = $start;
                $before = $server->rounds;
                $payloadJson = json_encode($server->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR);
                check(str_contains($payloadJson, '**Start:** '.$expected), 'Production round card did not serialize the timestamp/fallback: '.$expected);
                check(str_contains($payloadJson, '**End:** Ongoing'), 'Start formatting changed the End field');
                check($server->rounds === $before, 'Display formatting rewrote recorded round metadata');
            }
            unset($server->rounds['fixture']['start']);
            $payloadJson = json_encode($server->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR);
            check(str_contains($payloadJson, '**Start:** Unknown'), 'Missing Start did not render Unknown');
        } finally {
            date_default_timezone_set($originalTimezone);
        }
        $timer = $server->heartbeatTimer();
        check($timer === $server->heartbeatTimer() && $timer->getInterval() === 15.0, 'Passive timer duplicated or has wrong interval');
        foreach ([45, 75, 105, 135] as $now) { ($timer->getCallback())(); }
        $stale = fields($server->generateServerstatusEmbed());
        check($stale['Status'] === 'Offline' && ! isset($stale['Players (1)']) && $server->players === [], 'Frozen game retained current players or failed to show Offline');
        $staleRoundJson = json_encode($server->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR);
        $staleRoundDecoded = json_decode($staleRoundJson, true);
        check(str_contains($staleRoundJson, '**Offline**') && ($staleRoundDecoded['components'][0]['accent_color'] ?? null) === 0x4f545c && ! str_contains($staleRoundJson, 'Stale heartbeat'), 'Persistent round card retained stale live data or leaked heartbeat jargon');

        $repository = new class {
            public int $saves = 0;
            public function save($channel): React\Promise\PromiseInterface { $this->saves++; return React\Promise\resolve($channel); }
        };
        $discord = new HeartbeatDiscord();
        $channel = new HeartbeatChannel($discord);
        $channel->fixture = ['name' => 'nomads-1', 'guild' => (object) ['channels' => $repository]];
        $discord->fixture = $channel;
        $server->discord = $discord;
        $server->playercount = 'fixture';
        $server->playercountChannelUpdate();
        check($channel->name === 'nomads-offline' && $repository->saves === 1, 'Stale world was not shown as offline');
        $server->playercountChannelUpdate();
        check($repository->saves === 1, 'Unchanged offline name repeatedly saved');

        $now = 150;
        file_put_contents($path, record('300'));
        $server->playercountChannelUpdate();
        check($channel->name === 'nomads-0', 'Healthy zero-player world was not distinguished from offline');
        // A shard region of the same group adds its players; a ckey seen in both worlds counts once.
        mkdir($root.'/region');
        $shards = new ReflectionProperty($server, 'shardHeartbeats');
        $shards->setValue($server, [$root.'/region' => new Civ13\ServerHeartbeat($root.'/region/serverdata.txt', $clock)]);
        file_put_contents($root.'/region/serverdata.txt', record('10', 'b&c'));
        $server->playercountChannelUpdate();
        check($channel->name === 'nomads-0', 'A region still being baselined changed the count');
        $now = 165;
        file_put_contents($path, record('301', 'c'));
        file_put_contents($root.'/region/serverdata.txt', record('11', 'b&c'));
        $server->playercountChannelUpdate();
        check($channel->name === 'nomads-2', 'Shard players were not added to the group count');
        // Moderation, staff presence and the player list see every region's players, each once.
        check($server->players === ['c', 'b'] && $server->localServerPlayerCount() === 2, 'Group player list missed a shard region');
        // A secondary region (shard_of) is counted by its parent's channel and never renames it itself.
        $server->shardOf = 'tdm';
        $saves = $repository->saves;
        $channel->name = 'nomads-9';
        $server->playercountChannelUpdate();
        check($channel->name === 'nomads-9' && $repository->saves === $saves, 'A secondary shard region renamed its parent\'s player-count channel');
        $server->shardOf = '';
        $channel->name = 'nomads-2';
        unlink($root.'/region/serverdata.txt');
        rmdir($root.'/region');
        $shards->setValue($server, []);
        // region_group: every other region of the group file is watched under its own name, and the
        // embed lists the group's players by region. Region ids that are not plain names are ignored.
        $groupProperty = new ReflectionProperty($server, 'regionGroupFile');
        (new ReflectionProperty($server, 'roster'))->setValue($server, null);
        $sibling = $root.'-gaia';
        mkdir($sibling, 0700);
        $groupFile = $root.'/group.json';
        $group = ['root' => dirname($root), 'regions' => [['id' => basename($root), 'name' => 'North America'], ['id' => basename($sibling), 'name' => 'Gaia'], ['id' => '../escape', 'name' => 'Bad']]];
        file_put_contents($groupFile, "\xEF\xBB\xBF".json_encode($group)); // with a byte order mark, as a Windows editor saves it
        $groupProperty->setValue($server, $groupFile);
        try {
            file_put_contents($sibling.'/serverdata.txt', record('20', 'alice&bob'));
            $now = 180;
            file_put_contents($path, record('302', 'c'));
            $server->generateServerstatusEmbed(); // Gaia's first read is only a baseline
            check(array_keys($shards->getValue($server)) === [dirname($root).'/'.basename($sibling)], 'Group file watched the wrong regions');
            file_put_contents($sibling.'/serverdata.txt', record('21', 'alice&bob'));
            $now = 195;
            file_put_contents($path, record('303', 'c'));
            $grouped = fields($server->generateServerstatusEmbed());
            check(($grouped['Online Players (3)'] ?? null) === "**Gaia** (2): alice, bob\n**North America** (1): c", 'Status embed did not list players by region with most players first: '.($grouped['Online Players (3)'] ?? 'null'));
            $roundJson = json_encode($server->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR);
            check(str_contains($roundJson, 'Online Players (3)'), 'Round card did not count every region');
            check(($grouped['Map'] ?? null) === 'fixture', 'A plain front door borrowed another region\'s map');
            // A GATEWAY front door is empty: its players and map are the group's, from the mainland.
            // No `mainland` key: shard_group.py's default is the first region (Gaia here, as in tdm.json).
            $gatewayGroup = $group;
            $gatewayGroup['regions'] = [$group['regions'][1], $group['regions'][0] + ['kind' => 'GATEWAY'], $group['regions'][2]];
            file_put_contents($groupFile, json_encode($gatewayGroup));
            file_put_contents($sibling.'/serverdata.txt', record('22', 'alice&bob', false, 'Gaia'));
            $now = 210;
            file_put_contents($path, record('304', '', false, 'Gateway'));
            $gate = fields($server->generateServerstatusEmbed());
            check(($gate['Map'] ?? null) === 'Gaia' && ($gate['Online Players (3)'] ?? null) === "**Gaia** (2): alice, bob\n*Between regions* (1): c", 'Gateway status did not describe the mainland'); // c just left North America: kept between regions
            check($server->players === ['alice', 'bob', 'c'] && $server->localServerPlayerCount() === 3, 'Players behind the gateway were not counted');
            $gateRoundJson = json_encode($server->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR);
            check(str_contains($gateRoundJson, 'Gaia') && ! str_contains($gateRoundJson, '· Gateway'), 'Gateway round card showed the empty gateway map');
            // The gateway's own heartbeat is unreadable: the running mainland still fills the fields.
            file_put_contents($sibling.'/serverdata.txt', record('24', 'alice&bob', false, 'Gaia'));
            file_put_contents($path, 'torn');
            $down = fields($server->generateServerstatusEmbed());
            check(($down['Map'] ?? null) === 'Gaia' && ($down['Status'] ?? null) === 'Unknown', 'A gateway that is down hid the mainland');
            foreach (['306' => 225, '307' => 240] as $realtime => $now) { // the gateway comes back
                file_put_contents($path, record((string) $realtime, '', false, 'Gateway'));
                $server->generateServerstatusEmbed();
            }
            $group['regions'][0] = ['id' => basename($root), 'name' => 'North America'];
            // A region dropped from the file is no longer watched.
            $group['regions'] = [$group['regions'][0]];
            file_put_contents($groupFile, json_encode($group, JSON_PRETTY_PRINT));
            $server->generateServerstatusEmbed();
            check($shards->getValue($server) === [], 'A removed region was still watched');
        } finally {
            $groupProperty->setValue($server, '');
            (new ReflectionProperty($server, 'regionName'))->setValue($server, '');
            (new ReflectionProperty($server, 'roster'))->setValue($server, null);
            $shards->setValue($server, []);
            @unlink($sibling.'/serverdata.txt');
            @rmdir($sibling);
            @unlink($groupFile);
        }
        check(! array_key_exists('shardHeartbeats', $server->__toArray()) && ! array_key_exists('worlds', $server->__toArray()), 'Shard observation leaked into serialization');
        check(fields($server->generateServerstatusEmbed())['Status'] === 'Online', 'Recovery not reflected in renderer');
        unlink($path);
        check(fields($server->generateServerstatusEmbed())['Status'] === 'Unknown' && ! file_exists($path), 'Missing data failed closed or was recreated');
        check($server->players === [], 'Missing data retained players');
        $missingWire = json_decode(json_encode($server->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR), true);
        check(($missingWire['components'][0]['components'][0]['accessory']['url'] ?? null) === $server->playLink->url, 'Unknown heartbeat lost configured join link');

        $remote = server($root.'/never-created', $clock, '192.0.2.1');
        (new ReflectionProperty($remote, 'heartbeat'))->setValue($remote, new Civ13\ServerHeartbeat('unused', $clock, static function (): never { throw new RuntimeException('Remote directory was read'); }));
        $GLOBALS['host_read_forbidden'] = $hostPath;
        check(fields($remote->toEmbed())['Host'] === 'Unavailable', 'Remote status used a local or configured host');
        $remoteFields = fields($remote->generateServerstatusEmbed());
        check($remoteFields['Status'] === 'Unknown' && array_key_exists('Last Known Players', $remoteFields) && ! array_key_exists('Health', $remoteFields), 'Remote server inferred health or leaked internal field labels');
        unset($GLOBALS['host_read_forbidden']);
        $remote->players = ['cached'];
        check($remote->localServerPlayerCount() === 0 && $remote->players === ['cached'], 'Remote server counted or dropped its cached players');
        check(! array_key_exists('heartbeat', $server->__toArray()), 'Ephemeral observation leaked into serialization');
        echo "Production heartbeat renderer/cache/timer contracts passed\n";
    } finally {
        unset($GLOBALS['host_read_forbidden'], $GLOBALS['host_read_failure']);
        if (is_file($root.'/serverdata.txt')) { unlink($root.'/serverdata.txt'); }
        if (is_file($root.'/config/host.txt')) { unlink($root.'/config/host.txt'); }
        if (is_file($root.'/other/config/host.txt')) { unlink($root.'/other/config/host.txt'); }
        rmdir($root.'/config'); rmdir($root.'/other/config'); rmdir($root.'/other');
        rmdir($root);
    }
}
