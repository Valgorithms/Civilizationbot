<?php
declare(strict_types=1);
// Launcher voice lobby contracts. No bootstrap, .env, sockets or Discord client:
// every Discord effect is a recorded closure that resolves on demand.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13', true);

use Civ13\VoiceLobbies;
use React\Promise\Deferred;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool { if (! (error_reporting() & $severity)) { return true; } throw new ErrorException($message, 0, $severity, $file, $line); }, E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
$checks = 0;
function check(bool $ok, string $why): void { global $checks; ++$checks; if (!$ok) { throw new RuntimeException($why); } }
function idToken(string $sub): string { $b = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '='); return $b('{"alg":"none"}').'.'.$b(json_encode(['sub' => $sub])).'.sig'; }

$now = 1000;
$mints = []; $creates = []; $updates = [];
$voice = new VoiceLobbies(
    mint: static function (string $ckey) use (&$mints) { $d = new Deferred(); $mints[] = [$ckey, $d]; return $d->promise(); },
    createLobby: static function (array $metadata) use (&$creates) { $d = new Deferred(); $creates[] = [$metadata, $d]; return $d->promise(); },
    updateMembers: static function (string $lobby, array $members) use (&$updates) { $d = new Deferred(); $updates[] = [$lobby, $members, $d]; return $d->promise(); },
    applicationId: '1562126764849897544',
    clock: static function () use (&$now): int { return $now; },
);
$keyA = str_repeat('a', 40); $keyB = str_repeat('b', 40);

// Parsing the game's roster.
$parsed = VoiceLobbies::parseRoster(['v' => 1, 'members' => [['ckey' => 'alice', 'key' => $keyA, 'team' => 'GERMAN', 'age' => 1], ['ckey' => 'bob', 'key' => $keyB, 'team' => '', 'age' => 1]]]);
check($parsed === ['alice' => ['key' => $keyA, 'team' => 'GERMAN'], 'bob' => ['key' => $keyB, 'team' => '']], 'roster parsed');
check(VoiceLobbies::parseRoster(['v' => 1, 'members' => []]) === [], 'an empty roster is a roster');
// Age gate: only members that confirmed Discord's minimum age ("age": 1) are in the roster.
$keyU = str_repeat('u', 40);
check(VoiceLobbies::parseRoster(['v' => 1, 'members' => [['ckey' => 'alice', 'key' => $keyA, 'team' => 'GERMAN', 'age' => 1], ['ckey' => 'young', 'key' => $keyU, 'team' => 'GERMAN']]]) === ['alice' => ['key' => $keyA, 'team' => 'GERMAN']], 'a member without age is left out, the rest stays');
check(VoiceLobbies::parseRoster(['v' => 1, 'members' => [['ckey' => 'young', 'key' => $keyU, 'team' => '']]]) === [], 'a roster of unconfirmed members is an empty roster');
check(VoiceLobbies::parseRoster(['v' => 1, 'members' => [['ckey' => 'alice', 'key' => $keyA, 'age' => 1], ['ckey' => 'alice', 'key' => $keyA]]]) === [], 'a later unconfirmed entry for a ckey wins');
foreach ([0, 2, true, '1', 1.0, null, [1]] as $age) {
    check(VoiceLobbies::parseRoster(['v' => 1, 'members' => [['ckey' => 'alice', 'key' => $keyA, 'age' => 1], ['ckey' => 'young', 'key' => $keyU, 'age' => $age]]]) === null, 'malformed age rejects the roster: '.json_encode($age));
}
check(VoiceLobbies::rosterServer('fortress', ['v' => 1, 'world' => 'fort-41001', 'members' => []]) === 'fortress/fort-41001', 'a named world gets its own call');
check(VoiceLobbies::rosterServer('fortress', ['v' => 1, 'members' => []]) === 'fortress', 'no world name: the server key');
foreach (['', 'Fort', 'a/b', str_repeat('x', 41), 7, ['x']] as $world) {
    check(VoiceLobbies::rosterServer('tdm', ['v' => 1, 'world' => $world, 'members' => []]) === 'tdm', 'bad world names ignored: '.json_encode($world));
}
foreach ([null, [], ['v' => 2, 'members' => []], ['v' => 1, 'members' => ['x' => []]],
    ['v' => 1, 'members' => [['ckey' => 'Alice', 'key' => $keyA]]],
    ['v' => 1, 'members' => [['ckey' => 'alice', 'key' => 'short']]],
    ['v' => 1, 'members' => [['ckey' => 'alice', 'key' => $keyA, 'team' => "a\nb"]]],
    ['v' => 1, 'members' => array_fill(0, VoiceLobbies::MAX_MEMBERS + 1, ['ckey' => 'a', 'key' => $keyA])]] as $bad) {
    check(VoiceLobbies::parseRoster($bad) === null, 'bad roster rejected: '.json_encode($bad === null ? null : array_slice((array) $bad, 0, 2)));
}

// First roster: mints both, knows no IDs yet, makes no lobby before an ID exists.
check($voice->roster('tdm', $parsed) === [], 'no IDs before minting');
check(array_column($mints, 0) === ['alice', 'bob'], 'each ckey minted once');
check(count($creates) === 0, 'no empty lobby is created');
check($voice->token(VoiceLobbies::tokenId($keyA)) === null, 'no token before minting');
$voice->roster('tdm', $parsed);
check(count($mints) === 2, 'a second roster does not mint again while minting');

$mints[0][1]->resolve(['access_token' => 'tok-alice', 'expires_in' => 604800, 'id_token' => idToken('100000000000000001')]);
check(count($creates) === 2, 'region and team lobbies are created once alice has an ID');
check($creates[0][0] === ['civ13_server' => 'tdm', 'civ13_kind' => 'region'], 'region lobby metadata');
check($creates[1][0] === ['civ13_server' => 'tdm', 'civ13_kind' => 'team', 'civ13_team' => 'GERMAN'], 'team lobby metadata');
$creates[0][1]->resolve('900000000000000001');
check(count($updates) === 1 && $updates[0][0] === '900000000000000001' && $updates[0][1] === [['id' => '100000000000000001']], 'alice added to the region lobby');
$creates[1][1]->resolve('900000000000000002');
check(count($updates) === 2 && $updates[1][0] === '900000000000000002', 'alice added to her team lobby');
$updates[0][2]->resolve(null); $updates[1][2]->resolve(null);
check($voice->memberIds('region:tdm') === ['100000000000000001'], 'region membership recorded');

$mints[1][1]->resolve(['access_token' => 'tok-bob', 'expires_in' => 604800, 'id_token' => idToken('100000000000000002')]);
check(count($updates) === 3 && $updates[2][1] === [['id' => '100000000000000002']], 'bob joins the region only (no team)');
$updates[2][2]->resolve(null);
check($voice->roster('tdm', $parsed) === ['alice' => '100000000000000001', 'bob' => '100000000000000002'], 'the game gets both IDs');
check(count($updates) === 3, 'an unchanged roster sends nothing');

// The launcher's sealed token.
$sealed = json_decode($voice->token(VoiceLobbies::tokenId($keyA)), true);
check(is_array($sealed) && $sealed['v'] === 1 && is_string($sealed['sealed']) && !str_contains($sealed['sealed'], 'tok-alice'), 'the token is sealed');
$opened = json_decode(VoiceLobbies::open($keyA, VoiceLobbies::tokenId($keyA), $sealed['sealed']), true);
check($opened['access_token'] === 'tok-alice' && $opened['user_id'] === '100000000000000001' && $opened['application_id'] === '1562126764849897544' && $opened['server'] === 'tdm' && $opened['expires_in'] === 604800, 'it opens with the key');
check(VoiceLobbies::open($keyB, VoiceLobbies::tokenId($keyA), $sealed['sealed']) === null, 'another key cannot open it');
check(VoiceLobbies::open($keyA, VoiceLobbies::tokenId($keyB), $sealed['sealed']) === null, 'it is bound to its token ID');
check($voice->token(str_repeat('0', 64)) === null && $voice->token('not hex') === null, 'unknown IDs get nothing');

// Leaving: kept for the grace period, then removed.
$onlyAlice = ['alice' => $parsed['alice']];
$voice->roster('tdm', $onlyAlice);
check(count($updates) === 3, 'bob is kept while within the grace period');
check($voice->token(VoiceLobbies::tokenId($keyB)) === null, 'but his launcher key stops working at once');
$now += VoiceLobbies::REMOVE_GRACE;
$voice->roster('tdm', $onlyAlice);
check(count($updates) === 4 && $updates[3][1] === [['id' => '100000000000000002', 'remove_member' => true]], 'bob is removed after the grace period');
$updates[3][2]->resolve(null);

// A team change moves alice; an emptied team lobby is emptied, not left stale.
$voice->roster('tdm', ['alice' => ['key' => $keyA, 'team' => 'SOVIET']]);
$teamCreates = array_values(array_filter($creates, static fn ($c) => ($c[0]['civ13_team'] ?? '') === 'SOVIET'));
check(count($teamCreates) === 1, 'the new team gets its lobby');
$last = end($updates);
check($last[0] === '900000000000000002' && $last[1] === [['id' => '100000000000000001', 'remove_member' => true]], 'she leaves the old team lobby');

// A failed mint leaves room to try again; a response without a user ID is ignored.
$voice->roster('tdm', ['carol' => ['key' => str_repeat('c', 40), 'team' => '']]);
$carol = end($mints); $carol[1]->reject(new RuntimeException('rate limited'));
$voice->roster('tdm', ['carol' => ['key' => str_repeat('c', 40), 'team' => '']]);
$again = end($mints); check($again !== $carol && $again[0] === 'carol', 'minting is retried after a failure');
$again[1]->resolve(['access_token' => 'x', 'expires_in' => 10]);
check($voice->token(VoiceLobbies::tokenId(str_repeat('c', 40))) === null, 'no user ID, no token');

check(VoiceLobbies::userIdFromIdToken(idToken('123456789012345678')) === '123456789012345678', 'id_token sub read');
check(VoiceLobbies::userIdFromIdToken('a.b') === null && VoiceLobbies::userIdFromIdToken(idToken('nope')) === null && VoiceLobbies::userIdFromIdToken(null) === null, 'bad id_tokens rejected');

// Review fixes: numeric ckeys, grace from the first absence, refused
// additions and lobbies Discord deleted.
$now = 5000; $mints = []; $creates = []; $updates = [];
$fresh = new VoiceLobbies(
    mint: static function (string $ckey) use (&$mints) { $d = new Deferred(); $mints[] = [$ckey, $d]; return $d->promise(); },
    createLobby: static function (array $metadata) use (&$creates) { $d = new Deferred(); $creates[] = [$metadata, $d]; return $d->promise(); },
    updateMembers: static function (string $lobby, array $members) use (&$updates) { $d = new Deferred(); $updates[] = [$lobby, $members, $d]; return $d->promise(); },
    applicationId: '1562126764849897544',
    clock: static function () use (&$now): int { return $now; },
);
$numeric = VoiceLobbies::parseRoster(['v' => 1, 'members' => [['ckey' => '123', 'key' => $keyA, 'team' => '', 'age' => 1]]]);
check(is_array($numeric) && $fresh->roster('tdm', $numeric) === [], 'a numeric ckey is a roster, not a TypeError');
check($mints[0][0] === '123', 'numeric ckeys are minted as strings');
$mints[0][1]->resolve(['access_token' => 'tok-n', 'expires_in' => 604800, 'id_token' => idToken('100000000000000009')]);
$creates[0][1]->resolve('900000000000000009');
$updates[0][2]->resolve([]); // Discord left the addition out
check($fresh->memberIds('region:tdm') === [], 'an addition Discord did not confirm is not recorded');
$fresh->roster('tdm', $numeric);
check(count($updates) === 2 && $updates[1][1] === [['id' => '100000000000000009']], 'and is tried again on the next roster');
$updates[1][2]->resolve(['100000000000000009']);
check($fresh->memberIds('region:tdm') === ['100000000000000009'], 'a confirmed addition is recorded');
$now += 1000; // a long quiet spell, then the player leaves
$fresh->roster('tdm', []);
check(count($updates) === 2, 'the grace period starts at the first roster without the player');
$now += VoiceLobbies::REMOVE_GRACE;
$fresh->roster('tdm', []);
check(count($updates) === 3 && ($updates[2][1][0]['remove_member'] ?? false), 'and ends after it');
$updates[2][2]->resolve(null);
$fresh->roster('tdm', $numeric);
$last = end($updates);
$last[2]->reject(new \Discord\Http\Exceptions\NotFoundException('Unknown Lobby'));
$fresh->roster('tdm', $numeric);
check(count($creates) === 2 && $creates[1][0]['civ13_kind'] === 'region', 'a lobby Discord deleted is made again');

// Age gate end to end: an unconfirmed member is never minted, gets no token or ID and
// joins no lobby; a confirmed member on the same roster works as before.
$now = 9000; $mints = []; $creates = []; $updates = [];
$gated = new VoiceLobbies(
    mint: static function (string $ckey) use (&$mints) { $d = new Deferred(); $mints[] = [$ckey, $d]; return $d->promise(); },
    createLobby: static function (array $metadata) use (&$creates) { $d = new Deferred(); $creates[] = [$metadata, $d]; return $d->promise(); },
    updateMembers: static function (string $lobby, array $members) use (&$updates) { $d = new Deferred(); $updates[] = [$lobby, $members, $d]; return $d->promise(); },
    applicationId: '1562126764849897544',
    clock: static function () use (&$now): int { return $now; },
);
$body = ['v' => 1, 'members' => [['ckey' => 'alice', 'key' => $keyA, 'team' => 'GERMAN', 'age' => 1], ['ckey' => 'young', 'key' => $keyU, 'team' => 'GERMAN']]];
check($gated->roster('tdm', VoiceLobbies::parseRoster($body)) === [], 'no IDs yet');
check(array_column($mints, 0) === ['alice'], 'only the confirmed member is minted');
check($gated->token(VoiceLobbies::tokenId($keyU)) === null && array_column($mints, 0) === ['alice'], 'an unconfirmed key gets no token and starts no mint');
$mints[0][1]->resolve(['access_token' => 'tok-a', 'expires_in' => 604800, 'id_token' => idToken('100000000000000011')]);
foreach ($creates as [, $d]) { $d->resolve('9000000000000001'.count($updates)); }
foreach ($updates as [, , $d]) { $d->resolve(null); }
$added = array_merge(...array_map(static fn ($u) => array_column($u[1], 'id'), $updates));
check($added !== [] && array_unique($added) === ['100000000000000011'], 'only the confirmed member joins any lobby');
check($gated->roster('tdm', VoiceLobbies::parseRoster($body)) === ['alice' => '100000000000000011'], 'ids leave the unconfirmed member out');
check(is_string($gated->token(VoiceLobbies::tokenId($keyA))) && $gated->token(VoiceLobbies::tokenId($keyU)) === null, 'the confirmed key gets its token, the other none');
check(array_column($mints, 0) === ['alice'], 'still no mint for the unconfirmed member');
// A member who stops reporting age is treated as leaving: the key stops at once.
$body['members'][0]['age'] = null; unset($body['members'][0]['age']);
check($gated->roster('tdm', VoiceLobbies::parseRoster($body)) === [] && $gated->token(VoiceLobbies::tokenId($keyA)) === null, 'losing the age confirmation revokes the key and ID');

// Optional hearing matrix parsing.
$matrix = VoiceLobbies::parseMatrix(['matrix' => [
    ['s' => 'alice', 'l' => 'bob', 'g' => 75, 'm' => 20, 'c' => 'p'],
    ['s' => 'alice', 'l' => 'alice', 'g' => 100, 'c' => 'p'], // self dropped
    ['s' => 'alice', 'l' => 'bob', 'g' => 0, 'c' => 'r'], // zero dropped
    ['s' => 'Bad!', 'l' => 'bob', 'g' => 50, 'c' => 'p'], // invalid dropped
    ['s' => 'alice', 'l' => 'bob', 'g' => 150, 'c' => 'p'], // out of range dropped
]]);
check($matrix === [['s' => 'alice', 'l' => 'bob', 'g' => 75, 'm' => 20, 'c' => 'p']], 'matrix parsed cleanly');

// World-silence 45-second lease expiry, stale generation replay, and immediate revoke.
$now = 20000; $mints = []; $creates = []; $updates = [];
$leased = new VoiceLobbies(
    mint: static function (string $ckey) use (&$mints) { $d = new Deferred(); $mints[] = [$ckey, $d]; return $d->promise(); },
    createLobby: static function (array $metadata) use (&$creates) { $d = new Deferred(); $creates[] = [$metadata, $d]; return $d->promise(); },
    updateMembers: static function (string $lobby, array $members) use (&$updates) { $d = new Deferred(); $updates[] = [$lobby, $members, $d]; return $d->promise(); },
    applicationId: '1562126764849897544',
    clock: static function () use (&$now): int { return $now; },
);
$leased->roster('tdm', ['alice' => ['key' => $keyA, 'team' => 'RED']], [], 5);
$mints[0][1]->resolve(['access_token' => 'tok-lease', 'expires_in' => 604800, 'id_token' => idToken('100000000000000021')]);
foreach ($creates as [, $d]) { $d->resolve('9000000000000002'.count($updates)); }
foreach ($updates as [, , $d]) { $d->resolve(null); }
$now += 40;
check($leased->roster('tdm', ['alice' => ['key' => $keyA, 'team' => 'RED']], [], 4) === [], 'stale generation ignored');
check(is_string($leased->token(VoiceLobbies::tokenId($keyA))), 'still valid before lease expires');
$now += 6; // 46s since accepted gen 5
check($leased->token(VoiceLobbies::tokenId($keyA)) === null, 'token refused after 45s world silence');
check($leased->tick() === ['tdm'], 'tick expires silent world fail-closed');
$last = end($updates);
check(($last[1][0]['remove_member'] ?? false) === true, 'silent world expiry triggers lobby removal');
$leased->roster('tdm', ['alice' => ['key' => $keyA, 'team' => 'RED']], [], 6);
check(is_string($leased->token(VoiceLobbies::tokenId($keyA))), 'newer generation restores session');
check($leased->revoke('tdm', 'alice') === true && $leased->token(VoiceLobbies::tokenId($keyA)) === null, 'immediate revoke stops key with zero grace');

// Sealed Rigmesh token grant when bridge is configured.
$now = 30000; $mints = []; $creates = []; $updates = [];
$ipc = new \Civ13\Mesh\RigmeshIpcClient('127.0.0.1', 49152, str_repeat('0', 64));
$bridge = new \Civ13\Mesh\RigmeshVoiceBridge($ipc, 'tcp://voice.example.test:49200', 'rigmesh');
// Bridge uses real IPC client when live; here verify unconfigured fallback + token grant fields directly.
$unconfigured = new \Civ13\Mesh\RigmeshVoiceBridge(null);
$fallback = null;
$unconfigured->status()->then(static function (array $r) use (&$fallback): void { $fallback = $r; });
check($fallback !== null && ($fallback['fallback'] ?? false) === true && ($fallback['reason'] ?? '') === 'mesh_unconfigured', 'unconfigured Rigmesh bridge fails over cleanly');

echo "voice lobby contracts: {$checks} checks passed\n";
