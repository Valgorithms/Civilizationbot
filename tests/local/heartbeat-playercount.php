<?php

declare(strict_types=1);

// No Composer, Discord, game or bot bootstrap: player-count channel naming only.
require __DIR__.'/../../src/Civ13/ServerHeartbeat.php';
require __DIR__.'/../../src/Civ13/GameGroupSwitch.php';
require __DIR__.'/../../src/Civ13/PlayercountChannel.php';

use Civ13\PlayercountChannel;
use Civ13\ServerHeartbeat;

function check(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

$up = fn (string ...$players): array => ['state' => 'advancing', 'reason' => 'Heartbeat advanced between recent observations', 'players' => $players];
$stale = ['state' => 'stale', 'reason' => 'No heartbeat progress observed for at least 120 seconds', 'players' => []];
$missing = ['state' => 'unknown', 'reason' => ServerHeartbeat::MISSING, 'players' => []];
$waiting = ['state' => 'unknown', 'reason' => 'Waiting to observe heartbeat progress', 'players' => []];
$torn = ['state' => 'unknown', 'reason' => ServerHeartbeat::MALFORMED, 'players' => []];

check(PlayercountChannel::label([]) === null, 'An unobserved (remote or disabled) server must keep its name');
check(PlayercountChannel::label([$stale]) === 'offline', 'A stale heartbeat must read offline, not unknown');
check(PlayercountChannel::label([$missing]) === 'offline', 'A missing serverdata.txt must read offline');
check(PlayercountChannel::label([$waiting]) === null, 'A baseline read must not rename the channel');
check(PlayercountChannel::label([$torn]) === null, 'A torn or unreadable read must not claim offline');

// Only an absent file reports MISSING; an existing but malformed file reports MALFORMED.
$root = sys_get_temp_dir().'/bot-playercount-'.bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
    $now = 0.0;
    $clock = static function () use (&$now): float { return $now; };
    $absent = new ServerHeartbeat($root.'/serverdata.txt', $clock);
    check($absent->poll()['reason'] === ServerHeartbeat::MALFORMED, 'A file deleted mid-rewrite must not read as missing at once');
    $now = 60.0;
    check($absent->poll()['reason'] === ServerHeartbeat::MALFORMED, 'A short absence must not read as missing');
    $now = 120.0;
    check($absent->poll()['reason'] === ServerHeartbeat::MISSING, 'A file absent for the stale window must read as missing');
    file_put_contents($root.'/serverdata.txt', '<b>Server Status</b>: Onl');
    $absent->poll();
    unlink($root.'/serverdata.txt');
    $now = 135.0;
    check($absent->poll()['reason'] === ServerHeartbeat::MALFORMED, 'The file reappearing must restart the absence window');
    file_put_contents($root.'/serverdata.txt', '<b>Server Status</b>: Onl');
    check((new ServerHeartbeat($root.'/serverdata.txt'))->poll()['reason'] === ServerHeartbeat::MALFORMED, 'Torn file must read as malformed');
} finally {
    if (is_file($root.'/serverdata.txt')) { unlink($root.'/serverdata.txt'); }
    rmdir($root);
}
check(PlayercountChannel::label([$up()]) === '0', 'A running empty world must read 0');
check(PlayercountChannel::label([$up('a', 'b')]) === '2', 'A running world must read its player count');
check(PlayercountChannel::label([$up('a'), $up('b', 'c'), $stale]) === '3', 'Shard regions must add up');
check(PlayercountChannel::label([$up('a'), $up('a', 'b')]) === '2', 'A ckey seen in two regions mid-travel counts once');
check(PlayercountChannel::label([$stale, $up('b')]) === '1', 'A down main world must not hide players in a running region');
check(PlayercountChannel::label([$stale, $missing]) === 'offline', 'Every world down must read offline');
check(PlayercountChannel::label([$stale, $waiting]) === null, 'A region still being baselined must not flip the name to offline');
$keptDown = ['state' => 'unknown', 'reason' => Civ13\GameGroupSwitch::KEPT_DOWN.'; Fortress Mode is running instead', 'players' => []];
check(PlayercountChannel::label([$keptDown]) === 'offline', 'A world switch-game kept down must read offline, not warming up');

check(PlayercountChannel::rename('pers-unknown', 'offline') === 'pers-offline', 'Old unknown names must be replaced');
check(PlayercountChannel::rename('pers-offline', 'offline') === null, 'An unchanged name must not be saved again');
check(PlayercountChannel::rename('pers-offline', '4') === 'pers-4', 'Coming back up must show the count');
check(PlayercountChannel::rename('nomads-eu-12', '13') === 'nomads-eu-13', 'A hyphenated prefix must survive');
check(PlayercountChannel::rename('pers', '2') === 'pers-2', 'A bare prefix gains a count');
check(PlayercountChannel::rename('nomads-eu', '2') === 'nomads-eu-2', 'A hyphenated prefix without a count is kept whole');

echo "Player-count channel contracts passed\n";
