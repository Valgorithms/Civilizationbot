<?php
declare(strict_types=1);

// Notices go to each player's private thread in #pers-mail, never a DM:
// one thread per player (made once even when notices arrive together), the
// player added to it, reused after a restart, and replaced once when Discord
// refuses it. Doubles only: no bot bootstrap, Discord or network.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\World\Notices;
use Civ13\World\NoticeThreads;
use Discord\Builders\MessageBuilder;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

function check(bool $ok, string $label): void { if (! $ok) { throw new RuntimeException("FAIL $label"); } }
function settle(PromiseInterface $p): array { $out = ['done' => false]; $p->then(function ($v) use (&$out) { $out = ['done' => true, 'value' => $v]; }, function ($e) use (&$out) { $out = ['done' => true, 'error' => $e]; }); return $out; }

$me = '111111111111111111';
$log = ['create' => [], 'add' => [], 'post' => [], 'save' => []];
$next = 900000000000000001;
$pendingCreate = null;
$refuse = [];
$make = function (?array $saved) use (&$log, &$next, &$pendingCreate, &$refuse) {
    return new NoticeThreads(
        $saved,
        function (string $name) use (&$log, &$next, &$pendingCreate) {
            $log['create'][] = $name;
            if ($pendingCreate !== null) {
                return $pendingCreate->promise();
            }
            return resolve((string) $next++);
        },
        function (string $thread, string $user) use (&$log) { $log['add'][] = [$thread, $user]; return resolve(null); },
        function (string $thread, MessageBuilder $m) use (&$log, &$refuse) {
            if (in_array($thread, $refuse, true)) {
                return reject(new RuntimeException('Unknown Channel'));
            }
            $log['post'][] = $thread;
            return resolve(null);
        },
        function (array $threads) use (&$log) { $log['save'][] = $threads; }
    );
};
$msg = Notices::message(['kind' => 'letter', 'text' => 'A letter waits.', 'land' => 'Gaia'], $me);

// First notice: one private thread, the player added, the notice posted there.
$threads = $make(null);
$r = settle($threads->send($me, $msg));
check(array_key_exists('value', $r) && count($log['create']) === 1 && $log['add'] === [['900000000000000001', $me]] && $log['post'] === ['900000000000000001'], 'the first notice makes a thread, adds the player and posts there');
check(! str_contains($log['create'][0], 'Notices · ') || str_ends_with($log['create'][0], substr($me, -4)), 'the thread name shows only the last digits of the ID');
check(end($log['save']) === [$me => '900000000000000001'], 'the thread is remembered');

// Later notices reuse it; a restart reloads it.
settle($threads->send($me, $msg));
check(count($log['create']) === 1 && count($log['post']) === 2, 'later notices reuse the thread');
$reloaded = $make(end($log['save']));
settle($reloaded->send($me, $msg));
check(count($log['create']) === 1 && count($log['post']) === 3, 'a restart reuses the saved thread');

// Two notices at once make one thread.
$pendingCreate = new Deferred();
$other = '222222222222222222';
$a = $threads->send($other, $msg);
$b = $threads->send($other, $msg);
check(count($log['create']) === 2, 'notices arriving together create one thread');
$pendingCreate->resolve('900000000000000099');
$pendingCreate = null;
check(array_key_exists('value', settle($a)) && array_key_exists('value', settle($b)) && count(array_filter($log['post'], fn ($t) => $t === '900000000000000099')) === 2, 'both notices land in that thread');

// A thread Discord refuses (deleted) is replaced once.
$refuse = ['900000000000000001'];
$before = count($log['create']);
$r = settle($threads->send($me, $msg));
check(array_key_exists('value', $r) && count($log['create']) === $before + 1 && $threads->threads()[$me] !== '900000000000000001' && end($log['post']) === $threads->threads()[$me], 'a refused thread is replaced and the notice posted in the new one');
$refuse = [];

// Failures reject and leave no half-made thread behind.
$failing = new NoticeThreads(null, fn () => reject(new RuntimeException('Missing Permissions')), fn () => resolve(null), fn () => resolve(null), fn () => null);
$r = settle($failing->send($me, $msg));
check(isset($r['error']) && $failing->threads() === [], 'a thread that cannot be made rejects the notice');
$r = settle($failing->send('12', $msg));
check(isset($r['error']) && $r['error'] instanceof InvalidArgumentException, 'a bad user ID is refused');
check((new NoticeThreads(['x' => 'y', $me => '12', $other => '900000000000000005'], fn () => null, fn () => null, fn () => null, fn () => null))->threads() === [$other => '900000000000000005'], 'saved junk is dropped');

// Without the channel configured there is no sender, so no DM fallback.
$civ = (new ReflectionClass(\Civ13\Civ13::class))->newInstanceWithoutConstructor();
$civ->channel_ids = [];
check(NoticeThreads::forBot($civ) === null, 'no #pers-mail channel means no sender');
$source = file_get_contents(__DIR__.'/../../src/Civ13/World/Notices.php');
check(! str_contains($source, 'sendMessage') && ! str_contains($source, 'users->fetch'), 'notices never open a DM');

echo "PASS notice threads: private thread per player, reused, replaced, never a DM\n";
