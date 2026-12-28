<?php

declare(strict_types=1);

// Offline contract test for StatusChannelWatcher & PortableProfile status_channels validation.
// No Composer, Discord, network sockets, or live bot bootstrap required.
require __DIR__.'/../../src/Civ13/ServerHeartbeat.php';
require __DIR__.'/../../src/Civ13/GameGroupSwitch.php';
require __DIR__.'/../../src/Civ13/PlayercountChannel.php';
require __DIR__.'/../../src/Civ13/StatusChannelWatcher.php';
require __DIR__.'/../../src/Civ13/PortableProfile.php';

use Civ13\PortableProfile;
use Civ13\StatusChannelWatcher;

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $call, string $message): void
{
    try {
        $call();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException('Expected rejection: '.$message);
}

final class SyncPromise
{
    public function __construct(private mixed $value) {}
    public function then(callable $onFulfilled): self
    {
        $onFulfilled($this->value);
        return $this;
    }
}

// 1. BYOND Topic packet encoding & response parsing (Kepler Station ?status format)
$packet = StatusChannelWatcher::encodeByondTopic('?status');
check(str_starts_with($packet, "\x00\x83"), 'BYOND Topic header must start with 0x00 0x83');
check(str_ends_with($packet, "?status\x00"), 'BYOND Topic packet must end with null-terminated query');

$payload = "version=%2ftg%2fStation+13&mode=extended&players=7&map_name=Romulus+Facility&round_id=42&round_duration=4500&security_level=blue&gamestate=3&map_age=Nominal+%28100%2F100%29&enter=1&host=Kepler+Host\x00";
$rawResp = "\x00\x83".pack('n', strlen($payload) + 1)."\x06".$payload;
check(StatusChannelWatcher::parseByondTopicPlayers($rawResp) === 7, 'Must parse players=7 from TG ?status response');
$parsedTopic = StatusChannelWatcher::parseByondTopicStatus($rawResp);
check($parsedTopic !== null && $parsedTopic['players'] === 7, 'Must parse structured BYOND Topic status');
check($parsedTopic['map_name'] === 'Romulus Facility', 'Must decode map_name from Topic response');
check($parsedTopic['mode'] === 'extended', 'Must decode mode from Topic response');
check($parsedTopic['round_id'] === '42', 'Must decode round_id from Topic response');
check($parsedTopic['round_duration'] === 4500, 'Must decode round_duration from Topic response');
check($parsedTopic['security_level'] === 'blue', 'Must decode security_level from Topic response');
check($parsedTopic['gamestate'] === 3, 'Must decode gamestate from Topic response');
check($parsedTopic['map_age'] === 'Nominal (100/100)', 'Must decode map_age from Topic response');
check($parsedTopic['enter'] === true, 'Must decode enter flag from Topic response');
check($parsedTopic['host'] === 'Kepler Host', 'Must decode host from Topic response');

// 1b. Civ13/PS13 serverdata ckey_list (& and , delimiters) & named fields
check(
    StatusChannelWatcher::parseServerdataPlayers('<b>Server Status</b>: Online;ckey_list=Alice&bob&alice;realtime=100;') === ['alice', 'bob'],
    'Must split &-delimited ckey_list and deduplicate'
);
check(
    StatusChannelWatcher::parseServerdataPlayers('<b>Server Status</b>: Online;ckey_list=alice,bob&carol;realtime=100;') === ['alice', 'bob', 'carol'],
    'Must split both , and & ckey_list delimiters'
);
$hotelFields = StatusChannelWatcher::parseServerdataFields(
    '<b>Server Status</b>: Online;<b>Address</b>: byond://127.0.0.1:2021;<b>Map</b>: Hotel Delphine;<b>Gamemode</b>: Hotel Delphine;<b>Players</b>: 0;realtime=1000;round_timer=01:15;map=Hotel Delphine;epoch=1713;season=Spring;ckey_list=;allow_vote_restart=1;<b>Joining</b>: Opens at round start;towns=;'
);
check($hotelFields['map'] === 'Hotel Delphine' && $hotelFields['epoch'] === '1713' && $hotelFields['season'] === 'Spring', 'Must extract map/epoch/season from serverdata');
check($hotelFields['round_timer'] === '01:15' && $hotelFields['joining'] === 'Opens at round start', 'Must extract round_timer and Joining status');

$zeroPayload = "version=%2ftg%2fStation+13&players=0\x00";
$zeroResp = "\x00\x83".pack('n', strlen($zeroPayload) + 1)."\x06".$zeroPayload;
check(StatusChannelWatcher::parseByondTopicPlayers($zeroResp) === 0, 'Must parse players=0');

check(StatusChannelWatcher::parseByondTopicPlayers('') === null, 'Empty response must return null');
check(StatusChannelWatcher::parseByondTopicPlayers("\x00\x83\x00\x02\x2a\x00") === null, 'Non-string BYOND response must return null');
check(StatusChannelWatcher::parseByondTopicPlayers("\x00\x83".pack('n', 10)."\x06mode=tdm\x00") === null, 'Missing players field must return null');

// 2. Region-group heartbeat + BYOND Topic watcher end-to-end (filesystem in temp dir, no sockets)
$root = sys_get_temp_dir().'/bot-status-channels-'.bin2hex(random_bytes(8));
mkdir($root.'/fortress/lobby', 0700, true);
mkdir($root.'/fortress/fort1', 0700, true);
mkdir($root.'/outbreak/outbreak', 0700, true);
mkdir($root.'/vendor', 0700, true);
try {
    $fortGroup = $root.'/fortress.json';
    file_put_contents($fortGroup, json_encode([
        'root' => $root.'/fortress',
        'regions' => [
            ['id' => 'lobby', 'name' => 'Fortress Lobby'],
            ['id' => 'fort1', 'name' => 'Fortress 1'],
        ],
    ]));
    $outbreakGroup = $root.'/outbreak.json';
    file_put_contents($outbreakGroup, json_encode([
        'root' => $root.'/outbreak',
        'regions' => [
            ['id' => 'outbreak', 'name' => 'Outbreak', 'keep_down' => true],
        ],
    ]));

    $now = 100.0;
    $clock = static function () use (&$now): float { return $now; };
    $makeRecord = static fn (int $rt, string ...$ckeys): string =>
        '<b>Server Status</b>: Online;<b>Players</b>: '.count($ckeys).';ckey_list='.implode(',', $ckeys).';realtime='.$rt.';';

    file_put_contents($root.'/fortress/lobby/serverdata.txt', $makeRecord(1000, 'alice'));
    file_put_contents($root.'/fortress/fort1/serverdata.txt', $makeRecord(2000, 'alice', 'bob'));

    $keplerPlayers = 3;
    $topicProbe = static function (string $host, int $port) use (&$keplerPlayers): SyncPromise {
        check($host === '127.0.0.1' && $port === 1925, 'Unexpected BYOND topic target');
        return new SyncPromise($keplerPlayers);
    };

    $watcher = new StatusChannelWatcher([
        ['channel' => '1586543188116504619', 'region_group' => $fortGroup],
        ['channel' => '1586543192176852992', 'region_group' => $outbreakGroup],
        ['channel' => '1586543195129647114', 'byond_topic' => ['host' => '127.0.0.1', 'port' => 1925]],
    ], $clock, null, $topicProbe);

    $channels = [
        '1586543188116504619' => (object) ['id' => '1586543188116504619', 'name' => 'fortress-offline', 'created' => true],
        '1586543192176852992' => (object) ['id' => '1586543192176852992', 'name' => 'outbreak-0', 'created' => true],
        '1586543195129647114' => (object) ['id' => '1586543195129647114', 'name' => 'kepler-offline', 'created' => true],
    ];
    $renames = [];
    $getChannel = static fn (string $id): ?object => $channels[$id] ?? null;
    $doRename = static function (object $ch, string $name) use (&$renames): void {
        $renames[$ch->id] = $name;
        $ch->name = $name;
    };

    // Baseline poll: fortress is still unknown (no rename), outbreak is kept_down (offline), kepler is 3.
    $watcher->pollHeartbeats();
    $watcher->updateChannels($getChannel, $doRename);
    check(!isset($renames['1586543188116504619']), 'Fortress baseline poll must not rename channel yet');
    check(($renames['1586543192176852992'] ?? null) === 'outbreak-offline', 'Kept-down outbreak must rename to outbreak-offline');
    check(($renames['1586543195129647114'] ?? null) === 'kepler-3', 'Kepler must rename to kepler-3');

    // Second poll after realtime advances: fortress has 2 distinct players (alice + bob).
    $now = 115.0;
    file_put_contents($root.'/fortress/lobby/serverdata.txt', $makeRecord(1100, 'alice'));
    file_put_contents($root.'/fortress/fort1/serverdata.txt', $makeRecord(2100, 'alice', 'bob'));
    $keplerPlayers = null; // Kepler goes offline
    $renames = [];
    $watcher->pollHeartbeats();
    $watcher->updateChannels($getChannel, $doRename);
    check(($renames['1586543188116504619'] ?? null) === 'fortress-2', 'Fortress advancing across 2 regions must deduplicate ckeys to fortress-2');
    check(!isset($renames['1586543192176852992']), 'Unchanged outbreak-offline must not rename again');
    check(($renames['1586543195129647114'] ?? null) === 'kepler-offline', 'Offline Kepler must rename to kepler-offline');

    // The card game server: people are counted once, its computer opponent never.
    $matches = json_encode(['ok' => true, 'matches' => [
        ['stage' => 'waiting', 'players' => [['id' => 'Alice']]],
        ['stage' => 'main', 'practice' => true, 'players' => [['id' => 'alice'], ['id' => 'practice-bot']]],
        ['stage' => 'main', 'practice' => false, 'players' => [['id' => 'bob'], ['id' => 'carol']]],
    ]]);
    check(StatusChannelWatcher::parseCardServerMatches($matches) === ['players' => 3, 'games' => 2, 'waiting' => 1], 'Must count distinct people, games and open tables');
    check(StatusChannelWatcher::parseCardServerMatches('{"ok":true,"matches":[]}') === ['players' => 0, 'games' => 0, 'waiting' => 0], 'An idle card server has no players');
    foreach ([null, '', 'not json', '[]', '{"ok":false,"matches":[]}', '{"ok":true}'] as $bad) {
        check(StatusChannelWatcher::parseCardServerMatches($bad) === null, 'Anything but a list of matches is no answer');
    }
    $cardStatus = StatusChannelWatcher::parseCardServerMatches($matches);
    $cardChannel = (object) ['id' => '1586891906141397185', 'name' => 'mtg-offline'];
    $cardWatcher = new StatusChannelWatcher(
        [['channel' => '1586891906141397185', 'card_server' => ['host' => '127.0.0.1', 'port' => 45304]]],
        null,
        null,
        static fn () => throw new RuntimeException('A card server must not get a BYOND question'),
        static function (string $host, int $port) use (&$cardStatus): SyncPromise {
            check($host === '127.0.0.1' && $port === 45304, 'Unexpected card server address');
            return new SyncPromise($cardStatus);
        }
    );
    $renameCard = static function (object $channel, string $name): void { $channel->name = $name; };
    $cardWatcher->updateChannels(static fn () => $cardChannel, $renameCard);
    check($cardChannel->name === 'mtg-3', 'A card server with 3 people must rename to mtg-3');
    $cardStatus = null;
    $cardWatcher->updateChannels(static fn () => $cardChannel, $renameCard);
    check($cardChannel->name === 'mtg-offline', 'A silent card server must rename to mtg-offline');

    // 3. PortableProfile status_channels validation
    file_put_contents($root.'/separate.env', 'TOKEN=synthetic');
    $baseProfile = [
        'http_port' => 25565,
        'schema' => 'civilizationbot.portable.v1',
        'root' => $root,
        'state_dir' => $root,
        'env_file' => $root.'/separate.env',
        'gitdir' => $root,
        'options' => [
            'channel_ids' => [],
            'role_ids' => [],
            'status_channels' => [
                ['channel' => '1586543188116504619', 'region_group' => $fortGroup, 'name' => 'Fortress Mode', 'host' => 'Aurora', 'play' => ['url' => 'https://civ13.com/fortress/']],
                ['channel' => '1586543195129647114', 'byond_topic' => ['host' => '127.0.0.1', 'port' => 1925], 'name' => 'Kepler Station'],
                ['channel' => '1586891906141397185', 'card_server' => ['host' => '127.0.0.1', 'port' => 45304], 'name' => 'MTG'],
            ],
        ],
        'servers' => [
            'test' => [
                'basedir' => $root, 'ip' => '127.0.0.1', 'port' => 1714, 'name' => 'TEST1714', 'host' => 'fixture', 'enabled' => false,
                'discussion' => '', 'playercount' => '', 'ooc' => '', 'lobby' => '', 'asay' => '', 'ic' => '',
                'transit' => '', 'adminlog' => '', 'debug' => '', 'garbage' => '', 'runtime' => '', 'attack' => '',
            ],
        ],
    ];
    $pFile = $root.'/profile.json';
    file_put_contents($pFile, json_encode($baseProfile));
    $loaded = PortableProfile::load($pFile);
    $opts = PortableProfile::runtimeOptions($loaded);
    check(count($opts['status_channels']) === 3, 'Valid status_channels must survive runtimeOptions');
    check(($opts['status_channels'][0]['name'] ?? null) === 'Fortress Mode', 'Optional name must survive runtimeOptions');
    check(($opts['status_channels'][0]['host'] ?? null) === 'Aurora', 'Optional host must survive runtimeOptions');
    check(($opts['status_channels'][0]['play']['url'] ?? null) === 'https://civ13.com/fortress/', 'Optional play URL must survive runtimeOptions');

    check(($opts['status_channels'][2]['card_server'] ?? null) === ['host' => '127.0.0.1', 'port' => 45304], 'card_server must survive runtimeOptions');

    // Negative controls
    $badCases = [
        'non-loopback byond_topic' => [['channel' => '1586543195129647114', 'byond_topic' => ['host' => 'civ13.com', 'port' => 1925]]],
        'non-loopback card_server' => [['channel' => '1586891906141397185', 'card_server' => ['host' => 'civ13.com', 'port' => 45304]]],
        'card_server beside byond_topic' => [['channel' => '1586891906141397185', 'card_server' => ['host' => '127.0.0.1', 'port' => 45304], 'byond_topic' => ['host' => '127.0.0.1', 'port' => 1925]]],
        'invalid port' => [['channel' => '1586543195129647114', 'byond_topic' => ['host' => '127.0.0.1', 'port' => 70000]]],
        'bad snowflake' => [['channel' => 'not-a-channel', 'region_group' => $fortGroup]],
        'both sources' => [['channel' => '1586543188116504619', 'region_group' => $fortGroup, 'byond_topic' => ['host' => '127.0.0.1', 'port' => 1925]]],
        'neither source' => [['channel' => '1586543188116504619']],
        'relative region_group' => [['channel' => '1586543188116504619', 'region_group' => 'relative/fortress.json']],
        'unknown field' => [['channel' => '1586543188116504619', 'region_group' => $fortGroup, 'bogus' => true]],
        'non-https play URL' => [['channel' => '1586543188116504619', 'region_group' => $fortGroup, 'play' => ['url' => 'http://civ13.com/fortress/']]],
        'multiline name' => [['channel' => '1586543188116504619', 'region_group' => $fortGroup, 'name' => "Hotel\nDelphine"]],
    ];
    foreach ($badCases as $label => $badList) {
        $bad = $baseProfile;
        $bad['options']['status_channels'] = $badList;
        file_put_contents($pFile, json_encode($bad));
        rejects(static fn () => PortableProfile::load($pFile), $label);
    }

    echo "StatusChannelWatcher & PortableProfile status_channels contracts passed\n";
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
