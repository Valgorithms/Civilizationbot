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
$full = false; $saved = null; $members = []; $linked = []; $cards = []; $fail = false; $down = false;
$make = function (?array $state = null) use (&$full, &$saved, &$members, &$linked, &$cards, &$fail, &$down, &$now): DiscordEntry {
    return new DiscordEntry($state,
        function (array $s) use (&$saved, &$full): bool { if ($full) { return false; } $saved = json_decode(json_encode($s), true); return true; },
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

// Staff's word while Discord is still being asked counts.
$slow = new React\Promise\Deferred();
$waits = new DiscordEntry(['enabled' => true], fn () => true, fn () => $slow->promise(), fn () => false, fn () => resolve(null), fn () => $now);
$got = null;
$waits->answer($old)->then(function (array $r) use (&$got) { $got = $r['state']; });
$waits->decide($old, false, '9');
$slow->resolve($in(100));
check($got === 'no', 'refused while the account was looked up');

// Someone who got in by the checks no longer waits for staff.
$ages = $make(['enabled' => true, 'accounts' => [$old => ['state' => 'in']], 'asked' => [$old => $now, $fresh => $now]]);
$members[$fresh] = $in(7);
check($state($ages, $old) === 'yes' && $state($ages, $fresh) === 'yes' && $ages->waiting() === [] && $saved['asked'] === [], 'waiting entry cleared');

// A request counts once staff have it: a missing channel throws at once, and a slow one is not posted twice.
$throws = new DiscordEntry(['enabled' => true], fn () => true, fn () => resolve($in(1)), fn () => false, fn () => throw new RuntimeException('no channel'), fn () => $now);
check($state($throws, $old, true) === 'review' && $state($throws, $old) === 'review' && $throws->waiting() === [], 'no staff channel');
$sent = 0; $slow = new React\Promise\Deferred();
$posts = new DiscordEntry(['enabled' => true], fn () => true, fn () => resolve($in(1)), fn () => false, function () use (&$sent, $slow) { $sent++; return $slow->promise(); }, fn () => $now);
$posts->answer($old, true);
check(settle($posts->answer($old, true))['message'] === 'Staff are being asked to let you in. Try again later.' && $sent === 1 && $posts->waiting() === [], 'one post under way');
$slow->resolve(null);
check($posts->waiting() === [$old], 'waiting once posted');

// What can't be saved doesn't happen.
$full = true;
$stuck = $make(['enabled' => true, 'accounts' => [$twin => ['state' => 'allowed', 'by' => '9', 'at' => 1]]]);
$stuckRun = static fn (array $args): string => json_encode(settle((new DiscordPlay($stuck))->run(new Invocation(Invocation::SOURCE_SLASH, '9', null, $args)))->toMessage());
check(str_contains($stuckRun(['do' => 'off']), 'nothing changed') && $stuck->enabled(), 'switch not saved');
check(str_contains($stuckRun(['value' => "r-$twin"]), 'nothing changed') && $stuck->account($twin)['state'] === 'allowed', 'decision not saved');
try { settle($stuck->answer($old)); check(false, 'unsaved admission must reject'); } catch (RuntimeException) { check($stuck->account($old) === null, 'admission not saved'); }
$full = false;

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

// A file that can't be read is never replaced.
$dir = sys_get_temp_dir().'/discord-entry-'.bin2hex(random_bytes(6)).'/';
mkdir($dir);
$set($bot, \Civ13\Civ13::class, 'filecache_path', $dir);
$bot->logger = $web->logger;
file_put_contents($dir.DiscordEntry::FILE, '{"enabled":tr');
try { DiscordEntry::forBot($bot)->turn(true); check(false, 'a broken file must not be replaced'); } catch (RuntimeException) { check(file_get_contents($dir.DiscordEntry::FILE) === '{"enabled":tr', 'the broken file is kept'); }
unlink($dir.DiscordEntry::FILE);
DiscordEntry::forBot($bot)->turn(true);
check(DiscordEntry::forBot($bot)->enabled(), 'a new file is made');
unlink($dir.DiscordEntry::FILE);
rmdir($dir);

// Unbanning a Discord account without a key takes its ban roles off and never adds Verified.
final class EntryRoles { public function has(string $id): bool { return $id === '71' || $id === '72'; } }
final class EntryMember extends \Discord\Parts\User\Member {
    public array $did = [];
    public function __get(string $key) { return $key === 'roles' ? new EntryRoles() : null; }
    public function removeRole($role, ?string $reason = null): PromiseInterface { $this->did[] = "-$role"; return resolve($this); }
    public function addRole($role, ?string $reason = null): PromiseInterface { $this->did[] = "+$role"; return resolve($this); }
}
final class EntryDiscord extends \Discord\Discord {
    public array $found = [];
    public function __get(string $name) { return $name === 'guilds' ? new class($this->found) { public function __construct(private array $found) {} public function get(string $key, $value): object { return (object) ['members' => new class($this->found) { public function __construct(private array $found) {} public function get(string $key, $value): ?object { return $this->found[$value] ?? null; } }]; } } : null; }
}
$banned = $inert(EntryMember::class);
$discord = $inert(EntryDiscord::class);
$discord->found = [$old => $banned];
$bot->discord = $discord;
$bot->civ13_guild_id = '1';
$bot->role_ids = ['Banished' => '71', 'Permabanished' => '72', 'Verified' => '73'];
$world->civ13 = $bot;
$world->discord = $discord;
$world->logger = $web->logger;
$world->legacy = true;
$world->bancheck_cache = '';
$set($world, \Civ13\GameServer::class, 'discord2unban', $file = tempnam(sys_get_temp_dir(), 'unban'));
settle($world->unban("d:$old", 'staff'));
unlink($file);
check($banned->did === ['-71', '-72'], 'unban clears the ban roles only');

// Sealed desktop-bot -> primary-bot relay for Discord-only play entry checks.
$down = false;
$relayReq = static fn (string $body, string $method = 'POST') => new \React\Http\Message\ServerRequest($method, 'http://civ13.com:55555/verified/discord_entry', ['Content-Type' => 'application/json'], $body);
$entryPayload = ['discord' => $old, 'ask' => 0, 'same_device' => []];
$sealedEntry = \Civ13\InGameVerification::seal('relay-secret', 'discord_entry_request', $entryPayload);
check(!str_contains($sealedEntry, $old) && !str_contains($sealedEntry, 'relay-secret'), 'sealed discord_entry relay hides id and secret');
check($web->handleDiscordEntryRelay($relayReq($sealedEntry))->getStatusCode() === 403, 'entry relay off without INGAME_VERIFY_TOKEN');
$bot->options['ingame_verify_key'] = 'relay-secret';
check($web->handleDiscordEntryRelay($relayReq($sealedEntry, 'GET'))->getStatusCode() === 405, 'entry relay is POST only');
check($web->handleDiscordEntryRelay($relayReq(json_encode($entryPayload)))->getStatusCode() === 403, 'unsealed entry relay is refused');
check($web->handleDiscordEntryRelay($relayReq(\Civ13\InGameVerification::seal('wrong', 'discord_entry_request', $entryPayload)))->getStatusCode() === 403, 'entry relay refuses wrong key');
check($web->handleDiscordEntryRelay($relayReq(\Civ13\InGameVerification::seal('relay-secret', 'request', $entryPayload)))->getStatusCode() === 403, 'entry relay refuses wrong direction');
check($web->handleDiscordEntryRelay($relayReq(\Civ13\InGameVerification::seal('relay-secret', 'discord_entry_request', $entryPayload, null, time() - 120)))->getStatusCode() === 403, 'entry relay refuses stale message');
check($web->handleDiscordEntryRelay($relayReq(\Civ13\InGameVerification::seal('relay-secret', 'discord_entry_request', ['discord' => 'bad'])))->getStatusCode() === 400, 'entry relay validates payload');
$down = true;
check($web->handleDiscordEntryRelay($relayReq($sealedEntry))->getStatusCode() === 503, 'entry relay returns 503 when Discord is down');
$down = false;
$relayResp = $web->handleDiscordEntryRelay($relayReq($sealedEntry));
$relayBody = (string) $relayResp->getBody();
check($relayResp->getStatusCode() === 200 && !str_contains($relayBody, '"state"'), 'entry relay seals the answer');
check(\Civ13\InGameVerification::open('relay-secret', 'response', $relayBody, \Civ13\InGameVerification::nonceOf($sealedEntry)) === null, 'entry relay answer uses its own direction');
check(\Civ13\InGameVerification::open('relay-secret', 'discord_entry_response', $relayBody, \Civ13\InGameVerification::nonceOf(\Civ13\InGameVerification::seal('relay-secret', 'discord_entry_request', $entryPayload))) === null, 'entry relay answer is bound to request nonce');
$openedEntry = \Civ13\InGameVerification::open('relay-secret', 'discord_entry_response', $relayBody, \Civ13\InGameVerification::nonceOf($sealedEntry));
check($openedEntry !== null && $openedEntry['payload'] === ['state' => 'yes', 'message' => ''], 'primary bot answers sealed entry relay');

final class EntryRelayBrowser extends \React\Http\Browser
{
    public array $calls = [];
    public $handler;
    public function __construct(callable $handler) { $this->handler = $handler; }
    public function withTimeout($timeout) { return $this; }
    public function withRejectErrorResponse($obeySuccessCode) { return $this; }
    public function post($url, array $headers = [], $body = '')
    {
        $this->calls[] = ['url' => (string) $url, 'headers' => $headers, 'body' => (string) $body];

        return ($this->handler)((string) $url, $headers, (string) $body);
    }
}
$desktopVerifier = $inert(EntryVerifier::class);
$set($desktopVerifier, \Civ13\Verifier::class, 'readOnly', true);
$set($desktopVerifier, \Civ13\Verifier::class, 'verify_url', 'http://civ13.com:55555/verified');
$desktopBot = $inert(\Civ13\Civ13::class);
$desktopBot->options = ['http_key' => 'webhook-key', 'ingame_verify_key' => 'relay-secret'];
$desktopBot->verifier = $desktopVerifier;
// Local DiscordEntry is off on the desktop bot: a yes answer proves it relayed to the primary bot.
$set($desktopBot, \Civ13\Civ13::class, 'discordEntry', $make(['enabled' => false]));
$relayBrowser = new EntryRelayBrowser(static fn (string $url, array $headers, string $body): PromiseInterface => resolve($web->handleDiscordEntryRelay(new \React\Http\Message\ServerRequest('POST', $url, $headers, $body))));
$desktopBot->browser = $relayBrowser;
$desktopWeb = $inert(\Civ13\HttpServiceManager::class);
$desktopWeb->civ13 = $desktopBot;
$desktopWeb->logger = $web->logger;
check($desktopWeb->handleDiscordEntryRelay($relayReq($sealedEntry))->getStatusCode() === 403, 'a read-only desktop bot never accepts entry relays');
$desktopPost = static fn (string $body) => $desktopWeb->handleDiscordEntryWebhook(new \React\Http\Message\ServerRequest('POST', 'http://127.0.0.1/webhook/x/discord_entry', ['X-Webhook-Key' => 'webhook-key'], $body), $world);
$relayedResp = $desktopPost($body);
check($relayedResp->getStatusCode() === 200 && json_decode((string) $relayedResp->getBody(), true) === ['state' => 'yes', 'message' => ''], 'desktop bot relays discord_entry to primary bot');
check(count($relayBrowser->calls) === 1 && $relayBrowser->calls[0]['url'] === 'http://civ13.com:55555/verified/discord_entry' && !str_contains($relayBrowser->calls[0]['body'], $old), 'desktop bot posts sealed request to /verified/discord_entry');
// Ask + same_device are forwarded intact through the relay.
$reviewUser = $made(89, 7);
$members[$reviewUser] = $in(30);
$reviewResp = $desktopPost(json_encode(['discord' => $reviewUser, 'ask' => 1, 'same_device' => ['ada']]));
check($reviewResp->getStatusCode() === 200 && json_decode((string) $reviewResp->getBody(), true)['state'] === 'asked' && count($cards) === 3, 'desktop relay forwards ask and same_device to primary bot');
$sentReview = \Civ13\InGameVerification::open('relay-secret', 'discord_entry_request', $relayBrowser->calls[1]['body']);
check($sentReview !== null && $sentReview['payload']['same_device'] === ['ada'] && $sentReview['payload']['ask'] === 1, 'recorded relay payload preserves same_device and ask');
// Relayed desktop bot refuses local /civstaff discord-play reads and edits without mutating local state.
$relayedAction = new DiscordPlay($entry, true);
$relayedRun = static fn (array $args): string => json_encode(settle($relayedAction->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000009', null, $args)))->toMessage());
check(str_contains($relayedRun(['do' => 'off']), 'main Civ13 bot') && $entry->enabled(), 'relayed desktop command refuses local toggle');
check(str_contains($relayedRun(['do' => 'refuse', 'user' => $old]), 'main Civ13 bot') && $entry->account($old)['state'] === 'allowed', 'relayed desktop command refuses local decision');
check(str_contains($relayedRun([]), 'main Civ13 bot'), 'relayed desktop command refuses stale local status');
// Long response message is bounded to 400 characters.
$relayBrowser->handler = static fn (string $url, array $headers, string $body): PromiseInterface => resolve(new \React\Http\Message\Response(200, ['Content-Type' => 'application/json'], \Civ13\InGameVerification::seal('relay-secret', 'discord_entry_response', ['state' => 'review', 'message' => str_repeat('a', 500)], \Civ13\InGameVerification::nonceOf($body))));
$trimmed = json_decode((string) $desktopPost($body)->getBody(), true);
check($trimmed['state'] === 'review' && strlen($trimmed['message']) === 400, 'desktop relay bounds relayed message length');
// Failure modes: refused HTTP status, wrong direction, wrong nonce, invalid state, network error, missing config -> 503.
$relayBrowser->handler = static fn (): PromiseInterface => resolve(new \React\Http\Message\Response(503));
check($desktopPost($body)->getStatusCode() === 503, 'desktop relay returns 503 when primary bot returns 503');
$relayBrowser->handler = static fn (string $url, array $headers, string $body): PromiseInterface => resolve(new \React\Http\Message\Response(200, [], \Civ13\InGameVerification::seal('relay-secret', 'response', ['state' => 'yes', 'message' => ''], \Civ13\InGameVerification::nonceOf($body))));
check($desktopPost($body)->getStatusCode() === 503, 'desktop relay rejects wrong response direction');
$relayBrowser->handler = static fn (): PromiseInterface => resolve(new \React\Http\Message\Response(200, [], \Civ13\InGameVerification::seal('relay-secret', 'discord_entry_response', ['state' => 'yes', 'message' => ''], 'wrongnonce')));
check($desktopPost($body)->getStatusCode() === 503, 'desktop relay rejects mismatched response nonce');
$relayBrowser->handler = static fn (string $url, array $headers, string $body): PromiseInterface => resolve(new \React\Http\Message\Response(200, [], \Civ13\InGameVerification::seal('relay-secret', 'discord_entry_response', ['state' => 'maybe', 'message' => ''], \Civ13\InGameVerification::nonceOf($body))));
check($desktopPost($body)->getStatusCode() === 503, 'desktop relay rejects invalid entry state');
$relayBrowser->handler = static fn (): PromiseInterface => reject(new RuntimeException('unreachable'));
check($desktopPost($body)->getStatusCode() === 503, 'desktop relay returns 503 on network failure');
$callsBefore = count($relayBrowser->calls);
$desktopBot->options['ingame_verify_key'] = '';
check($desktopPost($body)->getStatusCode() === 503 && count($relayBrowser->calls) === $callsBefore, 'unconfigured desktop relay returns 503 without network call');
$desktopBot->options['ingame_verify_key'] = 'relay-secret';
$badHostVerifier = $inert(EntryVerifier::class);
$set($badHostVerifier, \Civ13\Verifier::class, 'readOnly', true);
$set($badHostVerifier, \Civ13\Verifier::class, 'verify_url', 'http://evil.example/verified');
$desktopBot->verifier = $badHostVerifier;
check($desktopPost($body)->getStatusCode() === 503 && count($relayBrowser->calls) === $callsBefore, 'desktop relay refuses non-hosted verify_url without network call');

echo "discord-entry: $checks checks passed\n";
