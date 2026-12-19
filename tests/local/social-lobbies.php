<?php
declare(strict_types=1);
// Social SDK lobby chat contracts: budget, fake caps, fallback to the channel relay, inbound
// lines. No bootstrap, .env, sockets or Discord client; every effect is a recorded closure.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13', true);

use Civ13\SocialLobbies;
use React\Promise\Deferred;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { if (! (error_reporting() & $severity)) { return true; } throw new ErrorException($message, 0, $severity, $file, $line); }, E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
$checks = 0;
function check(bool $ok, string $why): void { global $checks; ++$checks; if (!$ok) { throw new RuntimeException($why); } }
function idToken(string $sub): string { $b = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '='); return $b('{"alg":"none"}').'.'.$b(json_encode(['sub' => $sub])).'.sig'; }

function make(array $channels, int $limit = 100, int $reserve = 10): array
{
    $s = (object) ['now' => 1000, 'mints' => [], 'creates' => [], 'adds' => [], 'sends' => [], 'game' => [], 'timers' => []];
    $lobbies = new SocialLobbies(
        channels: $channels,
        mint: static function (string $ckey) use ($s) { $d = new Deferred(); $s->mints[] = [$ckey, $d]; return $d->promise(); },
        createLobby: static function (array $m) use ($s) { $d = new Deferred(); $s->creates[] = [$m, $d]; return $d->promise(); },
        addMembers: static function (string $lobby, array $ids) use ($s) { $d = new Deferred(); $s->adds[] = [$lobby, $ids, $d]; return $d->promise(); },
        sendAs: static function (string $token, string $lobby, string $text, array $meta) use ($s) { $d = new Deferred(); $s->sends[] = [$token, $lobby, $text, $meta, $d]; return $d->promise(); },
        toGame: static function (string $channel, string $author, string $text) use ($s): bool { $s->game[] = [$channel, $author, $text]; return true; },
        later: static function (float $sec, Closure $fn) use ($s) { $s->timers[] = $fn; return null; },
        clock: static fn (): int => $s->now,
        limit: $limit,
        reserve: $reserve,
    );

    return [$lobbies, $s];
}
$relayed = [];
$relay = static function (string $line) use (&$relayed): Closure { return static function () use (&$relayed, $line) { $relayed[] = $line; }; };
$mintOk = static fn (string $sub): array => ['access_token' => 'tok-'.$sub, 'expires_in' => 604800, 'id_token' => idToken($sub)];

// A channel that is not enabled uses the relay only.
[$l, $s] = make(['tdm:ooc' => ['linked' => true]]);
check($l->send('tdm:lobby', 'alice', 'hi', $relay('a')) === 'relay' && $relayed === ['a'], 'disabled channel relays');
check($s->mints === [], 'no account minted for a disabled channel');

// Linked channel: lobby made, player minted and added, line sent as the player, no relay.
$relayed = [];
check($l->send('tdm:ooc', 'alice', 'hello', $relay('b')) === 'lobby', 'linked channel goes to the lobby');
check(count($s->mints) === 1 && count($s->creates) === 1, 'mint and lobby start together');
$s->mints[0][1]->resolve($mintOk("100000000000000001")); 
check(count($s->creates) === 1 && $s->creates[0][0] === ['civ13_chat' => 'tdm:ooc'], 'lobby created once, with metadata');
$s->creates[0][1]->resolve("900000000000000001");
check(count($s->adds) === 1 && $s->adds[0][1] === ['100000000000000001'], 'player added');
$s->adds[0][2]->resolve(null);
check(count($s->sends) === 1 && $s->sends[0][0] === 'tok-100000000000000001' && $s->sends[0][2] === 'hello', 'sent as the player');
check($s->sends[0][3] === [SocialLobbies::ORIGIN => 'game'], 'marked as from the game');
$s->sends[0][4]->resolve('800000000000000001');
($s->timers[0])();
check($relayed === [] && !$l->inFallback('tdm:ooc'), 'a timer after success does nothing');

// Second line from the same player: one send, no new mint, add or create.
$l->send('tdm:ooc', 'alice', 'again', $relay('c'));
check(count($s->sends) === 2 && count($s->mints) === 1 && count($s->adds) === 1 && count($s->creates) === 1, 'reuses everything');

// The send times out (DiscordPHP queues a capped call): fallback, line relayed once.
($s->timers[1])();
check($relayed === ['c'] && $l->inFallback('tdm:ooc'), 'timeout relays and falls back');
$s->sends[1][4]->resolve('800000000000000002');
check($relayed === ['c'], 'late success does not relay again');
check($l->send('tdm:ooc', 'alice', 'during', $relay('d')) === 'relay' && count($s->sends) === 2, 'fallback skips the lobby');
check($relayed === ['c', 'd'], 'fallback line relayed');

// After the window the channel returns to the lobby; fallback lines are not replayed.
$s->now += SocialLobbies::WINDOW + 1;
check(!$l->inFallback('tdm:ooc'), 'fallback ends after the window');
$l->send('tdm:ooc', 'alice', 'back', $relay('e'));
check(count($s->sends) === 3 && $s->sends[2][2] === 'back', 'only the new line goes to the lobby');

// A refused send (rejection) also falls back and relays.
$s->sends[2][4]->reject(new RuntimeException('429'));
check(end($relayed) === 'e' && $l->inFallback('tdm:ooc'), 'rejection relays and falls back');

// Budget: stops at the reserve before Discord's cap.
$relayed = [];
[$l, $s] = make(['tdm:ooc' => ['linked' => true]], 5, 2);
$l->send('tdm:ooc', 'bob', 'one', $relay('1'));
$s->mints[0][1]->resolve($mintOk('100000000000000002'));
$s->creates[0][1]->resolve('900000000000000002');
$s->adds[0][2]->resolve(null);
check($l->remaining('messages') === 2, 'one message spent of 3 usable');
$l->send('tdm:ooc', 'bob', 'two', $relay('2'));
$l->send('tdm:ooc', 'bob', 'three', $relay('3'));
check(count($s->sends) === 3 && $l->remaining('messages') === 0, 'budget used to the reserve');
check($l->send('tdm:ooc', 'bob', 'four', $relay('4')) === 'relay' && count($s->sends) === 3 && $relayed === ['4'], 'no budget: relay, no Discord call');

// Unlinked channel: relays every line at once and also posts to the lobby; a failure never relays twice.
$relayed = [];
[$l, $s] = make(['tdm:lobby' => []]);
check($l->send('tdm:lobby', 'carol', 'hey', $relay('x')) === 'both' && $relayed === ['x'], 'unlinked relays immediately');
$s->mints[0][1]->reject(new RuntimeException('530010 merged'));
$s->creates[0][1]->resolve('900000000000000003');
check($relayed === ['x'] && $s->adds === [] && $s->sends === [], 'merged account: no member or send, no double relay');

// Waiting lines while the lobby is being made go out in order; a failed create relays them.
$relayed = [];
[$l, $s] = make(['tdm:ooc' => ['linked' => true]]);
$l->send('tdm:ooc', 'dave', 'a1', $relay('a1'));
$l->send('tdm:ooc', 'dave', 'a2', $relay('a2'));
check(count($s->mints) === 1, 'minted once while minting');
$s->mints[0][1]->resolve($mintOk('100000000000000004'));
$s->creates[0][1]->reject(new RuntimeException('no access'));
check($relayed === ['a1', 'a2'] && $l->inFallback('tdm:ooc'), 'failed create relays in order');

// Members coalesce: two new players share one member update.
[$l, $s] = make(['tdm:ooc' => ['linked' => true]]);
$l->send('tdm:ooc', 'erin', 'e', $relay('e'));
$l->send('tdm:ooc', 'finn', 'f', $relay('f'));
$s->mints[0][1]->resolve($mintOk('100000000000000005'));
$s->mints[1][1]->resolve($mintOk('100000000000000006'));
$s->creates[0][1]->resolve('900000000000000005');
check(count($s->adds) === 1 && $s->adds[0][1] === ['100000000000000005', '100000000000000006'], 'one bulk member update');
$s->adds[0][2]->resolve(null);
check(count($s->sends) === 2, 'both lines sent after joining');

// Inbound: lines from outside the game reach it; our own and unknown lobbies do not.
$s->sends[0][4]->resolve('700000000000000001');
check($l->inbound(['type' => 'LOBBY_MESSAGE_CREATE', 'data' => ['id' => '700000000000000002', 'lobby_id' => '900000000000000005', 'content' => 'from launcher', 'author' => ['username' => 'gina', 'global_name' => 'Gina']]]) === 'tdm:ooc', 'outside line delivered');
check($s->game === [['tdm:ooc', 'Gina', 'from launcher']], 'delivered with the author name');
check($l->inbound(['type' => 'LOBBY_MESSAGE_CREATE', 'data' => ['id' => '700000000000000001', 'lobby_id' => '900000000000000005', 'content' => 'e']]) === null, 'own sent ID ignored');
check($l->inbound(['type' => 'LOBBY_MESSAGE_CREATE', 'data' => ['id' => '7', 'lobby_id' => '900000000000000005', 'content' => 'f', 'metadata' => [SocialLobbies::ORIGIN => 'game']]]) === null, 'game metadata ignored');
check($l->inbound(['type' => 'LOBBY_MESSAGE_CREATE', 'data' => ['id' => '8', 'lobby_id' => '1', 'content' => 'x']]) === null, 'unknown lobby ignored');
check($l->inbound(['type' => 'LOBBY_MESSAGE_DELETE', 'data' => []]) === null, 'other events ignored');
check(count($s->game) === 1, 'only one line reached the game');

// Webhook event signatures (Ed25519 over timestamp.body).
$pair = sodium_crypto_sign_keypair(); $pk = bin2hex(sodium_crypto_sign_publickey($pair)); $body = "{\"type\":0}";
$sig = bin2hex(sodium_crypto_sign_detached("1700000000".$body, sodium_crypto_sign_secretkey($pair)));
check(Civ13\HttpServiceManager::validDiscordSignature($pk, $sig, "1700000000", $body), "valid signature accepted");
check(!Civ13\HttpServiceManager::validDiscordSignature($pk, $sig, "1700000001", $body), "changed timestamp rejected");
check(!Civ13\HttpServiceManager::validDiscordSignature($pk, $sig, "1700000000", $body." "), "changed body rejected");
check(!Civ13\HttpServiceManager::validDiscordSignature($pk, "zz", "1700000000", $body), "malformed signature rejected");

echo "social lobby contracts: {$checks} checks passed\n";
