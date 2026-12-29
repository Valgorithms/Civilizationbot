<?php
declare(strict_types=1);

// Notices go to each player's private thread in #mail-pers, never a DM:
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
check(str_starts_with($log['create'][0], 'Mail · ') && str_ends_with($log['create'][0], substr($me, -4)), 'the thread name uses unified Mail prefix and only the last digits of the ID');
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

// Failures without DM fallback reject and leave no half-made thread behind.
$failing = new NoticeThreads(null, fn () => reject(new RuntimeException('Missing Permissions')), fn () => resolve(null), fn () => resolve(null), fn () => null);
$r = settle($failing->send($me, $msg));
check(isset($r['error']) && $failing->threads() === [], 'a thread that cannot be made rejects the notice without DM fallback');
$r = settle($failing->send('12', $msg));
check(isset($r['error']) && $r['error'] instanceof InvalidArgumentException, 'a bad user ID is refused');
check((new NoticeThreads(['x' => 'y', $me => '12', $other => '900000000000000005'], fn () => null, fn () => null, fn () => null, fn () => null))->threads() === [$other => '900000000000000005'], 'saved junk is dropped');

// Unified #mail channel key resolution: `mail` preferred, legacy `pers_mail` accepted.
check(NoticeThreads::resolveChannelId(['mail' => '1579361638614573066', 'pers_mail' => '1579361638614573099']) === '1579361638614573066', 'mail channel key takes precedence');
check(NoticeThreads::resolveChannelId(['pers_mail' => '1579361638614573099']) === '1579361638614573099', 'legacy pers_mail key still resolves');
check(NoticeThreads::resolveChannelId([]) === null, 'empty channel_ids resolves to null');

// DM fallback when #mail channel fails (if user privacy allows DMs).
$dmLog = [];
$withDmFallback = new NoticeThreads(
    null,
    fn () => reject(new RuntimeException('Missing Permissions')),
    fn () => resolve(null),
    fn () => resolve(null),
    fn () => null,
    null,
    function (string $user, MessageBuilder $m) use (&$dmLog) {
        $dmLog[] = $user;
        return resolve(null);
    }
);
$r = settle($withDmFallback->send($me, $msg));
check(array_key_exists('value', $r) && $dmLog === [$me], 'falls back to DM when #mail fails and user privacy allows DMs');

// DM-only mode when no #mail channel is configured.
$dmOnly = new NoticeThreads(null, null, null, null, null, null, function (string $user, MessageBuilder $m) use (&$dmLog) {
    $dmLog[] = 'dm-only:'.$user;
    return resolve(null);
});
$r = settle($dmOnly->send($me, $msg));
check(array_key_exists('value', $r) && end($dmLog) === 'dm-only:'.$me, 'DM-only mode delivers via DM when #mail is not configured');

// DM privacy rejection (Discord 50007) rejects cleanly.
$dmBlocked = new NoticeThreads(null, null, null, null, null, null, fn () => reject(new RuntimeException('Cannot send messages to this user (50007)')));
$r = settle($dmBlocked->send($me, $msg));
check(isset($r['error']) && str_contains($r['error']->getMessage(), '50007'), 'DM privacy block rejects cleanly');

// Without #mail channel or Discord client, forBot returns null.
$civ = (new ReflectionClass(\Civ13\Civ13::class))->newInstanceWithoutConstructor();
$civ->channel_ids = [];
check(NoticeThreads::forBot($civ) === null, 'no #mail channel and no Discord client means no sender');

echo "PASS notice threads: unified #mail private thread per player, reused, replaced, and DM fallback\n";
