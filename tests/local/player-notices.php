<?php
declare(strict_types=1);

// Opt-in DMs about a player's own characters (/civ notify settings and the
// player_notice webhook). Injected preferences, account lookup and DM sender
// only: no bot bootstrap, command registration or Discord transport.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);
require_once __DIR__.'/../../src/Civ13/Civ13.php';
require_once __DIR__.'/../../src/Civ13/GameServer.php';
require_once __DIR__.'/../../src/Civ13/HttpServiceManager.php';

use Civ13\Command\Actions\NotifySettings;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\World\Notices;
use Discord\Builders\MessageBuilder;
use React\Http\Message\ServerRequest;
use React\Promise\PromiseInterface;
use function React\Promise\reject;
use function React\Promise\resolve;

function check(bool $ok, string $what): void { if (!$ok) { throw new RuntimeException("FAIL $what"); } }
function settle(PromiseInterface $p): mixed { $out = null; $err = null; $p->then(function ($v) use (&$out) { $out = $v; }, function ($e) use (&$err) { $err = $e; }); if ($err) { throw $err; } return $out; }

$me = '111111111111111111';
$other = '222222222222222222';
$saved = [];
$sent = [];
$now = 1000;
$links = ['examplekey' => [$me], 'twokeys' => [$me, $other]];
$notices = new Notices(
    null,
    function (array $prefs) use (&$saved) { $saved[] = $prefs; },
    fn (string $account) => str_starts_with($account, 'd:') ? [substr($account, 2)] : ($links[$account] ?? []),
    function (string $id, MessageBuilder $m) use (&$sent) { $sent[] = [$id, json_decode(json_encode($m), true)]; return resolve(null); },
    function () use (&$now) { return $now; }
);
$notice = ['ckey' => 'examplekey', 'kind' => 'died', 'text' => 'Asha Venn died while you were away.', 'land' => 'Gaia', 'region' => 'gaia'];

// Everything is off until turned on.
check(!in_array(true, $notices->settings($me), true), 'all notices start off');
check(settle($notices->deliver($notice)) === 0 && $sent === [], 'nobody is told by default');

// Turning one on is saved and only that kind is sent.
check($notices->toggle($me, 'died') === true && isset(end($saved)[$me]['died']), 'turning on is saved');
check(settle($notices->deliver($notice)) === 1 && $sent[0][0] === $me, 'the opted-in owner is told');
$text = json_encode($sent[0][1]);
check(str_contains($text, 'Your character died') && str_contains($text, 'Gaia') && str_contains($text, 'Asha Venn died while you were away.'), 'the DM names the character, kind and land');
check(str_contains($text, '/civ notify settings'), 'the DM says how to turn it off');
check(settle($notices->deliver(['kind' => 'hurt'] + $notice)) === 0, 'other kinds stay off');

// Only the account's verified owners, and only those who opted in.
$sent = [];
check(settle($notices->deliver(['ckey' => 'twokeys', 'text' => 'Second.'] + $notice)) === 1 && $sent[0][0] === $me, 'a second linked person who did not opt in is not told');
check(settle($notices->deliver(['ckey' => 'stranger', 'text' => 'Third.'] + $notice)) === 0, 'an unlinked account tells nobody');
$sent = [];
check(settle($notices->deliver(['ckey' => "d:$me", 'text' => 'Discord account.'] + $notice)) === 1, 'a Discord-login account maps to its own ID');

// The same text is not repeated within ten minutes, and at most six an hour.
check(settle($notices->deliver(['text' => 'Discord account.', 'ckey' => "d:$me"] + $notice)) === 0, 'an identical notice is not repeated');
$now += Notices::REPEAT;
$count = 0;
for ($i = 0; $i < 10; ++$i) { $count += settle($notices->deliver(['text' => "Notice $i."] + $notice)); }
check($count === Notices::PER_HOUR - 3, 'at most six DMs an hour, counting those already sent');
$now += 3600;
check(settle($notices->deliver(['text' => 'Later.'] + $notice)) === 1, 'the hourly limit rolls over');

// A failed DM (DMs closed) never rejects.
$closed = new Notices([$me => ['died' => true]], fn () => null, fn () => [$me], fn () => reject(new RuntimeException('Cannot send messages to this user')), fn () => 1);
check(settle($closed->deliver($notice)) === 0, 'a refused DM counts as not sent');
$throwing = new Notices([$me => ['died' => true]], fn () => null, fn () => [$me], function () { throw new RuntimeException('no user'); }, fn () => 1);
check(settle($throwing->deliver($notice)) === 0, 'a throwing sender counts as not sent');

// Turning off removes it; bad kinds and IDs are refused; saved settings are cleaned on load.
check($notices->toggle($me, 'died') === false && !isset(end($saved)[$me]), 'turning off removes the person');
try { $notices->toggle($me, 'everything'); check(false, 'unknown kind accepted'); } catch (InvalidArgumentException) {}
try { $notices->toggle('12', 'died'); check(false, 'bad id accepted'); } catch (InvalidArgumentException) {}
$loaded = new Notices([$me => ['died' => true, 'bogus' => true, 'hurt' => 'yes'], 'nope' => ['died' => true]], fn () => null, fn () => [], fn () => null);
check($loaded->settings($me)['died'] === true && $loaded->settings($me)['hurt'] === false && !$loaded->wants('nope', 'died'), 'saved settings are cleaned');

// Validation: kinds, accounts and text are checked; text is one plain line.
check(Notices::validate(['kind' => 'died', 'text' => 'x']) === null, 'missing ckey refused');
check(Notices::validate(['ckey' => 'Bad Key', 'kind' => 'died', 'text' => 'x']) === null, 'non-ckey refused');
check(Notices::validate(['ckey' => 'd:12', 'kind' => 'died', 'text' => 'x']) === null, 'bad Discord account refused');
check(Notices::validate(['ckey' => 'abc', 'kind' => 'explode', 'text' => 'x']) === null, 'unknown kind refused');
check(Notices::validate(['ckey' => 'abc', 'kind' => 'died', 'text' => " \n\t"]) === null, 'blank text refused');
$clean = Notices::validate(['ckey' => 'abc', 'kind' => 'died', 'text' => "line\nbreak ".str_repeat('x', 400), 'region_name' => 'Gaia']);
check(!str_contains($clean['text'], "\n") && mb_strlen($clean['text']) === 300 && $clean['land'] === 'Gaia', 'text is one line, capped, region name used as the land');
$md = json_encode(Notices::message(['kind' => 'died', 'text' => '**@everyone** <@&1>', 'land' => null]));
check(str_contains($md, '\\\\*\\\\*\\\\@everyone') && str_contains($md, '"allowed_mentions":{"parse":[],"users":[]}'), 'Markdown and mentions are escaped and never ping');
$pinged = json_encode(Notices::message(['kind' => 'died', 'text' => '<@222222222222222222> hi', 'land' => null], '111111111111111111'));
check(str_contains($pinged, '<@111111111111111111>') && str_contains($pinged, '"allowed_mentions":{"parse":[],"users":["111111111111111111"]}'), 'a notice pings only its owner');

// /civ notify settings: private card, toggles in place.
$card = json_encode(NotifySettings::card($notices->settings($me))->toMessage());
foreach (Notices::KINDS as $kind => [$label]) {
    check(str_contains($card, CustomId::act(NotifySettings::KEY, $kind)), "a button for $kind");
}
$action = new NotifySettings($notices);
$hub = new Invocation(Invocation::SOURCE_HUB, $me, null, ['value' => 'order_filled']);
$reply = json_encode(settle($action->run($hub))->toMessage(), JSON_UNESCAPED_UNICODE);
check($notices->wants($me, 'order_filled') && str_contains($reply, 'My work order was filled is on.') && str_contains($reply, '🟢 My work order was filled'), 'a button toggles and redraws');
check(str_contains(json_encode(settle($action->run(new Invocation(Invocation::SOURCE_SHARE, $me, null, [])))->toMessage()), 'private'), 'never shared');
check(str_contains(json_encode(settle($action->run(new Invocation(Invocation::SOURCE_HUB, $me, null, ['value' => 'bogus'])))->toMessage()), "isn't one of the choices"), 'bad values refused');

// Registration and schema budget with the real /civ commands.
$service = new CommandService(fn () => true, ['notices' => $notices]);
$schema = $service->registry->schema(Registry::ROOT);
$group = array_values(array_filter($schema['options'], fn (array $o) => $o['name'] === 'notify'))[0] ?? null;
check($group !== null && $group['type'] === 2 && array_column($group['options'], 'name') === ['settings'], '/civ notify settings is registered');
check(Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, 'the /civ schema stays within budget');

// Webhook: key checked, payload validated, delivery handed to the service.
$civ = (new ReflectionClass(\Civ13\Civ13::class))->newInstanceWithoutConstructor();
$civ->options = ['http_key' => 'synthetic-notice-key'];
$manager = (new ReflectionClass(\Civ13\HttpServiceManager::class))->newInstanceWithoutConstructor();
$manager->civ13 = $civ;
$manager->logger = new \Monolog\Logger('offline-notices', [new \Monolog\Handler\NullHandler()]);
$server = (new ReflectionClass(\Civ13\GameServer::class))->newInstanceWithoutConstructor();
$server->legacy_relay = false;
$hooked = [];
$webhookNotices = new Notices([$me => ['ai_job' => true]], fn () => null, fn () => [$me], function (string $id) use (&$hooked) { $hooked[] = $id; return resolve(null); }, fn () => 1);
$post = function (array $data, ?string $key = 'synthetic-notice-key') use ($manager, $server, $webhookNotices): int {
    $query = ['method' => 'player_notice', 'data' => json_encode($data)];
    if ($key !== null) { $query['key'] = $key; }
    return $manager->handlePlayerNoticeWebhook(new ServerRequest('GET', 'http://localhost/webhook/x?'.http_build_query($query)), $server, $webhookNotices)->getStatusCode();
};
check($post(['ckey' => 'examplekey', 'kind' => 'ai_job', 'text' => "Asha's AI job finished."]) === 202 && $hooked === [$me], 'a valid notice is accepted and delivered');
check($post(['ckey' => 'examplekey', 'kind' => 'ai_job', 'text' => 'x'], 'wrong') === 403 && $post(['ckey' => 'examplekey', 'kind' => 'ai_job', 'text' => 'x'], null) === 403, 'the key is required');
check($post(['ckey' => 'examplekey', 'kind' => 'nuke', 'text' => 'x']) === 400 && $post(['kind' => 'died', 'text' => 'x']) === 400, 'bad notices are refused');
$server->legacy_relay = true;
check($post(['ckey' => 'examplekey', 'kind' => 'ai_job', 'text' => 'y']) === 403 && count($hooked) === 1, 'a legacy relay cannot send notices');

echo "PASS player notices: opt-in settings, owner-only delivery, limits, escaping, settings card, schema and webhook\n";
