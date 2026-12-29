<?php
declare(strict_types=1);
// Admin help ticket thread contracts. No bootstrap, .env, sockets or Discord client:
// every Discord and game effect is a recorded closure that resolves on demand.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13', true);

use Civ13\HttpServiceManager;
use Civ13\Tickets;
use React\Promise\Deferred;

use function React\Promise\resolve;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { if (! (error_reporting() & $severity)) { return true; } throw new ErrorException($message, 0, $severity, $file, $line); }, E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
$checks = 0;
function check(bool $ok, string $why): void { global $checks; ++$checks; if (!$ok) { throw new RuntimeException($why); } }

$notices = []; $clock = 1000;
$opens = []; $posts = []; $cards = []; $members = []; $closed = []; $pms = []; $staff = []; $closes = [];
$linked = ['alice' => '100000000000000001'];
$tickets = new Tickets(
    openThread: static function (string $kind, string $name) use (&$opens) { $d = new Deferred(); $opens[] = [$kind, $name, $d]; return $d->promise(); },
    post: static function (string $thread, string $text) use (&$posts) { $posts[] = [$thread, $text]; return resolve(null); },
    postCard: static function (string $thread, string $handle, string $kind) use (&$cards) { $cards[] = [$thread, $handle, $kind]; return resolve(null); },
    addMember: static function (string $thread, string $user) use (&$members) { $members[] = [$thread, $user]; return resolve(null); },
    setClosed: static function (string $thread, bool $c) use (&$closed) { $closed[] = [$thread, $c]; return resolve(null); },
    discordOf: static function (string $ckey) use (&$linked): ?string { return $linked[$ckey] ?? null; },
    toPlayer: static function (string $server, string $ckey, string $sender, string $text) use (&$pms): bool { $pms[] = [$server, $ckey, $sender, $text]; return true; },
    toStaff: static function (string $server, string $sender, string $text) use (&$staff): bool { $staff[] = [$server, $sender, $text]; return true; },
    closeInGame: static function (string $server, string $closer, string $ckey, string $how, string $id) use (&$closes): bool { $closes[] = [$server, $closer, $ckey, $how, $id]; return true; },
    notify: static function (string $user, string $text) use (&$notices) { $notices[] = [$user, $text]; return resolve(null); },
    now: static function () use (&$clock): int { return $clock; },
);
$ev = static fn (array $over): array => Tickets::parse($over + ['event' => 'open', 'id' => '42-1', 'kind' => 'ahelp', 'ckey' => 'alice', 'key' => 'Alice', 'author' => 'Alice', 'from_staff' => '0', 'message' => 'help', 'region' => 'Gaia']);

// Parsing.
check(Tickets::parse(null) === null, 'null rejected');
check(Tickets::parse(['event' => 'explode', 'id' => '1', 'kind' => 'ahelp', 'ckey' => 'a']) === null, 'unknown event rejected');
check(Tickets::parse(['event' => 'open', 'id' => '1', 'kind' => 'ahelp', 'ckey' => 'Bad Ckey']) === null, 'non-ckey rejected');
$e = $ev(['message' => '<b>hi</b> @everyone']);
check($e !== null && $e['message'] === "hi @\u{200B}everyone", 'tags stripped, mass mention defused');

// Open: one thread, card, linked player added, queued line flushed after the card.
$tickets->event('tdm', $ev([]));
check(count($opens) === 1 && $opens[0][0] === 'ahelp' && $opens[0][1] === '#42-1 Alice (Gaia)', 'thread opened with the ticket name');
$tickets->event('tdm', $ev(['event' => 'message', 'message' => 'still stuck']));
check(count($opens) === 1 && $posts === [], 'lines wait while the thread is being made');
$opens[0][2]->resolve('700000000000000001');
check($cards === [['700000000000000001', 'tdm:42-1', 'ahelp']], 'card posted first');
check(array_column($posts, 1) === ['**Alice:** help', '**Alice:** still stuck'], 'queued lines flushed in order');
check($members === [['700000000000000001', '100000000000000001']], 'linked player added to their own thread');
check($tickets->handleOf('700000000000000001') === 'tdm:42-1', 'thread maps back to the ticket');

// Staff reply from Discord goes to the player; the player's own reply goes to staff; others are ignored.
check($tickets->fromDiscord('700000000000000001', '5', 'Mod', true, 'what happened?') === 'staff', 'staff reply accepted');
check($pms === [['tdm', 'alice', 'Mod', 'what happened?']], 'staff reply sent as an admin PM');
check($notices === [['100000000000000001', 'An admin replied to your admin help #42-1. Read and answer it in <#700000000000000001> or in game.']], 'linked player told by DM, without the reply text');
$tickets->fromDiscord('700000000000000001', '5', 'Mod', true, 'and then?');
check(count($notices) === 1, 'a second reply within five minutes sends no second DM');
check($tickets->fromDiscord('700000000000000001', '100000000000000001', 'Alice', false, 'I fell') === 'player', 'linked player reply accepted');
check($staff[0][0] === 'tdm' && str_contains($staff[0][1], '#42-1') && $staff[0][2] === 'I fell', 'player reply sent to staff in game');
check($tickets->fromDiscord('700000000000000001', '999', 'Eve', false, 'hi') === null, 'a stranger cannot write');
check($tickets->fromDiscord('123', '5', 'Mod', true, 'x') === null, 'other threads ignored');

// Staff reply from game shows the shield.
$tickets->event('tdm', $ev(['event' => 'message', 'author' => 'Mod', 'from_staff' => '1', 'message' => 'on it']));
check(end($posts)[1] === '🛡️ **Mod:** on it', 'staff game line marked');
check(count($notices) === 1, 'staff game line inside the window sends no DM');
$clock += Tickets::NOTICE_EVERY;
$tickets->event('tdm', $ev(['event' => 'message', 'author' => 'Mod', 'from_staff' => '1', 'message' => 'still on it']));
check(count($notices) === 2, 'a staff game line after the window DMs again');
$tickets->event('tdm', $ev(['event' => 'message', 'message' => 'thanks']));
check(count($notices) === 2, 'the player\'s own line sends no DM');

// Buttons.
check($tickets->button('tdm:42-1', 'claim', 'Mod') === 'Claimed.', 'claim');
check($tickets->button('tdm:42-1', 'explode', 'Mod') === null, 'unknown action ignored');
check($tickets->button('tdm:42-1', 'resolved', 'Mod') === 'Resolved.', 'resolve');
check($closes === [['tdm', 'Mod', 'alice', 'resolved', '42-1']], 'game told to close that ticket only');
check(count($notices) === 3 && str_contains(end($notices)[1], 'closed your admin help #42-1'), 'a close is always told');
check(end($closed) === ['700000000000000001', true], 'thread archived and locked');
check($tickets->button('tdm:42-1', 'rejected', 'Mod') === 'Already resolved.', 'second close refused');
check($tickets->button('tdm:nope', 'claim', 'Mod') === null, 'unknown ticket');

// Reopen unlocks the same thread.
$tickets->event('tdm', $ev(['event' => 'reopen', 'message' => 'again']));
check(count($opens) === 1 && end($closed) === ['700000000000000001', false], 'reopen unlocks the same thread');
check($tickets->ticket('tdm:42-1')['state'] === 'open', 'state open again');

// Close from the game (expired) closes the thread once.
$n = count($closed);
$tickets->event('tdm', $ev(['event' => 'expired', 'message' => '']));
check(count($closed) === $n + 1 && $tickets->ticket('tdm:42-1')['state'] === 'expired', 'expired closes the thread');
check(count($notices) === 3, 'an idle expiry sends no DM');

// A message for an unknown ticket (bot restarted) opens a thread with a note; an unknown close does nothing.
$tickets->event('tdm', $ev(['event' => 'resolved', 'id' => '42-9']));
check(count($opens) === 1, 'unknown close ignored');
$tickets->event('tdm', $ev(['event' => 'message', 'id' => '42-2', 'ckey' => 'bob', 'key' => 'Bob', 'kind' => 'mhelp']));
check(count($opens) === 2 && $opens[1][0] === 'mhelp', 'unknown ticket opens a mentor thread');
$opens[1][2]->resolve('700000000000000002');
$botPosts = array_values(array_filter($posts, static fn (array $p): bool => $p[0] === '700000000000000002'));
check(str_contains($botPosts[0][1], 'before the bot last restarted'), 'restart note first');
check(count($members) === 1, 'unlinked player not added');
$tickets->fromDiscord('700000000000000002', '5', 'Mod', true, 'hello bob');
check(count($notices) === 3, 'an unlinked player gets no DM');

// A failed thread forgets the ticket so the next event retries.
$tickets->event('tdm', $ev(['id' => '42-3']));
$opens[2][2]->reject(new RuntimeException('no perms'));
check($tickets->ticket('tdm:42-3') === null, 'failed thread forgotten');
$tickets->event('tdm', $ev(['event' => 'message', 'id' => '42-3']));
check(count($opens) === 4, 'next event retries');

// Thread names stay within Discord's 100 characters.
check(mb_strlen(Tickets::threadName(['id' => '1', 'key' => str_repeat('k', 200), 'region' => 'x'])) === 100, 'name capped');

// The card: Components V2 container, four buttons, ids within 100 characters.
$card = HttpServiceManager::ticketCard('tdm:42-1', 'ahelp');
check($card['flags'] === 1 << 15 && $card['allowed_mentions'] === ['parse' => []], 'CV2 flag, no mentions');
$row = $card['components'][0]['components'][1]['components'];
check(array_column($row, 'custom_id') === ['ticket:claim:tdm:42-1', 'ticket:resolved:tdm:42-1', 'ticket:closed:tdm:42-1', 'ticket:rejected:tdm:42-1'], 'button ids');
check(max(array_map('strlen', array_column($row, 'custom_id'))) <= 100, 'ids fit');

// Ticket attachments: valid HTTPS URL and safe relative path preserved; unsafe URL/traversal dropped.
$attEv = $ev([
    'event' => 'attachment',
    'id' => '42-1',
    'author' => 'Mod',
    'from_staff' => '1',
    'message' => 'Evidence attached',
    'attachments' => [
        ['name' => 'clip.mp4', 'kind' => 'video', 'url' => 'https://cdn.example.com/clip.mp4', 'hash' => str_repeat('a', 64)],
        ['name' => 'manifest.json', 'kind' => 'deathcam', 'path' => 'data/recordings/dcam_1/manifest.json'],
        ['name' => 'bad.png', 'kind' => 'screenshot', 'url' => 'http://insecure.example.com/x.png'],
        ['name' => 'escape.json', 'kind' => 'evidence', 'path' => '../secret.txt'],
    ],
]);
check($attEv !== null && count($attEv['attachments']) === 2, 'only safe attachments accepted');
$tickets->event('tdm', $ev(['event' => 'reopen', 'id' => '42-1', 'message' => 'reopening for evidence']));
$tickets->event('tdm', $attEv);
check(str_contains(end($posts)[1], 'https://cdn.example.com/clip.mp4') && str_contains(end($posts)[1], 'data/recordings/dcam_1/manifest.json'), 'attachment lines posted into thread');

// Mail clip (#mail private thread) parsing and formatting.
check(Tickets::parseMailClip(['discord_id' => 'bad', 'ckey' => 'alice', 'clip_id' => 'dcam_1']) === null, 'invalid discord snowflake rejected');
$mailClip = Tickets::parseMailClip([
    'discord_id' => '100000000000000001',
    'ckey' => 'alice',
    'clip_id' => 'dcam_w_10_1',
    'kind' => 'deathcam',
    'killer_ckey' => 'suspect1',
    'pov' => 'killer',
    'lookback_seconds' => 10,
    'head_hash' => str_repeat('b', 64),
    'viewer_url' => 'https://play.example.com/replay?id=dcam_w_10_1',
    'ping_member' => true,
    'attachments' => [['name' => 'dcam_w_10_1.mp4', 'kind' => 'video', 'url' => 'https://cdn.example.com/dcam.mp4']],
]);
check($mailClip !== null && $mailClip['discord_id'] === '100000000000000001', 'valid mail_clip parsed');
$mailText = Tickets::formatMailClip($mailClip, 'TDM');
check(str_contains($mailText, '<@100000000000000001>') && str_contains($mailText, '**[TDM]**') && str_contains($mailText, 'Server: `TDM`') && str_contains($mailText, 'dcam_w_10_1') && str_contains($mailText, 'https://cdn.example.com/dcam.mp4'), 'mail_clip message pings member with server origin, clip, and attachment');

echo "tickets: {$checks} checks passed\n";
