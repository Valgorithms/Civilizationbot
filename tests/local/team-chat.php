<?php
declare(strict_types=1);
// Team OOC through the team voice lobbies. No bootstrap, .env, sockets or Discord client:
// every Discord effect is a recorded closure that resolves on demand.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13', true);

use Civ13\TeamChat;
use Civ13\VoiceLobbies;
use React\Promise\Deferred;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { if (! (error_reporting() & $severity)) { return true; } throw new ErrorException($message, 0, $severity, $file, $line); }, E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
$checks = 0;
function check(bool $ok, string $why): void { global $checks; ++$checks; if (!$ok) { throw new RuntimeException($why); } }
function idToken(string $sub): string { $b = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '='); return $b('{"alg":"none"}').'.'.$b(json_encode(['sub' => $sub])).'.sig'; }

$now = 1000;
$mints = []; $creates = []; $updates = [];
$voice = new VoiceLobbies(
    mint: static function (string $ckey) use (&$mints) { $d = new Deferred(); $mints[$ckey] = $d; return $d->promise(); },
    createLobby: static function (array $metadata) use (&$creates) { $d = new Deferred(); $creates[] = [$metadata, $d]; return $d->promise(); },
    updateMembers: static function (string $lobby, array $members) use (&$updates) { $d = new Deferred(); $updates[] = [$lobby, $members, $d]; return $d->promise(); },
    applicationId: '1562126764849897544',
    clock: static function () use (&$now): int { return $now; },
);
$sent = []; $toGame = []; $notices = [];
$chat = new TeamChat(
    voice: static fn () => $voice,
    sendAs: static function (string $token, string $lobby, string $text, array $metadata) use (&$sent) { $d = new Deferred(); $sent[] = [$token, $lobby, $text, $metadata, $d]; return $d->promise(); },
    toGame: static function (string $server, string $ckey, string $team, string $text) use (&$toGame): bool { $toGame[] = [$server, $ckey, $team, $text]; return true; },
    clock: static function () use (&$now): int { return $now; },
    notice: static function (string $server, string $ckey, string $team, string $text) use (&$notices): bool { $notices[] = [$server, $ckey, $team, $text]; return true; },
);
$keyA = str_repeat('a', 40); $keyB = str_repeat('b', 40);
$roster = ['alice' => ['key' => $keyA, 'team' => 'GERMAN'], 'bob' => ['key' => $keyB, 'team' => 'SOVIET']];

// Nothing goes to Discord before the lobby and membership exist.
$voice->roster('tdm', $roster);
check($chat->send('tdm', 'alice', 'GERMAN', 'hello') === 'game', 'no lobby yet: the line stays in game');
$mints['alice']->resolve(['access_token' => 'tok-alice', 'expires_in' => 604800, 'id_token' => idToken('100000000000000001')]);
$mints['bob']->resolve(['access_token' => 'tok-bob', 'expires_in' => 604800, 'id_token' => idToken('100000000000000002')]);
foreach ($creates as $i => [$meta, $d]) { $d->resolve('9000000000000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)); }
$lobbyOf = [];
foreach ($creates as $i => [$meta]) { $lobbyOf[($meta['civ13_kind'] === 'team' ? 'team:'.$meta['civ13_team'] : 'region')] = '9000000000000000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT); }
check(isset($lobbyOf['team:GERMAN'], $lobbyOf['team:SOVIET']), 'both team lobbies exist');
check($chat->send('tdm', 'alice', 'GERMAN', 'hello') === 'game', 'not a confirmed member yet: stays in game');
foreach ($updates as [, , $d]) { $d->resolve(null); }

// A member's line goes to their own team lobby with their own token.
check($chat->send('tdm', 'alice', 'GERMAN', '  push left  ') === 'queued', 'a member line is queued for the lobby');
check($sent[0][0] === 'tok-alice' && $sent[0][1] === $lobbyOf['team:GERMAN'] && $sent[0][2] === 'push left' && $sent[0][3] === ['civ13_origin' => 'game'], 'sent as alice to the German lobby');
check($chat->send('tdm', 'alice', 'SOVIET', 'spy') === 'game', 'never into another team\'s lobby');
check($chat->send('tdm', 'bob', 'GERMAN', 'spy') === 'game', 'bob is not on that team');
check($chat->send('other', 'alice', 'GERMAN', 'x') === 'game', 'another server has no such roster');
check($chat->send('tdm', 'Bad Ckey', 'GERMAN', 'x') === 'game' && $chat->send('tdm', 'alice', 'GERMAN', '   ') === 'game', 'bad input stays in game');

// Inbound: launcher lines reach the game, echoes and strangers don't.
$sent[0][4]->resolve('800000000000000001');
$event = static fn (string $id, string $lobby, string $author, string $text, array $metadata = []) => ['type' => 'LOBBY_MESSAGE_CREATE', 'data' => ['id' => $id, 'lobby_id' => $lobby, 'content' => $text, 'author' => ['id' => $author], 'metadata' => $metadata]];
check($chat->inbound($event('800000000000000001', $lobbyOf['team:GERMAN'], '100000000000000001', 'push left')) === null, 'our own send is not echoed back');
check($chat->inbound($event('800000000000000009', $lobbyOf['team:GERMAN'], '100000000000000001', 'x', ['civ13_origin' => 'game'])) === null, 'game-origin lines are ignored');
check($chat->inbound($event('800000000000000002', $lobbyOf['team:GERMAN'], '100000000000000001', "on my way:::now\nok")) === 'GERMAN', 'a launcher line goes to the game');
check($toGame[0] === ['tdm', 'alice', 'GERMAN', 'on my way: now ok'], 'record separators are flattened');
check($chat->remaining() === TeamChat::LIMIT - 2, 'a launcher player\'s line counts against the shared budget');
check($chat->inbound($event('800000000000000002', $lobbyOf['team:GERMAN'], '100000000000000001', "on my way:::now\nok")) === null && count($toGame) === 1, 'a redelivered event reaches the game once');
check($chat->remaining() === TeamChat::LIMIT - 2, 'and is counted once');
check($chat->inbound($event('800000000000000003', $lobbyOf['team:GERMAN'], '100000000000000002', 'hi')) === null, 'bob is not on the German team');
check($chat->inbound($event('800000000000000004', $lobbyOf['region'], '100000000000000001', 'hi')) === null, 'region lobby lines are not team chat');
check($chat->inbound(['type' => 'PING']) === null && $chat->inbound(null) === null, 'other events are ignored');
check($chat->remaining() === TeamChat::LIMIT - 2, 'echoes, strangers and region lines are not counted here');

// Leaving the team stops both directions at once, before the lobby removal.
$voice->roster('tdm', ['bob' => $roster['bob']]);
check($chat->send('tdm', 'alice', 'GERMAN', 'still here?') === 'game', 'a player who left the roster cannot send');
check($chat->inbound($event('800000000000000005', $lobbyOf['team:GERMAN'], '100000000000000001', 'hi')) === null, 'or write back');

// A departed player still in the lobby (grace period, removal not confirmed) holds team
// lines in game, so they never read lines meant for the team they left.
$keyC = str_repeat('c', 40);
$settle = static function () use (&$updates): void { foreach ($updates as $i => [, , $d]) { unset($updates[$i]); $d->resolve(null); } };
$settle();
$voice->roster('tdm', ['bob' => $roster['bob'], 'carol' => ['key' => $keyC, 'team' => 'GERMAN']]);
$mints['carol']->resolve(['access_token' => 'tok-carol', 'expires_in' => 604800, 'id_token' => idToken('100000000000000003')]);
$settle();
check($chat->send('tdm', 'carol', 'GERMAN', 'anyone?') === 'game', 'alice is still in the German lobby: carol\'s line stays in game');
$now += VoiceLobbies::REMOVE_GRACE + 1;
$voice->roster('tdm', ['bob' => $roster['bob'], 'carol' => ['key' => $keyC, 'team' => 'GERMAN']]);
check($chat->send('tdm', 'carol', 'GERMAN', 'anyone?') === 'game', 'removal not confirmed yet: still in game');
$settle();
check($chat->send('tdm', 'carol', 'GERMAN', 'anyone?') === 'queued', 'once Discord confirms the removal carol\'s line goes out');

// Budget.
$voice->roster('tdm', $roster);
$settle();
$before = count($sent);
for ($i = 0; $i < TeamChat::LIMIT + 5; ++$i) { $chat->send('tdm', 'bob', 'SOVIET', "line {$i}"); }
check(count($sent) - $before === TeamChat::LIMIT - 3, 'the window budget stops sending (two sends and one launcher line spent above)');
check($chat->remaining() === 0, 'none left');
check($notices === [['tdm', 'bob', 'SOVIET', TeamChat::NOTICE]], 'the team is told once that team lines are held back');
$voice->roster('tdm', $roster + ['carol' => ['key' => $keyC, 'team' => 'GERMAN']]); $settle();
check($chat->send('tdm', 'alice', 'GERMAN', 'x') === 'game' && count($notices) === 2 && $notices[1][2] === 'GERMAN', 'each team gets its own notice');
$now += TeamChat::NOTICE_INTERVAL - 1;
$chat->send('tdm', 'bob', 'SOVIET', 'again');
check(count($notices) === 2, 'no second notice within the interval');
$now += 1;
$chat->send('tdm', 'bob', 'SOVIET', 'again');
check(count($notices) === 3 && $notices[2][2] === 'SOVIET', 'one more after the interval while still held back');
$chat->send('tdm', 'alice', 'SOVIET', 'not on that team');
check(count($notices) === 3, 'a line that could not go out anyway sends no notice');
$now += TeamChat::WINDOW + 1;
check($chat->remaining() === TeamChat::LIMIT, 'the window resets');

echo "team chat contracts: {$checks} checks passed\n";
