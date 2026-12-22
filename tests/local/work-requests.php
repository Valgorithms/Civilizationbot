<?php
declare(strict_types=1);

// Requests waiting for a leader's approval: /civ orders requests, its Approve
// and Decline buttons, and the same buttons on a notice. Temporary files and an
// injected socket double only: no bot bootstrap, Discord, network or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\WorkRequests;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\World\AgentBridge;
use Civ13\World\AgentBridgeError;
use Civ13\World\Notices;
use Civ13\World\WorkBoards;
use Civ13\World\WorldStatus;
use React\EventLoop\Loop;

use function React\Promise\resolve;

require __DIR__.'/fixtures/bridge-doubles.php';

$root = sys_get_temp_dir().'/civ-work-requests-'.bin2hex(random_bytes(4));
mkdir($root, 0777, true);
file_put_contents("$root/".AgentBridge::TOKEN_FILE, str_repeat('ab', 24));
$region = fn (string $name, string $state, int $port) => ['state' => $state, 'kind' => 'SURFACE', 'name' => $name, 'port' => $port];
file_put_contents("$root/".WorldStatus::FILE, json_encode(['schema' => 1, 'sampled_at' => time() - 5, 'status' => ['mainland' => 'gaia', 'regions' => [
    'gaia' => $region('Gaia', 'awake', 41001), 'mediterranean' => $region('Mediterranean', 'awake', 41002), 'asia' => $region('Asia', 'awake', 41003),
    'europe' => $region('Europe', 'awake', 41004), 'oceania' => $region('Oceania', 'asleep', 41005),
]]]));
$leader = '111111111111111111';
$member = '222222222222222222';
$request = fn (string $id, string $name, int $wanted = 1) => ['id' => $id, 'name' => $name, 'what' => 'workshop', 'wanted' => $wanted, 'text' => 'Waiting for approval. Proposed by Bo <b>.'];
$waiting = ['9b61f56c' => $request('9b61f56c', 'aircraft hangar', 2), '0a0b0c0d' => $request('0a0b0c0d', 'Long house')];
$answers = [];
$connector = new FakeConnector();
$connector->ports[41001] = function (array $q) use (&$waiting, &$answers, $leader) {
    $own = $q['args']['discord'] === $leader;
    if ($q['action'] === 'plans_list') {
        $row = ['slot' => $own ? 1 : 2, 'name' => 'Ada', 'faction' => 'Eagles', 'board' => 1, 'officer' => $own ? 1 : 0, 'requests' => $own ? array_values($waiting) : [], 'more' => 0];

        // The leader's second character leads the same faction: one board, not two.
        return json_encode(['ok' => true, 'result' => ['characters' => $own ? [$row, ['slot' => 3] + $row] : [$row]]]);
    }
    check($q['action'] === 'plans_answer', 'only the two request actions are sent');
    $answers[] = $q['args'];
    if (! $own) {
        return json_encode(['ok' => false, 'error' => 'refused', 'detail' => 'Only the faction leader or an officer who keeps the plans can answer requests.']);
    }
    if (! isset($waiting[$q['args']['plan']])) {
        return json_encode(['ok' => false, 'error' => 'not_found', 'detail' => 'That request is no longer on the board.']);
    }
    $name = $waiting[$q['args']['plan']]['name'];
    unset($waiting[$q['args']['plan']]);

    return json_encode(['ok' => true, 'result' => ['name' => $name, 'answer' => $q['args']['answer']]]);
};
$connector->ports[41002] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => []]]);
$connector->ports[41003] = fn (array $q) => json_encode(['ok' => false, 'error' => 'unknown_action', 'detail' => 'x']); // not updated yet
// Europe never answers: its port is missing from the double.
$bridge = new AgentBridge(Loop::get(), $connector, fn () => resolve($root), 1.0);
$boards = new WorkBoards($bridge, fn () => resolve(['slots' => [['summary' => ['region' => 'oceania']]]]));
$action = new WorkRequests($boards);
$run = fn (string $user, ?string $value = null, string $source = Invocation::SOURCE_HUB) => text(settle($action->run(new Invocation($source, $user, null, $value === null ? [] : ['value' => $value]))));

// Values fit a button for the longest land the game has, and nothing odd parses.
$value = WorkBoards::answerValue('approve', 1, '9b61f56c', 'gaia');
check($value === 'a19b61f56cgaia' && WorkBoards::parseAnswerValue($value) === ['answer' => 'approve', 'slot' => 1, 'ticket' => '9b61f56c', 'region' => 'gaia'], 'an answer round-trips');
check(WorkBoards::answerValue('decline', 4, '9b61f56c', 'mediterranean') !== null, 'the longest land fits');
check(WorkBoards::answerValue('approve', 1, '9b61f56c', str_repeat('r', 20)) === null && WorkBoards::answerValue('approve', 5, '9b61f56c', 'gaia') === null && WorkBoards::answerValue('approve', 1, 'house-ada-1', 'gaia') === null, 'what does not fit makes no button');
check(WorkBoards::parseAnswerValue('x19b61f56cgaia') === null && WorkBoards::parseAnswerValue('a19b61f56c') === null, 'bad values are refused');

// The list.
$card = $run($leader, null, Invocation::SOURCE_SLASH);
check(str_contains($card, 'aircraft hangar × 2') && str_contains($card, 'Long house') && substr_count($card, 'aircraft hangar') === 1, 'each request shows once, though two characters may answer it');
check(str_contains($card, CustomId::act(WorkRequests::KEY, $value)) && str_contains($card, CustomId::act(WorkRequests::KEY, 'd19b61f56cgaia')), 'with Approve and Decline');
check(! str_contains($card, '<b>') || str_contains($card, '\\\\<b\\\\>'), 'game text is escaped');
check(str_contains($card, 'No answer from Europe') && str_contains($card, 'No approvals from Discord yet in Asia'), 'silent and older lands are named apart');
check(str_contains($card, CustomId::act(WorkRequests::KEY, 'w-oceania')), 'a sleeping land can be woken from this card');
check(str_contains($run($member), 'None of your characters') && ! str_contains($run($member), 'Approve"'), 'a plain member gets no buttons');
check(str_contains($run($leader, null, Invocation::SOURCE_PREFIX), 'private') && str_contains($run($leader, null, Invocation::SOURCE_SHARE), 'private'), 'never shown in a channel');

// Answers go to the land as whoever pressed the button.
check(str_contains($run($member, $value), 'Only the faction leader') && isset($waiting['9b61f56c']) && end($answers)['discord'] === $member, "someone else's press is refused by the game");
$done = $run($leader, $value);
check(end($answers) === ['discord' => $leader, 'slot' => 1, 'plan' => '9b61f56c', 'answer' => 'approve'], 'the approval names the caller, slot and request');
check(str_contains($done, 'Approved: aircraft hangar.') && ! str_contains($done, 'aircraft hangar × 2') && str_contains($done, 'Long house'), 'the card says so and drops it');
check(str_contains($run($leader, $value), 'no longer on the board'), 'pressing it again changes nothing');
check(str_contains($run($leader, 'd10a0b0c0dgaia'), 'Declined: Long house') && end($answers)['answer'] === 'decline', 'Decline takes one down');
check(str_contains($run($leader), 'Nothing is waiting for your approval.'), 'an empty board says so');
$count = count($answers);
check(str_contains($run($leader, 'a19b61f56coceania'), "isn't awake, so nothing was changed") && count($answers) === $count, 'a sleeping land is not answered');
check(str_contains($run($leader, 'nonsense'), "isn't valid"), 'an unknown value is refused');
check(str_contains(text(WorkRequests::failure(new AgentBridgeError('timeout', ''))), 'may or may not have gone through') && str_contains(text(WorkRequests::failure(new AgentBridgeError('unknown_action', ''))), 'Nothing was changed'), 'a lost reply is not called a failure');

// A full card stays inside Discord's limits of 4,000 characters and 40 components.
$many = array_map(fn (int $n) => ['id' => sprintf('%08x', $n), 'name' => str_repeat('N', 80), 'what' => str_repeat('w', 40), 'wanted' => 9, 'text' => str_repeat('_', 400)], range(1, 25));
$lands = array_map(fn (int $n) => str_repeat('L', 20)." $n", range(1, 30));
$tree = json_decode(json_encode(WorkRequests::card(['boards' => [['region' => 'gaia', 'land' => 'Gaia', 'slot' => 1, 'faction' => str_repeat('F', 40), 'requests' => $many, 'more' => 3]], 'unreachable' => $lands, 'unsupported' => $lands,
    'sleeping' => array_map(fn (int $n) => ['region' => "land$n", 'land' => "Land $n", 'cold' => false], range(1, 5))], str_repeat('n', 600))->toMessage()), true);
$texts = 0;
array_walk_recursive($tree, function ($v, $k) use (&$texts) { if ($k === 'content' && is_string($v)) { $texts += mb_strlen($v); } });
$components = function (array $list) use (&$components): int { return array_sum(array_map(fn (array $c) => 1 + $components($c['components'] ?? []), $list)); };
// The router adds a row of two buttons under a result.
check($texts <= 4000 && $components($tree['components']) + 3 <= 40 && str_contains(json_encode($tree), '23 more waiting'), "a full card fits: $texts characters, ".$components($tree['components']).' components');

// The notice: opt-in like the rest, with the buttons for its own request.
$sent = [];
$notices = new Notices([$leader => ['plan_waiting' => true]], fn () => null, fn () => [$leader], function (string $id, $message) use (&$sent) { $sent[] = json_encode($message, JSON_UNESCAPED_SLASHES); return resolve(null); }, fn () => 1);
$notice = ['ckey' => "d:$leader", 'kind' => 'plan_waiting', 'text' => 'Bo proposes a plan for Eagles: aircraft hangar. It waits for your approval.', 'slot' => 1, 'plan' => '9b61f56c', 'region' => 'gaia', 'region_name' => 'Gaia', 'land' => 'Gaia'];
check(settle($notices->deliver($notice)) === 1 && str_contains($sent[0], CustomId::act(WorkRequests::KEY, $value)) && str_contains($sent[0], 'Decline') && str_contains($sent[0], CustomId::run(WorkRequests::KEY)), 'the notice carries Approve, Decline and the list');
check(settle($notices->deliver(['plan' => 'house-ada-1', 'text' => 'Two.'] + $notice)) === 1 && ! str_contains($sent[1], 'Decline') && str_contains($sent[1], CustomId::run(WorkRequests::KEY)), 'one that names no request only opens the list');
check(! str_contains(json_encode(Notices::message(Notices::validate(['kind' => 'died'] + $notice))), 'Approve'), 'other notices have no such buttons');

$service = new CommandService(fn () => true, ['boards' => $boards, 'notices' => $notices]);
check($service->registry->get(WorkRequests::KEY) instanceof WorkRequests && Registry::schemaSize($service->registry->schema(Registry::ROOT)) < Registry::SCHEMA_BUDGET, 'the command is registered within the schema budget');

array_map('unlink', glob("$root/*"));
rmdir($root);
echo "PASS work requests: list, approve, decline, refusals, sleeping lands, limits and the notice\n";
