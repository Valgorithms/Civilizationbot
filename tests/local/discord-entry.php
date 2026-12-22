<?php
declare(strict_types=1);
// Who may play from Discord without a BYOND key. No bootstrap, .env, sockets or Discord client:
// every Discord and file effect is a closure.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13', true);

use Civ13\Command\Actions\DiscordPlay;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Tier;
use Civ13\DiscordEntry;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

function check(bool $ok, string $why): void { global $checks; $checks = ($checks ?? 0) + 1; if (!$ok) { throw new RuntimeException("FAIL $why"); } }
function settle(PromiseInterface $promise): mixed
{
    $out = $error = null;
    $promise->then(function ($v) use (&$out) { $out = $v; }, function ($e) use (&$error) { $error = $e; });
    if ($error) { throw $error; }

    return $out;
}

$day = 86400; $now = 1798000000;
$made = static fn (int $days, int $n = 1): string => (string) ((((($now - $days * $day) * 1000) - 1420070400000) << 22) + $n);
$saved = null; $members = []; $linked = []; $cards = []; $fail = false; $down = false;
$make = function (?array $state = null) use (&$saved, &$members, &$linked, &$cards, &$fail, &$down, &$now): DiscordEntry {
    return new DiscordEntry($state,
        function (array $s) use (&$saved) { $saved = json_decode(json_encode($s), true); },
        function (string $id) use (&$members, &$down): PromiseInterface { return $down ? reject(new RuntimeException('down')) : resolve($members[$id] ?? null); },
        function (string $id) use (&$linked): bool { return isset($linked[$id]); },
        function (string $id, $card) use (&$cards, &$fail): PromiseInterface { if ($fail) { return reject(new RuntimeException('no')); } $cards[] = [$id, json_encode($card)]; return resolve(null); },
        function () use (&$now): int { return $now; });
};
$in = static fn (int $days, bool $banished = false): array => ['joined' => $now - $days * $day, 'banished' => $banished];
$state = static fn (DiscordEntry $e, string $id, bool $ask = false, array $same = []): string => settle($e->answer($id, $ask, $same))['state'];

// Requests.
$old = $made(400); $new = $made(89, 2); $fresh = $made(400, 3);
check(DiscordEntry::parse(['discord' => $old, 'ask' => 1, 'same_device' => ['ada', "d:$new"]]) === ['discord' => $old, 'ask' => true, 'same_device' => ['ada', "d:$new"]], 'request read');
foreach ([null, [], ['discord' => 'ada'], ['discord' => $old, 'same_device' => 'x'], ['discord' => $old, 'same_device' => ['<@1>']], ['discord' => (int) $old]] as $bad) {
    check(DiscordEntry::parse($bad) === null, 'malformed request refused');
}

// Off until staff turn it on.
$entry = $make();
$members = [$old => $in(7), $new => $in(30), $fresh => $in(6)];
check($state($entry, $old) === 'no', 'off by default');
$entry->turn(true);
check($saved['enabled'] === true, 'the switch is saved');

// The account checks, at their edges.
check($state($entry, $old) === 'yes', '90 days and 7 days get in');
check($state($entry, $new) === 'review', '89 days old needs staff');
check($state($entry, $fresh) === 'review', '6 days in the server needs staff');
$members[$new = $made(90, 2)] = $in(30);
check($state($entry, $new) === 'yes', 'exactly 90 days gets in');
check($state($entry, $made(400, 4)) === 'no', 'not in the server');
$members[$bad = $made(400, 5)] = $in(100, true);
check($state($entry, $bad) === 'no', 'banished in the server');
$entry->decide($bad, true, '9');
check($state($entry, $bad) === 'no', 'staff letting them in does not lift a ban');
$linked[$old] = true;
check($state($entry, $old) === 'no', 'a linked player uses their key');
$linked = [];

// Another account on the same device needs staff; someone already in is not thrown out by it.
$members[$twin = $made(400, 6)] = $in(100);
check($state($entry, $twin, false, ["d:$old"]) === 'review', 'second account of a device');
check($state($entry, $old, false, ["d:$twin"]) === 'yes', 'the first one stays');
check(!str_contains(settle($entry->answer($twin, false, ["d:$old"]))['message'], 'device'), 'the player is not told what gave them away');

// Asking staff, once a day.
$fail = true;
check($state($entry, $twin, true, ["d:$old", 'ada']) === 'review', 'staff channel down: may ask again');
$fail = false;
check($state($entry, $twin, true, ["d:$old", 'ada']) === 'asked' && count($cards) === 1, 'staff asked');
check(str_contains($cards[0][1], "<@$old>") && str_contains($cards[0][1], '`ada`') && str_contains($cards[0][1], CustomId::act('discord-play', "a-$twin")), 'the card names the device\'s accounts and has buttons');
check(str_contains($cards[0][1], '"parse":[]'), 'nobody is pinged');
$entry->decide($twin, false, '9');
check($state($entry, $twin, true) === 'no' && count($cards) === 1, 'refused stays refused');
$entry->decide($twin, true, '9');
check($state($entry, $twin, false, ["d:$old"]) === 'yes', 'let in');
check($state($entry, $fresh, true) === 'asked' && $state($entry, $fresh, true) === 'asked' && count($cards) === 2, 'one card a day');
check($entry->waiting() === [$fresh], 'waiting list');
$now += DiscordEntry::ASK_AGAIN;
check($state($entry, $fresh) === 'yes', 'a day later the seventh day has passed');

// Kept over a restart; a broken file leaves it off.
$again = $make($saved);
check($again->enabled() && $again->account($twin)['state'] === 'allowed' && $again->account($old)['state'] === 'in', 'state kept');
check(!$make(['enabled' => 'yes', 'accounts' => 'x', 'asked' => [1 => 'y']])->enabled(), 'broken file');
$down = true;
try { settle($entry->answer($old)); check(false, 'Discord down must reject'); } catch (RuntimeException $e) { check($e->getMessage() === 'down', 'Discord down is not an answer'); }
$down = false;

// The staff command and the card's buttons.
$action = new DiscordPlay($entry);
$run = static fn (array $args): string => json_encode(settle($action->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000009', null, $args)))->toMessage());
check($action->tier() === Tier::Admin && Registry::root($action) === 'civstaff', 'staff only');
(new Registry())->add($action)->schema('civstaff');
check(str_contains($run([]), '**on**'), 'shows the switch');
$run(['do' => 'off']);
check(!$entry->enabled(), 'turned off');
$run(['do' => 'on']);
$run(['value' => "r-$old"]);
check($entry->account($old) === ['state' => 'refused', 'by' => '100000000000000009', 'at' => $now], 'button refuses');
check(CustomId::decode(CustomId::act('discord-play', "a-$old")) === ['kind' => 'act', 'key' => 'discord-play', 'value' => "a-$old"], 'button id round trip');
check(str_contains($run(['do' => 'allow']), 'which Discord user'), 'needs a user');
check(str_contains($run(['value' => 'x-1']), 'no longer works'), 'bad button');
$run(['do' => 'allow', 'user' => $old]);
check($entry->account($old)['state'] === 'allowed', 'let in by command');

// The game's webhook and the account a ban goes on.
$inert = static fn (string $class): object => (new ReflectionClass($class))->newInstanceWithoutConstructor();
$set = static fn (object $o, string $class, string $name, mixed $v) => (new ReflectionProperty($class, $name))->setValue($o, $v);
final class EntryVerifier extends \Civ13\Verifier { public function get(string $key, mixed $value): mixed { return $value === '100000000000000001' ? ['ss13' => 'alice', 'discord' => $value] : null; } }
$bot = $inert(\Civ13\Civ13::class);
$set($bot, \Civ13\Civ13::class, 'discordEntry', $entry);
$bot->options = ['http_key' => 'webhook-key'];
$bot->verifier = $inert(EntryVerifier::class);
$web = $inert(\Civ13\HttpServiceManager::class);
$web->civ13 = $bot;
$web->logger = new \Monolog\Logger('offline', [new \Monolog\Handler\NullHandler()]);
$world = $inert(\Civ13\GameServer::class);
$set($world, \Civ13\GameServer::class, 'legacy_relay', false);
$post = static fn (string $body, array $headers = ['X-Webhook-Key' => 'webhook-key'], string $method = 'POST') => $web->handleDiscordEntryWebhook(new \React\Http\Message\ServerRequest($method, 'http://127.0.0.1/webhook/x/discord_entry', $headers, $body), $world);
$body = json_encode(['discord' => $old, 'ask' => 0, 'same_device' => []]);
check($post($body, [])->getStatusCode() === 403 && $post($body, ['X-Webhook-Key' => 'x'])->getStatusCode() === 403, 'needs the key header');
check($post('', method: 'GET')->getStatusCode() === 405 && $post('{}')->getStatusCode() === 400, 'only a proper request');
$response = $post($body);
check($response->getStatusCode() === 200 && json_decode((string) $response->getBody(), true) === ['state' => 'yes', 'message' => ''], 'answers the game');
$down = true;
check($post($body)->getStatusCode() === 503, 'no answer while Discord is down');
check($bot->banAccount('100000000000000001') === 'alice' && $bot->banAccount($old) === "d:$old" && $bot->banAccount('12') === null, 'a ban goes on the key, or on the Discord account without one');

echo "discord-entry: $checks checks passed\n";
