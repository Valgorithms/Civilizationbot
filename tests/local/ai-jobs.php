<?php
declare(strict_types=1);

// AI jobs from Discord: slot discovery (Gaia first, account errors stop),
// the ai_request/ai_result poll, and the /civ ai cards, menu and workshop form.
// Temporary files and an injected socket double only: no bot bootstrap,
// Discord, network or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\AiOrder;
use Civ13\Command\Actions\AiRun;
use Civ13\Command\Actions\AiView;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\World\AgentBridge;
use Civ13\World\AgentBridgeError;
use Civ13\World\AiJobs;
use Civ13\World\WorkBoards;
use Civ13\World\WorldStatus;
use React\EventLoop\Loop;

use function React\Promise\resolve;

require __DIR__.'/fixtures/bridge-doubles.php';

$root = sys_get_temp_dir().'/civ-ai-jobs-'.bin2hex(random_bytes(4));
mkdir($root, 0777, true);
$token = str_repeat('cd', 24);
file_put_contents("$root/".AgentBridge::TOKEN_FILE, $token);
$region = fn (string $name, string $state, int $port) => ['state' => $state, 'kind' => 'SURFACE', 'name' => $name, 'port' => $port];
file_put_contents("$root/".WorldStatus::FILE, json_encode(['schema' => 1, 'sampled_at' => time() - 5, 'status' => ['mainland' => 'gaia', 'regions' => [
    'europe' => $region('Europe', 'awake', 42002), 'gaia' => $region('Gaia', 'awake', 42001),
]]]));

$me = '111111111111111111';
$slots = [['slot' => 1, 'name' => 'Ada <i>', 'active' => true, 'return_wait' => 0], ['slot' => 2, 'name' => 'Bo', 'active' => false, 'return_wait' => 1500], ['slot' => 3, 'name' => null, 'active' => false, 'return_wait' => 0]];
// BYOND's json_encode writes DM TRUE/FALSE as 1/0, not JSON booleans.
$byondSlots = array_map(fn (array $row): array => ['active' => $row['active'] ? 1 : 0] + $row, $slots);
$gaia = ['starts' => true, 'polls' => 0, 'done_after' => 2, 'outcome' => ['state' => 'ASSIGNED', 'message' => 'The character\'s home accepted the AI job.']];
$connector = new FakeConnector();
$connector->ports[42001] = function (array $q) use (&$gaia, $byondSlots, $me) {
    return match ($q['action']) {
        'ai_slots' => $q['args']['discord'] === $me ? json_encode(['ok' => 1, 'result' => ['slots' => $byondSlots, 'jobs' => 1, 'starts' => $gaia['starts'] ? 1 : 0]]) : json_encode(['ok' => 0, 'error' => 'not_found', 'detail' => 'No BYOND key is verified to this Discord account. Use Verify Discord in game first.']),
        'ai_request' => $q['args']['slot'] === 1 ? json_encode(['ok' => 0, 'error' => 'refused', 'detail' => 'That is the character you play now. AI jobs are for your other characters.']) : json_encode(['ok' => 1, 'result' => ['job' => '7', 'label' => 'ai:'.$q['args']['job'], 'done' => 0]]),
        'ai_result' => ++$gaia['polls'] >= $gaia['done_after'] ? json_encode(['ok' => 1, 'result' => ['job' => '7', 'done' => 1, 'result' => $gaia['outcome']]]) : json_encode(['ok' => 1, 'result' => ['job' => '7', 'done' => 0]]),
    };
};
$connector->ports[42002] = fn (array $q) => json_encode(['ok' => 1, 'result' => ['slots' => $byondSlots, 'jobs' => 1, 'starts' => 1]]);
$bridge = new AgentBridge(Loop::get(), $connector, fn () => resolve($root), 1.0);
$jobs = new AiJobs($bridge, 0.01, 0.5);
$slash = fn (array $args = []) => new Invocation(Invocation::SOURCE_SLASH, $me, null, $args);

// Discovery.
check(array_keys(AiJobs::ordered(['europe' => 1, 'gaia' => 2, 'asia' => 3])) === ['gaia', 'europe', 'asia'], 'Gaia is asked first');
$found = settle($jobs->slots($me));
check($found['port'] === 42001 && $found['starts'] && count($found['slots']) === 3 && $connector->requests[0]['port'] === 42001, 'slots come from Gaia when it can start jobs');
check(AiJobs::rows([['slot' => 9], 'x', ['slot' => 2, 'name' => '', 'active' => 0], ['slot' => 3, 'active' => 1, 'return_wait' => 5], ['slot' => 4, 'active' => true]]) === [
    ['slot' => 2, 'name' => null, 'active' => false, 'return_wait' => 0],
    ['slot' => 3, 'name' => null, 'active' => true, 'return_wait' => 5],
    ['slot' => 4, 'name' => null, 'active' => true, 'return_wait' => 0],
], 'malformed slot rows are dropped and BYOND 1/0 booleans are read as flags');
$gaia['starts'] = false;
check(settle($jobs->slots($me))['port'] === 42002, 'a land that can start jobs is preferred when Gaia cannot');
$gaia['starts'] = true;
$before = count($connector->requests);
$unlinked = rejected($jobs->slots('222222222222222222'));
check($unlinked instanceof AgentBridgeError && $unlinked->code_name === 'not_found' && count($connector->requests) === $before + 1, 'an account problem stops at the first land');
unset($connector->ports[42001]);
check(settle($jobs->slots($me))['port'] === 42002, 'a silent Gaia passes to the next land');

// Restore Gaia.
$connector->ports[42001] = function (array $q) use (&$gaia, $byondSlots, $me) {
    return match ($q['action']) {
        'ai_slots' => json_encode(['ok' => 1, 'result' => ['slots' => $byondSlots, 'jobs' => 1, 'starts' => $gaia['starts'] ? 1 : 0]]),
        'ai_request' => $q['args']['slot'] === 1 ? json_encode(['ok' => 0, 'error' => 'refused', 'detail' => 'That is the character you play now. AI jobs are for your other characters.']) : json_encode(['ok' => 1, 'result' => ['job' => '7', 'label' => 'ai:'.$q['args']['job'], 'done' => 0]]),
        'ai_result' => ++$gaia['polls'] >= $gaia['done_after'] ? json_encode(['ok' => 1, 'result' => ['job' => '7', 'done' => 1, 'result' => $gaia['outcome']]]) : json_encode(['ok' => 1, 'result' => ['job' => '7', 'done' => 0]]),
    };
};

// Requests and polling.
check(rejected($jobs->request($me, 2, 'gather_flint')) instanceof InvalidArgumentException, 'the flint test job is never sent');
$outcome = settle($jobs->request($me, 2, 'study'));
$sent = array_values(array_filter($connector->requests, fn ($r) => $r['action'] === 'ai_request'));
check($outcome === $gaia['outcome'] && end($sent)['args'] === ['discord' => $me, 'slot' => 2, 'job' => 'study'] && $gaia['polls'] >= 2, 'a request polls ai_result until the home answers');
$gaia['polls'] = 0;
$gaia['done_after'] = 1000;
$late = settle($jobs->request($me, 2, 'status'));
check($late['state'] === 'UNCONFIRMED' && str_contains($late['message'], 'Check the AI job'), 'a home that never answers in time is reported as unconfirmed');
$gaia['done_after'] = 1;
check(settle($jobs->request($me, 3, 'bricks', 4)) && end($connector->requests)['action'] === 'ai_result', 'workshop orders carry their quantity');
$bricks = array_values(array_filter($connector->requests, fn ($r) => $r['action'] === 'ai_request'));
check(end($bricks)['args'] === ['discord' => $me, 'slot' => 3, 'job' => 'bricks', 'quantity' => 4], 'the quantity reaches the game exactly');
check(AiJobs::outcome(['done' => true, 'result' => ['state' => 'OFFLINE', 'message' => str_repeat('m', 2000)]])['state'] === 'OFFLINE' && mb_strlen(AiJobs::outcome(['result' => ['message' => str_repeat('m', 2000)]])['message']) === 1000, 'outcomes are bounded');

// Cards.
$view = new AiView($jobs);
$card = text(settle($view->run($slash())));
check(str_contains($card, 'played now') && str_contains($card, 'Ada \\\\<i\\\\>') && ! str_contains($card, '<i>'), 'the played character is marked and names are escaped');
check(str_contains($card, 'Bo (character 2)') && str_contains($card, '25 min') && str_contains($card, 'Character 3'), 'other characters show their name and return wait');
check(str_contains($card, '"status-2"') && str_contains($card, '"study-3"') && ! str_contains($card, '-1"') && ! str_contains($card, 'flint'), 'each other character gets a job menu, never the played one or flint');
check(str_contains($card, CustomId::run(AiOrder::KEY)) && str_contains($card, CustomId::pick(AiRun::KEY)), 'the card offers the workshop form and the job menu');
foreach ([Invocation::SOURCE_PREFIX, Invocation::SOURCE_SHARE] as $source) {
    $before = count($connector->requests);
    check(str_contains(text(settle($view->run(new Invocation($source, $me, null)))), 'private') && count($connector->requests) === $before, "a $source reply never reads AI jobs");
}
$noStart = AiView::card(['slots' => $byondSlots, 'jobs' => 1, 'starts' => 0]);
check(! str_contains(text($noStart), '"study-2"') && str_contains(text($noStart), '"reclaim-2"') && ! str_contains(text($noStart), CustomId::run(AiOrder::KEY)), 'without a land that can start jobs only check and reclaim are offered');
check(str_contains(text(AiView::card(['slots' => [$byondSlots[0]], 'jobs' => 1, 'starts' => 1])), 'no other unlocked characters'), 'one character gets an explanation');

// Running from the menu and from the slash form.
$run = new AiRun($jobs);
$picked = text(settle($run->run(new Invocation(Invocation::SOURCE_HUB, $me, null, ['value' => 'faction_work-2']))));
$sent = array_values(array_filter($connector->requests, fn ($r) => $r['action'] === 'ai_request'));
check(end($sent)['args'] === ['discord' => $me, 'slot' => 2, 'job' => 'faction_work'] && str_contains($picked, 'home accepted') && str_contains($picked, 'AI jobs'), 'the menu sends the picked job and shows the answer on a fresh card');
check(str_contains(text(settle($run->run($slash(['slot' => 1, 'job' => 'status'])))), 'character you play now'), "the game's refusal is shown");
check(str_contains(text(settle($run->run($slash(['slot' => 5, 'job' => 'status'])))), 'slot from 1 to 4'), 'a bad slot never reaches the game');
check(str_contains(text(settle($run->run(new Invocation(Invocation::SOURCE_HUB, $me, null, ['value' => 'gather_flint-2'])))), 'Choose a character'), 'a forged menu value is refused');

$order = new AiOrder($jobs);
check(count($order->params()) <= 5, 'the workshop form fits one modal');
check(str_contains(text(settle($order->run($slash(['slot' => 2, 'job' => 'bricks', 'quantity' => 3])))), 'even number'), 'odd bricks are refused before the game');
check(str_contains(text(settle($order->run($slash(['slot' => 2, 'job' => 'wood', 'quantity' => 41])))), '1 to 40'), 'too many logs are refused before the game');
$wood = text(settle($order->run($slash(['slot' => 2, 'job' => 'wood', 'quantity' => 12]))));
$sent = array_values(array_filter($connector->requests, fn ($r) => $r['action'] === 'ai_request'));
check(end($sent)['args'] === ['discord' => $me, 'slot' => 2, 'job' => 'wood', 'quantity' => 12] && str_contains($wood, 'home accepted'), 'a wood order is sent with its stock target');
$down = new AiJobs(new AgentBridge(Loop::get(), new FakeConnector(), fn () => resolve($root), 0.2), 0.01, 0.2);
check(str_contains(text(settle((new AiView($down))->run($slash()))), "didn't answer"), 'no awake land answering is explained');

// Review follow-ups: one menu per card, route choice, and uncertain outcomes.
check(substr_count($card, CustomId::pick(AiRun::KEY)) === 1, 'every character shares one job menu, so custom ids stay unique');
$route = new FakeConnector();
$route->ports[42001] = fn (array $q) => json_encode(['ok' => 1, 'result' => ['slots' => $byondSlots, 'jobs' => 1, 'starts' => 0]]);
$route->ports[42002] = fn (array $q) => json_encode(['ok' => 1, 'result' => ['slots' => $byondSlots, 'jobs' => 0, 'starts' => 0]]);
$routed = new AiJobs(new AgentBridge(Loop::get(), $route, fn () => resolve($root), 0.5), 0.01, 0.3);
check(settle($routed->slots($me))['port'] === 42001, "a later land without job access never replaces Gaia's usable route");
$route->ports[42001] = fn (array $q) => $q['action'] === 'ai_slots' ? json_encode(['ok' => 1, 'result' => ['slots' => $byondSlots, 'jobs' => 1, 'starts' => 1]]) : null;
$lost = settle($routed->request($me, 2, 'study'));
check($lost['state'] === 'UNCONFIRMED' && str_contains($lost['message'], 'Check the AI job'), 'a lost reply to the request is unconfirmed, never a retry prompt');
$route->ports[42001] = fn (array $q) => match ($q['action']) {
    'ai_slots' => json_encode(['ok' => 1, 'result' => ['slots' => $byondSlots, 'jobs' => 1, 'starts' => 1]]),
    'ai_request' => json_encode(['ok' => 1, 'result' => ['job' => '9', 'done' => 0]]),
    'ai_result' => json_encode(['ok' => 0, 'error' => 'not_found', 'detail' => 'no such job']),
};
check(settle($routed->request($me, 2, 'study'))['state'] === 'UNCONFIRMED', 'an accepted job that cannot be watched stays unconfirmed');
$route->ports[42001] = fn (array $q) => match ($q['action']) {
    'ai_slots' => json_encode(['ok' => 1, 'result' => ['slots' => $byondSlots, 'jobs' => 1, 'starts' => 1]]),
    'ai_request' => json_encode(['ok' => 1, 'result' => ['job' => '9', 'done' => 0]]),
    'ai_result' => null, // every poll hangs until the bridge times out
};
$started = microtime(true);
$hung = settle($routed->request($me, 2, 'study'));
check($hung['state'] === 'UNCONFIRMED' && microtime(true) - $started < 0.5 + 0.3 + 0.2, 'the wait ends on its own timer even while a poll hangs');

// Registration and schema budget with every real /civ command.
$service = new CommandService(fn () => true, ['status' => fn () => null, 'lookup' => fn () => null, 'characters' => fn () => resolve([]), 'world' => fn () => resolve(null), 'boards' => new WorkBoards($bridge), 'ai' => $jobs]);
$schema = $service->registry->schema(Registry::ROOT);
$ai = array_values(array_filter($schema['options'], fn (array $o) => $o['name'] === 'ai'))[0] ?? null;
check($ai !== null && $ai['type'] === 2 && array_column($ai['options'], 'name') === ['view', 'run', 'order'], '/civ ai is a group with view, run and order');
check(Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, 'the /civ schema stays within budget');

array_map('unlink', glob("$root/*"));
rmdir($root);
echo "PASS AI jobs: discovery, requests and polling, cards, menu, workshop form, privacy and schema\n";
