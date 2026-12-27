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

$payload = "version=%2ftg%2fStation+13&mode=extended&players=7&map_name=Romulus+Facility\x00";
$rawResp = "\x00\x83".pack('n', strlen($payload) + 1)."\x06".$payload;
check(StatusChannelWatcher::parseByondTopicPlayers($rawResp) === 7, 'Must parse players=7 from TG ?status response');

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
                ['channel' => '1586543188116504619', 'region_group' => $fortGroup],
                ['channel' => '1586543195129647114', 'byond_topic' => ['host' => '127.0.0.1', 'port' => 1925]],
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
    check(count($opts['status_channels']) === 2, 'Valid status_channels must survive runtimeOptions');

    // Negative controls
    $badCases = [
        'non-loopback byond_topic' => [['channel' => '1586543195129647114', 'byond_topic' => ['host' => 'civ13.com', 'port' => 1925]]],
        'invalid port' => [['channel' => '1586543195129647114', 'byond_topic' => ['host' => '127.0.0.1', 'port' => 70000]]],
        'bad snowflake' => [['channel' => 'not-a-channel', 'region_group' => $fortGroup]],
        'both sources' => [['channel' => '1586543188116504619', 'region_group' => $fortGroup, 'byond_topic' => ['host' => '127.0.0.1', 'port' => 1925]]],
        'neither source' => [['channel' => '1586543188116504619']],
        'relative region_group' => [['channel' => '1586543188116504619', 'region_group' => 'relative/fortress.json']],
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
