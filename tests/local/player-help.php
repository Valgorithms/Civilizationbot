<?php
declare(strict_types=1);

// Ask for Help from Discord: finding the host's Help worker by its group file,
// the spool files (hashed account, render contract, conversation), answers,
// refusals, timeouts, the /civ ask card with follow-up and share, the follow-up
// form ids and the private-card repost. Temporary files and a fake worker on
// the loop only: no bot bootstrap, Discord, network, model or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\Ask;
use Civ13\Command\Tier;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Civ13\Command\Router;
use Civ13\World\PlayerHelp;
use Civ13\World\PlayerHelpError;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\User\Member;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

require __DIR__.'/fixtures/bridge-doubles.php';

function settle_(\React\Promise\PromiseInterface $promise): mixed { return settle(done($promise)); }
function rejected_(\React\Promise\PromiseInterface $promise): ?Throwable { return rejected(done($promise)); }
// The fake worker below keeps the loop busy, so stop it once each promise settles.
function done(\React\Promise\PromiseInterface $promise): \React\Promise\PromiseInterface
{
    $waiting = false;
    $promise = $promise->finally(function () use (&$waiting) {
        if ($waiting) {
            Loop::futureTick(fn () => Loop::stop());
        }
    });
    $waiting = true;

    return $promise;
}

$root = sys_get_temp_dir().'/civ-player-help-'.bin2hex(random_bytes(4));
$spool = "$root/earth/".PlayerHelp::SPOOL;
mkdir($spool, 0777, true);
mkdir("$root/tdm", 0777, true);
file_put_contents("$root/earth.json", json_encode(['root' => "$root/earth", 'player_help' => ['config' => 'player-help-config.json'], 'regions' => [['id' => 'gaia']]]));
file_put_contents("$root/fortress.json", json_encode(['root' => "$root/tdm", 'regions' => [['id' => 'lobby']]]));
$health = fn (bool $enabled = true, int $age = 0) => [file_put_contents("$spool/health.json", json_encode(['enabled' => $enabled, 'sequence' => bin2hex(random_bytes(4)), 'request_timeout_seconds' => 75])), touch("$spool/health.json", time() - $age)];
$health();
$files = fn () => ["$root/fortress.json", "$root/earth.json", "$root/fortress.json"];
$help = new PlayerHelp(Loop::get(), $files, null, 0.01, null, 'salt');

// Finding the worker.
check(settle_($help->find()) === ['path' => $spool, 'timeout' => 75], 'the group with player_help and a live worker is found, with its request timeout');
$health(true, PlayerHelp::FRESH_SECONDS + 5);
check(settle_($help->find()) === null, 'a worker whose heartbeat stopped is not used');
$health(false);
check(settle_($help->find()) === null, 'a stopped worker is not used');
check(settle_((new PlayerHelp(Loop::get(), fn () => ["$root/fortress.json", "$root/missing.json"]))->find()) === null, 'groups without player_help or unreadable files give none');
$health();
check(settle_((new PlayerHelp(Loop::get(), fn () => [], $spool.'/'))->find())['path'] === $spool, 'PLAYER_HELP_SPOOL names a spool directly');

// A fake worker: answers each ready slot once with what $reply returns.
$seen = [];
$reply = fn (array $request) => ['id' => $request['id'], 'status' => 'ok', 'answer' => 'Answer to '.$request['question']];
$worker = Loop::addPeriodicTimer(0.005, function () use ($spool, &$seen, &$reply) {
    foreach (glob("$spool/*.ready") as $ready) {
        $slot = basename($ready, '.ready');
        $request = json_decode((string) @file_get_contents("$spool/$slot.request.json"), true);
        if (! is_array($request) || trim((string) file_get_contents($ready)) !== $request['id'] || isset($seen[$request['id']])) {
            continue;
        }
        $seen[$request['id']] = $request;
        if (($answer = $reply($request)) !== null) {
            file_put_contents("$spool/$slot.response.json", json_encode($answer));
        }
    }
});

$me = '111111111111111111';
$other = '222222222222222222';
check(settle_($help->ask($me, '  How do I make bronze?  ')) === 'Answer to How do I make bronze?', 'the answer comes back from the spool');
$request = end($seen);
check($request['account'] === md5("salt:$me") && ! str_contains(json_encode($request), $me), 'the account is a salted hash; the Discord ID never reaches the spool');
check($request['render_contract'] === ['version' => 1, 'capabilities' => ['markdown-basic-v1']] && ! isset($request['conversation']) && ! isset($request['game_context']), 'Markdown answers, no history and no game snapshot for a first question');
check(preg_match('/^[0-9]+-[0-9]+-[1-8]$/D', $request['id']) === 1 && strlen($request['id']) <= 100, 'request ids fit the worker pattern');
check(glob("$spool/[0-9]*") === [], 'the slot files are removed once answered');

$turns = [['question' => 'q1', 'answer' => 'a1'], ['question' => 'q2', 'answer' => 'a2'], ['question' => 'q3', 'answer' => 'a3'], ['question' => 'q4', 'answer' => 'a4']];
settle_($help->ask($me, 'and then?', $turns));
check(end($seen)['conversation'] === ['version' => 1, 'turns' => array_slice($turns, 1)], 'follow-ups send the newest three pairs, oldest first');
$long = PlayerHelp::history([['question' => 'old', 'answer' => str_repeat('a', 3000)], ['question' => 'new', 'answer' => str_repeat('é', 2000)]]);
check(count($long) === 1 && $long[0]['question'] === 'new' && strlen($long[0]['answer']) <= 3000 && mb_check_encoding($long[0]['answer'], 'UTF-8'), 'history fits 4,096 bytes and cuts long answers on a character boundary');

// Live host status and public commands go with every question.
$world = ['sampled_at' => time() - 6, 'fresh' => true, 'mainland' => 'gaia', 'regions' => [
    'gaia' => ['id' => 'gaia', 'name' => 'Gaia', 'kind' => 'Land', 'state' => 'Online', 'players' => 5, 'epoch' => '1013', 'season' => 'Winter', 'clock' => '9:00 AM', 'phase' => 'Morning', 'stage' => 'Mainland', 'paused' => false],
    'atlantic' => ['id' => 'atlantic', 'name' => 'Atlantic', 'kind' => 'Ocean', 'state' => 'Asleep', 'players' => null, 'epoch' => null, 'season' => null, 'clock' => null, 'phase' => null, 'stage' => null, 'paused' => false],
]];
$live = PlayerHelp::liveContext($world, [['name' => 'Persistence', 'players' => 7, 'play' => 'https://civ13.com/play'], ['name' => 'TDM', 'players' => 0, 'play' => null]], time());
check($live['status_age_seconds'] === 6 && $live['regions'][0] === ['name' => 'Gaia', 'kind' => 'Land', 'state' => 'Online', 'players' => 5, 'epoch' => '1013', 'season' => 'Winter', 'stage' => 'Mainland', 'local_time' => '9:00 AM', 'mainland' => true], 'regions carry their public state, players and the mainland');
check($live['regions'][1] === ['name' => 'Atlantic', 'kind' => 'Ocean', 'state' => 'Asleep'] && $live['servers'][1] === ['name' => 'TDM', 'players' => 0], 'unknown values are left out');
check(PlayerHelp::liveContext(null, [], time()) === [], 'no status and no servers give nothing');
$help->useContext(fn () => resolve($live));
$help->useCommands([['command' => '/civ world', 'description' => 'What is online']]);
settle_($help->ask($me, 'What regions are running?'));
$sent = end($seen)['discord_context'];
check($sent['version'] === 1 && $sent['regions'][0]['name'] === 'Gaia' && $sent['commands'][0]['command'] === '/civ world' && $sent['servers'][0]['play'] === 'https://civ13.com/play', 'the live context and commands reach the spool');
$help->useContext(function () { throw new RuntimeException('status unreadable'); });
settle_($help->ask($me, 'Still answered?'));
check(end($seen)['discord_context'] === ['version' => 1, 'commands' => [['command' => '/civ world', 'description' => 'What is online']]], 'an unreadable status never stops a question');
$help->useContext(fn () => resolve(['regions' => array_fill(0, 400, ['name' => str_repeat('x', 60), 'kind' => 'Land', 'state' => 'Online'])]));
settle_($help->ask($me, 'Big?', $turns));
$big = end($seen);
check(strlen(json_encode($big)) <= PlayerHelp::REQUEST_BYTES && count($big['conversation']['turns']) === 3 && count($big['discord_context']['regions']) > 50, 'a large status is cut to fit, history kept');
$help->useContext(fn () => resolve([]));
$help->useCommands([]);

// Refusals and failures.
check(rejected_($help->ask($me, str_repeat('x', 501))) instanceof PlayerHelpError, 'questions over 500 bytes are refused before the spool');
check(rejected_($help->ask($me, '   ')) instanceof PlayerHelpError, 'an empty question is refused');
$reply = fn (array $r) => ['id' => $r['id'], 'status' => 'rate_limited', 'retry_seconds' => 7];
check(rejected_($help->ask($me, 'again'))->getMessage() === "You're asking too fast. Try again in 7 seconds.", 'rate limits say when to try again');
$reply = fn (array $r) => ['id' => $r['id'], 'status' => 'unavailable'];
check(str_contains(rejected_($help->ask($me, 'again'))->getMessage(), "couldn't answer"), 'an unavailable answer is a plain refusal');
$reply = fn (array $r) => ['id' => 'someone-else', 'status' => 'ok', 'answer' => 'wrong'];
$slow = new PlayerHelp(Loop::get(), $files, null, 0.01, fn () => time() + (++$GLOBALS['ticks'] > 3 ? 200 : 0), 'salt');
$GLOBALS['ticks'] = 0;
check(str_contains(rejected_($slow->ask($me, 'slow'))->getMessage(), 'too long'), 'a response for another id is ignored and the wait ends at the timeout');
check(glob("$spool/[0-9]*") === [], 'a timed-out slot is cleaned up');
$reply = fn (array $r) => null;
$pending = $help->ask($me, 'first');
check(rejected_($help->ask($me, 'second'))->getMessage() === 'Help is still answering your last question.', 'one question at a time per person');
$reply = fn (array $r) => ['id' => $r['id'], 'status' => 'ok', 'answer' => 'late'];
$seen = [];
check(settle_($pending) === 'late', 'the first question still finishes');
$health(true, 60);
check(rejected_($help->ask($me, 'anyone?'))->getMessage() === 'Ask for Help is not running right now. Try again later.', 'no live worker says so');
$health();

// The /civ ask card.
$reply = fn (array $r) => ['id' => $r['id'], 'status' => 'ok', 'answer' => "**Bronze** is copper and tin.\n- Smelt both"];
$ask = new Ask($help);
$card = settle_($ask->run(new Invocation(Invocation::SOURCE_SLASH, $me, null, ['question' => 'How do I make bronze?'])));
$asked = count($seen);
$json = text($card);
check(str_contains($json, '> How do I make bronze?') && str_contains($json, '**Bronze** is copper and tin.'), 'the card quotes the question and shows the answer');
preg_match('/civ:o:ask:(c[0-9a-f]{10})/', $json, $m);
check(isset($m[1]) && str_contains($json, '"civ:p:ask:'.$m[1].'"') && str_contains($json, 'Ask a follow-up') && str_contains($json, 'Share in this channel'), 'private cards offer a follow-up and a share of this conversation');
$shared = settle_($ask->run(new Invocation(Invocation::SOURCE_SHARE, $me, null, ['value' => $m[1]])));
check(str_contains(text($shared), '**Bronze** is copper and tin.') && ! str_contains(text($shared), 'civ:') && count($seen) === $asked, 'sharing posts the kept answer without asking again or buttons');
check(str_contains(text(settle_($ask->run(new Invocation(Invocation::SOURCE_SHARE, $other, null, ['value' => $m[1]])))), "isn't kept"), 'only the asker can share their conversation');
$conversation = $m[1];
$followed = text(settle_($ask->run(new Invocation(Invocation::SOURCE_HUB, $me, null, ['question' => 'What about tin?', 'value' => $conversation]))));
check(end($seen)['conversation']['turns'] === [['question' => 'How do I make bronze?', 'answer' => "**Bronze** is copper and tin.\n- Smelt both"]], 'a follow-up carries the earlier question and answer');
check(str_contains($followed, 'Follow-up 2 in this conversation') && str_contains($followed, "civ:o:ask:$conversation"), 'the follow-up card continues the same conversation');
check(str_contains(text(settle_($ask->run(new Invocation(Invocation::SOURCE_HUB, $other, null, ['question' => 'Mine?', 'value' => $conversation])))), 'Only the person who asked'), 'only the asker can follow up');
$fresh = text(settle_($ask->run(new Invocation(Invocation::SOURCE_HUB, $me, null, ['question' => 'After a restart', 'value' => 'cdeadbeef00']))));
check(! str_contains($fresh, 'Follow-up') && ! isset(end($seen)['conversation']), 'a forgotten conversation starts afresh');
$prefix = text(settle_($ask->run(new Invocation(Invocation::SOURCE_PREFIX, $me, null, ['question' => 'In the channel']))));
check(str_contains($prefix, 'Ask a follow-up') && ! str_contains($prefix, 'civ:p:'), 'a prefix reply is already public: follow-up only');
check(! str_contains(text(Ask::card('q', 'a', 'c0', 1, Invocation::SOURCE_SHARE)), 'civ:'), 'a shared card has no buttons');
$longAnswer = implode("\n\n", array_fill(0, 30, str_repeat('word ', 50)));
$long = Ask::card('Long?', $longAnswer, 'c0123456789', 2, Invocation::SOURCE_SLASH);
$all = [$long, ...$long->more()];
$chars = function (array $components) use (&$chars): int {
    $n = 0;
    foreach ($components as $c) {
        $n += ($c['type'] ?? 0) === 10 ? mb_strlen($c['content']) : 0;
        $n += $chars($c['components'] ?? []);
    }

    return $n;
};
$sizes = array_map(fn ($r) => $chars(json_decode(json_encode($r->toMessage()), true)['components']), $all);
check(count($all) === 3 && max($sizes) <= 4000, 'a long answer is split over messages within the text budget');
check(! str_contains(text($all[0]), 'civ:') && str_contains(text($all[2]), 'civ:o:ask:') && str_contains(text($all[2]), 'Part 3 of 3') && str_contains(text($all[2]), 'Follow-up 2'), 'buttons and the follow-up note go on the last part');
check(implode('', array_map(fn ($p) => str_replace([' ', "\n"], '', $p), Reply::split($longAnswer, 3000))) === str_replace([' ', "\n"], '', $longAnswer), 'splitting keeps every word');

check(! isset(end($seen)['staff']), 'player questions never carry the staff flag');

// /civstaff code: the same Help for staff, which may search master's source.
$code = new Ask($help, null, true);
check($code->path() === ['code'] && $code->tier() === Tier::Admin && Registry::root($code) === Registry::STAFF_ROOT, '/civstaff code is for Admin and up');
$staffCard = text(settle_($code->run(new Invocation(Invocation::SOURCE_SLASH, $me, null, ['question' => 'Where is smelting?']))));
check(end($seen)['staff'] === true, 'staff questions ask for source search');
preg_match('/civ:o:code:(c[0-9a-f]{10})/', $staffCard, $sm);
check(isset($sm[1]) && str_contains($staffCard, 'Ask about the code') && str_contains($staffCard, '"civ:p:code:'.$sm[1].'"') && str_contains($staffCard, 'Share in this channel'), 'staff cards offer a follow-up and a share of this conversation');

// Router-level tests for /civstaff code share and follow-up modal flows.
final class HelpFixtureInteraction extends Interaction
{
    public array $props = [];
    public array $raw = [];
    public array $calls = [];
    public function __isset(string $name): bool { return isset($this->props[$name]); }
    public function __get(string $name) { return $this->props[$name] ?? null; }
    public function getRawAttributes(): array { return $this->raw; }
    public function acknowledge(): PromiseInterface { $this->calls[] = ['ack']; return resolve(null); }
    public function acknowledgeWithResponse(bool $ephemeral = false): PromiseInterface { $this->calls[] = ['ackResponse', $ephemeral]; return resolve(null); }
    public function updateOriginalResponse(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['edit', json_decode(json_encode($builder), true)]; return resolve(null); }
    public function updateMessage(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['update', json_decode(json_encode($builder), true)]; return resolve(null); }
    public function respondWithMessage(MessageBuilder|string $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['respond', json_decode(json_encode($builder), true), $ephemeral]; return resolve(null); }
    public function sendFollowUpMessage(MessageBuilder $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['followup', json_decode(json_encode($builder), true), $ephemeral]; return resolve(null); }
    public function showModal(string $title, string $custom_id, $components, ?callable $submit = null): PromiseInterface { $this->calls[] = ['modal', $title, $custom_id, json_decode(json_encode($components), true)]; return resolve(null); }
}
$makeMember = static function (string $id): Member {
    $m = (new ReflectionClass(Member::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(Member::class, 'attributes'))->setValue($m, ['id' => $id, 'roles' => []]);

    return $m;
};
$makeInteraction = static function (int $type, string $customId, string $userId, int $flags = 64 | 32768, array $components = []) use ($makeMember): HelpFixtureInteraction {
    $i = (new ReflectionClass(HelpFixtureInteraction::class))->newInstanceWithoutConstructor();
    $member = $makeMember($userId);
    $i->props = [
        'type' => $type,
        'member' => $member,
        'user' => (object) ['id' => $userId],
        'message' => (object) ['flags' => $flags],
        'data' => (object) ['custom_id' => $customId, 'components' => $components],
    ];
    $i->raw = ['member' => $member];

    return $i;
};
$adminId = $me;
$otherAdminId = '333333333333333333';
$playerId = $other;
$routerService = new CommandService(fn (Member $m): bool => in_array((string) $m->id, [$adminId, $otherAdminId], true), ['help' => $help]);
$reply = fn (array $r) => ['id' => $r['id'], 'status' => 'ok', 'answer' => 'Smelting is in `code/game/objects/items/smelting.dm`.'];

// Seed a /civstaff code conversation via handleSlash so it lives inside the router's Ask instance.
$slashCode = $makeInteraction(Interaction::TYPE_APPLICATION_COMMAND, '', $adminId);
$slashCode->props['data'] = (object) ['options' => [(object) ['type' => 1, 'name' => 'code', 'options' => [(object) ['type' => 3, 'name' => 'question', 'value' => 'Where is smelting?']]]]];
settle_($routerService->router->handleSlash($slashCode, $routerService->registry->get('code')));
$initialJson = json_encode($slashCode->calls[1][1] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
preg_match('/civ:o:code:(c[0-9a-f]{10})/', $initialJson, $rsm);
$staffConv = $rsm[1] ?? '';
check($staffConv !== '' && str_contains($initialJson, '"civ:p:code:'.$staffConv.'"'), 'routed /civstaff code card exposes both follow-up and share ids');

// Staff share flow: Admin asker posts publicly with credit, no buttons, no pings, and no worker re-query.
$askedBeforeShare = count($seen);
$shareOk = $makeInteraction(Interaction::TYPE_MESSAGE_COMPONENT, "civ:p:code:$staffConv", $adminId);
settle_($routerService->router->handle($shareOk));
$sharePayload = json_encode($shareOk->calls[1][1] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check($shareOk->calls[0] === ['ackResponse', false] && $shareOk->calls[1][0] === 'edit', 'staff share acknowledges publicly and edits the public response');
check(str_contains($sharePayload, 'Ask about the code') && str_contains($sharePayload, "-# Shared by <@$adminId>") && str_contains($sharePayload, '"parse":[]') && ! str_contains($sharePayload, 'civ:'), 'staff share posts the card with credit, no pings, and no buttons');
check(count($seen) === $askedBeforeShare, 'staff share reposts the kept answer without querying the worker again');

// Staff share negative controls: non-admin and another admin are refused without querying the worker.
$shareNonAdmin = $makeInteraction(Interaction::TYPE_MESSAGE_COMPONENT, "civ:p:code:$staffConv", $playerId);
settle_($routerService->router->handle($shareNonAdmin));
check($shareNonAdmin->calls[0][0] === 'update' && str_contains(json_encode($shareNonAdmin->calls[0][1]), 'available to you') && count($seen) === $askedBeforeShare, 'non-admin cannot share a staff code card');
$shareOtherAdmin = $makeInteraction(Interaction::TYPE_MESSAGE_COMPONENT, "civ:p:code:$staffConv", $otherAdminId);
settle_($routerService->router->handle($shareOtherAdmin));
check($shareOtherAdmin->calls[0] === ['ackResponse', false] && str_contains(json_encode($shareOtherAdmin->calls[1][1]), "isn't kept") && count($seen) === $askedBeforeShare, 'another admin cannot share someone else\'s staff code card');

// Staff follow-up open flow: opens a Label-wrapped modal with custom_id civ:f:code:<id>.
$openFollow = $makeInteraction(Interaction::TYPE_MESSAGE_COMPONENT, "civ:o:code:$staffConv", $adminId);
settle_($routerService->router->handle($openFollow));
check($openFollow->calls[0][0] === 'modal' && $openFollow->calls[0][1] === 'Ask about the code' && $openFollow->calls[0][2] === "civ:f:code:$staffConv", 'clicking Ask a follow-up opens the staff modal carrying the conversation id');
check(($openFollow->calls[0][3][0]['type'] ?? null) === 18 && ($openFollow->calls[0][3][0]['component']['type'] ?? null) === 4 && ($openFollow->calls[0][3][0]['component']['custom_id'] ?? null) === 'question', 'the follow-up modal wraps a question TextInput in a Label');

// Staff follow-up submit flow: acknowledges with thinking state (not DEFERRED_UPDATE_MESSAGE) and sends a new ephemeral card.
$labelPayload = [(object) ['type' => 18, 'component' => (object) ['type' => 4, 'custom_id' => 'question', 'value' => 'And bronze?']]];
$submitFollow = $makeInteraction(Interaction::TYPE_MODAL_SUBMIT, "civ:f:code:$staffConv", $adminId, 64 | 32768, $labelPayload);
settle_($routerService->router->handle($submitFollow));
$followJson = json_encode($submitFollow->calls[1][1] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check($submitFollow->calls[0] === ['ackResponse', true] && $submitFollow->calls[1][0] === 'edit', 'follow-up modal submit uses ephemeral deferred response (thinking state) instead of silent update ack');
check(end($seen)['staff'] === true && (end($seen)['conversation']['turns'][0]['question'] ?? null) === 'Where is smelting?', 'follow-up modal submit carries the prior turn and staff flag');
check(str_contains($followJson, 'Follow-up 2 in this conversation.') && str_contains($followJson, "civ:o:code:$staffConv") && str_contains($followJson, '"civ:p:code:'.$staffConv.'"'), 'follow-up modal reply keeps the conversation with follow-up and share buttons');

// Follow-up submit negative controls: permission denial and invalid input respond ephemerally instead of overwriting the source card.
$deniedFollow = $makeInteraction(Interaction::TYPE_MODAL_SUBMIT, "civ:f:code:$staffConv", $playerId, 64 | 32768, $labelPayload);
settle_($routerService->router->handle($deniedFollow));
check($deniedFollow->calls[0][0] === 'respond' && ($deniedFollow->calls[0][2] ?? null) === true && str_contains(json_encode($deniedFollow->calls[0][1]), 'available to you'), 'permission-denied follow-up submit replies with a new ephemeral error instead of updating the source card');
$tooLongPayload = [(object) ['type' => 18, 'component' => (object) ['type' => 4, 'custom_id' => 'question', 'value' => str_repeat('q', 501)]]];
$invalidFollow = $makeInteraction(Interaction::TYPE_MODAL_SUBMIT, "civ:f:code:$staffConv", $adminId, 64 | 32768, $tooLongPayload);
settle_($routerService->router->handle($invalidFollow));
check($invalidFollow->calls[0][0] === 'respond' && ($invalidFollow->calls[0][2] ?? null) === true, 'invalid follow-up submit replies with a new ephemeral error instead of updating the source card');

$reply = fn (array $r) => ['id' => $r['id'], 'status' => 'busy', 'retry_seconds' => 5];
check(str_contains(text(settle_($ask->run(new Invocation(Invocation::SOURCE_SLASH, $other, null, ['question' => 'Busy?'])))), 'Help is busy. Try again in 5 seconds.'), 'failures become an error card');

// Follow-up forms and the repost.
check(CustomId::decode('civ:o:ask:c0123456789') === ['kind' => 'open', 'key' => 'ask', 'value' => 'c0123456789'], 'follow-up buttons decode');
check(CustomId::decode(CustomId::form('ask', 'c0123456789')) === ['kind' => 'form', 'key' => 'ask', 'value' => 'c0123456789'] && CustomId::decode(CustomId::form('ask')) === ['kind' => 'form', 'key' => 'ask'], 'forms carry the conversation, and plain forms still decode');
check(CustomId::decode(CustomId::repost('ask')) === ['kind' => 'repost', 'key' => 'ask'] && CustomId::decode('civ:x:ask:1') === null, 'share buttons decode');
$received = json_decode(json_encode($card->toMessage()), true)['components'];
check(Router::cardTexts($received) === ["## Ask for Help\n> How do I make bronze?", "**Bronze** is copper and tin.\n- Smelt both"], 'a repost copies the card text and leaves out buttons');
$gateway = json_decode(json_encode(['id' => '1', 'components' => $received]));
check(Router::cardTexts(Router::messageComponents($gateway)) === Router::cardTexts($received), 'a repost reads the message as the gateway decodes it (objects)');
check(Router::cardTexts(Router::messageComponents(['components' => $received])) === Router::cardTexts($received) && Router::messageComponents(null) === [], 'a repost reads an array message, and no message gives no text');
check(Router::cardTexts([['type' => 17, 'components' => [['type' => 10, 'content' => "Shown\n-# Only you see this."], ['type' => 10, 'content' => '-# note']]]]) === ['Shown'], 'a repost leaves out -# notes');

// Registration.
$service = new CommandService(fn () => true, ['help' => $help]);
$schema = $service->registry->schema(Registry::ROOT);
$option = array_values(array_filter($schema['options'], fn (array $o) => $o['name'] === 'ask'))[0] ?? null;
check($option !== null && $option['options'][0]['name'] === 'question' && $option['options'][0]['max_length'] === 500, '/civ ask takes one question of up to 500 characters');
check(Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, 'the /civ schema stays within budget');
check(! in_array('ask', array_column((new CommandService(fn () => true))->registry->schema(Registry::ROOT)['options'], 'name'), true), 'without the service there is no /civ ask');
$probe = new PlayerHelp(Loop::get(), fn () => [], $spool);
new CommandService(fn () => true, ['help' => $probe, 'status' => fn () => null]);
$names = array_column(settle_($probe->context())['commands'], 'command');
check(in_array('/civ ask', $names, true) && in_array('/civ ping', $names, true), 'Help is told the public /civ commands');
check(! in_array('/civ menu', $names, true) && ! array_filter($names, fn ($n) => str_starts_with($n, '/civstaff')), 'never the menu or staff commands');

Loop::cancelTimer($worker);
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($root);
echo "PASS player help: worker discovery, spool files, privacy, history, refusals, timeouts, card, follow-up, share and schema\n";
