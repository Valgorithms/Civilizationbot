<?php

declare(strict_types=1);

namespace Civ13 {
    function fsockopen(...$arguments): never { throw new \RuntimeException('Status attempted a network probe'); }
    function touch(...$arguments): never { throw new \RuntimeException('Status attempted to touch game data'); }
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


    // switch-game (Civ13 scripts/shard-group): one host runs TDM or Fortress Mode. The game it stopped has
    // keep_down on every region and leaves frozen serverdata.txt files behind.
    $base = sys_get_temp_dir().'/civ13-game-switch-'.bin2hex(random_bytes(4));
    $tdmRoot = $base.'/tdm';
    $fortRoot = $base.'/fortress-regions';
    foreach ([$tdmRoot.'/barracks', $tdmRoot.'/battle', $fortRoot.'/lobby', $fortRoot.'/fort1'] as $dir) {
        mkdir($dir, 0700, true);
    }
    $tdmFile = $base.'/tdm.json';
    $fortFile = $base.'/fortress.json';
    $tdm = fn (bool $down): array => ['group' => 'tdm', 'root' => $tdmRoot, 'regions' => [
        ['id' => 'barracks', 'name' => 'Barracks', 'kind' => 'BARRACKS'] + ($down ? ['keep_down' => true] : []),
        ['id' => 'battle', 'name' => 'Battle', 'kind' => 'BATTLE'] + ($down ? ['keep_down' => true] : []),
    ]];
    $fort = fn (bool $down): array => ['group' => 'fortress', 'game' => 'ps13', 'root' => $fortRoot, 'regions' => [
        ['id' => 'fort1', 'name' => 'Fort 1', 'kind' => 'PS13_FORT'] + ($down ? ['keep_down' => true] : []),
        ['id' => 'lobby', 'name' => 'Fortress lobby', 'kind' => 'PS13_LOBBY'] + ($down ? ['keep_down' => true] : []),
    ]];
    $write = function (string $file, array $group): void { // a new size or time so the bot sees the change
        file_put_contents($file, json_encode($group, JSON_PRETTY_PRINT).str_repeat(' ', random_int(0, 64)));
        touch($file, time() + random_int(1, 1000000));
    };
    $ps13 = fn (string $time, string $players, string $map): string => '<b>Server Status</b>: Online;<b>Address</b>: byond://127.0.0.1:1714;'
        ."<b>Map</b>: $map;<b>Gamemode</b>: Fortress Mode;<b>Players</b>: ".($players === '' ? 0 : count(explode('&', $players))).';'
        ."realtime=$time;world.address=127.0.0.1;round_timer=00:00;map=$map;epoch=Fortress Mode;season=-;ckey_list=$players;"
        .'allow_vote_restart=0;game=ps13;fortress_role=lobby;fortresses_running=1;fortresses_queued=0;';
    try {
        // Helpers.
        check(Civ13\GameGroupSwitch::dormant($tdm(true)) && ! Civ13\GameGroupSwitch::dormant($tdm(false)), 'Dormant group misread');
        check(! Civ13\GameGroupSwitch::dormant(['root' => '/x', 'regions' => []]), 'An empty group is not a dormant game');
        check(Civ13\GameGroupSwitch::frontDoor($fort(false))['id'] === 'lobby', 'The Fortress lobby is the front door, not the first region');
        check(Civ13\GameGroupSwitch::frontDoor($tdm(false))['id'] === 'barracks', 'A group without a lobby or gateway enters through its first region');
        check(Civ13\GameGroupSwitch::frontDoor(['root' => '/x', 'mainland' => 'battle'] + $tdm(false))['id'] === 'battle', 'The mainland key was ignored');
        file_put_contents($base.'/bom.json', "\xEF\xBB\xBF".json_encode($tdm(true)));
        check(Civ13\GameGroupSwitch::read($base.'/bom.json') !== null && Civ13\GameGroupSwitch::read($base.'/missing.json') === null, 'Group file read failed');

        $write($tdmFile, $tdm(true));
        $write($fortFile, $fort(false));
        // Frozen TDM records, left when switch-game stopped TDM.
        file_put_contents($tdmRoot.'/barracks/serverdata.txt', record('100', 'old'));
        file_put_contents($tdmRoot.'/battle/serverdata.txt', record('100', 'old'));
        $now = 0;
        $clock = function () use (&$now): float { return (float) $now; };

        // TDM Battle, a shard_group region of tdm.json: off on purpose, never "Stale heartbeat".
        $battle = server($tdmRoot.'/battle/serverdata.txt', $clock);
        (new ReflectionProperty($battle, 'ownGroupFile'))->setValue($battle, $tdmFile);
        (new ReflectionProperty($battle, 'ownRegionId'))->setValue($battle, 'battle');
        (new ReflectionProperty($battle, 'alternateGroupFile'))->setValue($battle, $fortFile);
        (new ReflectionProperty($battle, 'alternateName'))->setValue($battle, 'Fortress Mode');
        foreach ([0, 200, 400] as $now) {
            $off = fields($battle->generateServerstatusEmbed());
        }
        check(($off['Nomads'] ?? null) === 'Off', 'A kept-down Battle did not read Off');
        check(($off['Observation'] ?? null) === Civ13\GameServer::NOT_RUNNING && ! str_contains(json_encode($off), 'on purpose'), 'Battle did not read Not running: '.json_encode($off));
        check($battle->players === [] && Civ13\PlayercountChannel::label((new ReflectionProperty($battle, 'worlds'))->getValue($battle)) === 'offline', 'A kept-down world kept players or a count');

        // The TDM front door (region_group tdm.json, the Barracks) shows Fortress Mode while TDM is dormant.
        $front = server($tdmRoot.'/barracks/serverdata.txt', $clock);
        (new ReflectionProperty($front, 'regionGroupFile'))->setValue($front, $tdmFile);
        (new ReflectionProperty($front, 'alternateGroupFile'))->setValue($front, $fortFile);
        (new ReflectionProperty($front, 'alternateName'))->setValue($front, 'Fortress Mode');
        file_put_contents($fortRoot.'/lobby/serverdata.txt', $ps13('500', 'val', 'Fortress lobby'));
        file_put_contents($fortRoot.'/fort1/serverdata.txt', $ps13('500', 'urist&zon', 'Boatmurdered'));
        $front->generateServerstatusEmbed(); // baseline
        file_put_contents($fortRoot.'/lobby/serverdata.txt', $ps13('501', 'val', 'Fortress lobby'));
        file_put_contents($fortRoot.'/fort1/serverdata.txt', $ps13('501', 'urist&zon', 'Boatmurdered'));
        $following = fields($front->generateServerstatusEmbed());
        check(($following['Nomads: Fortress Mode'] ?? null) === 'Heartbeat advancing', 'The TDM front door did not follow Fortress Mode: '.json_encode($following));
        check(($following['Map'] ?? null) === 'Fortress lobby', 'Fortress Mode status did not describe the lobby');
        check(($following['Online Players (3)'] ?? null) === "**Fortress lobby** (1): val\n**Fort 1** (2): urist, zon", 'Fortress Mode players were not listed by world: '.json_encode($following));
        // Every server on the host has its own field: Fortress Mode's worlds and TDM's, which are off.
        check(($following['Fortress lobby'] ?? null) === 'Running, 1 player' && ($following['Fort 1'] ?? null) === 'Running, 2 players', 'Fortress Mode servers lacked their own fields: '.json_encode($following));
        check(($following['Barracks'] ?? null) === 'Off' && ($following['Battle'] ?? null) === 'Off', 'TDM servers were not listed as Off beside Fortress Mode: '.json_encode($following));
        check(($following['Observation'] ?? null) === '2 of 4 servers running; 2 off', 'The observation did not cover every server: '.json_encode($following));
        check(Civ13\PlayercountChannel::label((new ReflectionProperty($front, 'worlds'))->getValue($front)) === '3', 'The player-count channel did not count Fortress Mode');
        check($front->players === [], 'Fortress Mode players were fed to TDM moderation and staff presence');
        check(! array_key_exists($tdmRoot.'/battle', (new ReflectionProperty($front, 'shardHeartbeats'))->getValue($front)), 'Kept-down Battle was still watched');

        // The round embed shows Fortress Mode's live status, not the stored TDM round.
        (new ReflectionProperty($front, 'current_round'))->setValue($front, 'tdm-round-1');
        (new ReflectionProperty($front, 'rounds'))->setValue($front, ['tdm-round-1' => ['start' => 1700000000, 'players' => ['old' => []]]]);
        $roundWire = json_decode(json_encode($front->createCurrentRoundEmbedMessageBuilder(), JSON_THROW_ON_ERROR), true);
        $roundFields = array_column($roundWire['embeds'][0]['fields'], 'value', 'name');
        check(! isset($roundFields['Start']) && ! isset($roundFields['Participating Players (1)']) && ($roundFields['Map'] ?? null) === 'Fortress lobby', 'The round embed mixed a TDM round into Fortress Mode: '.json_encode($roundFields));
        // A fort slot kept down in an awake group is Off and its frozen players are not counted.
        $fortDown = $fort(false);
        $fortDown['regions'][0]['keep_down'] = true;
        $write($fortFile, $fortDown);
        // (A player who was just in a stopping slot shows "between regions" for the roster's grace period; start fresh.)
        (new ReflectionProperty($front, 'roster'))->setValue($front, null);
        file_put_contents($fortRoot.'/lobby/serverdata.txt', $ps13('502', 'val', 'Fortress lobby'));
        file_put_contents($fortRoot.'/fort1/serverdata.txt', $ps13('502', 'urist&zon', 'Boatmurdered'));
        $front->generateServerstatusEmbed();
        file_put_contents($fortRoot.'/lobby/serverdata.txt', $ps13('503', 'val', 'Fortress lobby'));
        $slotDown = fields($front->generateServerstatusEmbed());
        check($front->players === [] && Civ13\PlayercountChannel::label((new ReflectionProperty($front, 'worlds'))->getValue($front)) === '1', 'A kept-down fort slot still counted its players: '.json_encode($slotDown));
        // A group file caught mid-write keeps the whole selection: still Fortress Mode, not the Barracks.
        $write($fortFile, $fort(false));
        file_put_contents($tdmFile, '{"root": ');
        touch($tdmFile, time() + 2000001);
        file_put_contents($fortRoot.'/lobby/serverdata.txt', $ps13('504', 'val', 'Fortress lobby'));
        $torn = fields($front->generateServerstatusEmbed());
        check(isset($torn['Nomads: Fortress Mode']), 'A torn group file dropped the Fortress Mode selection: '.json_encode($torn));

        // Only the Barracks kept down (a launcher keep_down): it reads Off, Battle's players still count.
        $partial = $tdm(false);
        $partial['regions'][0]['keep_down'] = true;
        $write($tdmFile, $partial);
        $write($fortFile, $fort(true));
        (new ReflectionProperty($front, 'roster'))->setValue($front, null);
        foreach (['200' => 700, '201' => 715] as $realtime => $now) {
            file_put_contents($tdmRoot.'/battle/serverdata.txt', record((string) $realtime, 'fighter'));
            $part = fields($front->generateServerstatusEmbed());
        }
        check(($part['Nomads'] ?? null) === 'Off' && $front->players === ['fighter'], 'A kept-down Barracks hid the awake Battle: '.json_encode($part));
        check(Civ13\PlayercountChannel::label((new ReflectionProperty($front, 'worlds'))->getValue($front)) === '1', 'Battle players were not counted beside an Off Barracks');

        // Switch back: TDM runs, Fortress Mode is kept down. Battle and the Barracks are watched again.
        $write($tdmFile, $tdm(false));
        $write($fortFile, $fort(true));
        foreach (['101' => 600, '102' => 615] as $realtime => $now) {
            file_put_contents($tdmRoot.'/battle/serverdata.txt', record((string) $realtime, 'a'));
            file_put_contents($tdmRoot.'/barracks/serverdata.txt', record((string) $realtime, 'b'));
            $back = fields($battle->generateServerstatusEmbed());
            $barracks = fields($front->generateServerstatusEmbed());
        }
        check(($back['Nomads'] ?? null) === 'Heartbeat advancing', 'Battle did not come back: '.json_encode($back));
        check(($barracks['Nomads'] ?? null) === 'Unknown' || ($barracks['Nomads'] ?? null) === 'Heartbeat advancing', 'The front door kept following Fortress Mode: '.json_encode($barracks));
        check(! isset($barracks['Nomads: Fortress Mode']) && array_keys((new ReflectionProperty($front, 'shardHeartbeats'))->getValue($front)) === [$tdmRoot.'/battle'], 'The front door did not watch TDM again');
        check(($barracks['Battle'] ?? null) === 'Running, 1 player' && ($barracks['Fortress lobby'] ?? null) === 'Off' && ($barracks['Fort 1'] ?? null) === 'Off', 'TDM status did not list every server: '.json_encode($barracks));
        check(! isset($barracks['Barracks']) || in_array($barracks['Barracks'], ['Running, 1 player', 'Waiting for a heartbeat'], true), 'The Barracks field misread: '.json_encode($barracks));

        // A Fortress world woken while TDM runs is observed on its own, not called off, and never counted.
        $fortAwake = $fort(true);
        $fortAwake['regions'][0]['keep_down'] = false;
        $write($fortFile, $fortAwake);
        foreach (['600' => 630, '601' => 645] as $realtime => $now) {
            file_put_contents($fortRoot.'/fort1/serverdata.txt', $ps13((string) $realtime, 'urist', 'Boatmurdered'));
            file_put_contents($tdmRoot.'/battle/serverdata.txt', record((string) $realtime, 'a'));
            file_put_contents($tdmRoot.'/barracks/serverdata.txt', record((string) $realtime, 'b'));
            $mixed = fields($front->generateServerstatusEmbed());
        }
        check(($mixed['Fort 1'] ?? null) === 'Running, 1 player' && ($mixed['Fortress lobby'] ?? null) === 'Off', 'An awake Fortress world beside TDM misread: '.json_encode($mixed));
        check(! in_array('urist', $front->players, true) && Civ13\PlayercountChannel::label((new ReflectionProperty($front, 'worlds'))->getValue($front)) === '2', 'The other game was counted in the TDM channel');
        $write($fortFile, $fort(true));

        // Without an alternate group, a kept-down world is still Off, and the reason names no other game.
        $write($tdmFile, $tdm(true));
        (new ReflectionProperty($battle, 'alternateGroupFile'))->setValue($battle, '');
        $plain = fields($battle->generateServerstatusEmbed());
        check(($plain['Nomads'] ?? null) === 'Off' && ($plain['Observation'] ?? null) === Civ13\GameServer::NOT_RUNNING && ! isset($plain['Online Players (1)']), 'A kept-down world without an alternate misread: '.json_encode($plain));

        // Large groups: past SERVER_FIELDS servers the list moves to "Servers" fields, one line each.
        $many = [];
        for ($i = 1; $i <= 40; $i++) {
            $many[] = ['name' => "Region $i", 'state' => $i % 3 === 0 ? 'off' : 'advancing', 'reason' => '', 'age' => null, 'players' => $i % 3 === 0 ? [] : ['p'.$i]];
        }
        $listed = Civ13\GameServer::serverFields($many);
        check(count($listed) <= 3 && $listed[0][0] === 'Servers (40)' && str_contains($listed[0][1], '**Region 1**: Running, 1 player') && str_contains($listed[0][1], '**Region 3**: Off'), 'A large group did not fold into Servers fields: '.json_encode($listed));
        check(array_reduce($listed, fn (bool $ok, array $field): bool => $ok && strlen($field[1]) <= 1024, true), 'A Servers field passed 1024 characters');
        check(Civ13\GameServer::serversSummary($many) === '27 of 40 servers running; 13 off', 'Summary miscounted: '.Civ13\GameServer::serversSummary($many));
        check(Civ13\GameServer::serverObservation(['state' => 'stale', 'reason' => '', 'age' => 300.0, 'players' => []]) === 'Stale heartbeat (5m)', 'A stale server did not show its age');
        check(! array_key_exists('following', $front->__toArray()) && ! array_key_exists('heartbeatPath', $front->__toArray()), 'Switch observation leaked into serialization');
    } finally {
        foreach ([$tdmRoot.'/barracks', $tdmRoot.'/battle', $fortRoot.'/lobby', $fortRoot.'/fort1'] as $dir) {
            @unlink($dir.'/serverdata.txt');
            @rmdir($dir);
        }
        @rmdir($tdmRoot);
        @rmdir($fortRoot);
        foreach ([$tdmFile, $fortFile, $base.'/bom.json'] as $file) {
            @unlink($file);
        }
        @rmdir($base);
    }
    echo "Game switch heartbeat contracts passed\n";
}
