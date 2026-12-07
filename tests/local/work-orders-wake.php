<?php
declare(strict_types=1);

// Waking a suspended land from /civ orders: the doorman's address and replies,
// which sleeping lands are offered, never starting a land shut down to disk,
// and the Wake buttons on the card. Temporary files and an injected socket
// double only: no bot bootstrap, Discord, network or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\WorkOrders;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\World\AgentBridge;
use Civ13\World\WorkBoards;
use Civ13\World\WorldStatus;
use React\EventLoop\Loop;

use function React\Promise\resolve;

require __DIR__.'/fixtures/bridge-doubles.php';

$root = sys_get_temp_dir().'/civ-orders-wake-'.bin2hex(random_bytes(4));
mkdir($root, 0777, true);
$token = str_repeat('cd', 24);
file_put_contents("$root/".AgentBridge::TOKEN_FILE, "$token\n");
$doorman = 41713;
foreach (['gaia', 'europe', 'asia', 'africa', 'oceania'] as $id) {
    mkdir("$root/$id/config", 0777, true);
    file_put_contents("$root/$id/config/shard_region.json", json_encode(['doorman' => "127.0.0.1:$doorman"]));
}
$region = fn (string $name, string $state, int $port, array $extra = []) => ['state' => $state, 'kind' => 'SURFACE', 'name' => $name, 'port' => $port] + $extra;
$snapshot = ['schema' => 1, 'sampled_at' => time() - 5, 'status' => ['mainland' => 'gaia', 'regions' => [
    'gaia' => $region('Gaia', 'awake', 41001), 'europe' => $region('Europe', 'asleep', 41002), 'asia' => $region('Asia', 'cold', 41003),
    'africa' => $region('Africa', 'asleep', 41005, ['keep_down' => true]), 'oceania' => $region('Oceania', 'asleep', 41006),
]]];
file_put_contents("$root/".WorldStatus::FILE, json_encode($snapshot));

// Pure helpers.
check(AgentBridge::doormanPort(['doorman' => '127.0.0.1:1713']) === 1713, 'a loopback doorman is used');
foreach ([['doorman' => '10.0.0.2:1713'], ['doorman' => '127.0.0.1:0'], ['doorman' => '127.0.0.1:70000'], ['doorman' => 'localhost:1713'], null, 'x'] as $bad) {
    check(AgentBridge::doormanPort($bad) === null, 'a doorman off loopback or malformed is refused: '.json_encode($bad));
}
$sleeping = AgentBridge::sleeping($snapshot, time());
check(array_keys($sleeping) === ['europe', 'asia', 'oceania'], 'sleeping lands skip awake and kept-down ones');
check($sleeping['asia']['cold'] === true && $sleeping['europe']['cold'] === false, 'a land shut down to disk is marked cold');
check(AgentBridge::sleeping(['sampled_at' => time() - 600] + $snapshot, time()) === [], 'a stale snapshot offers no land');
$slots = [1 => ['summary' => ['region' => 'europe']], 2 => ['summary' => ['region' => 'asia']], 3 => ['summary' => ['region' => 'europe']], 4 => ['summary' => ['region' => 'gaia']]];
check(WorkBoards::homesFrom($slots, $sleeping) === [['region' => 'europe', 'land' => 'Europe', 'cold' => false], ['region' => 'asia', 'land' => 'Asia', 'cold' => true]], 'each sleeping land with a character is offered once');
check(WorkBoards::homesFrom([['summary' => 'junk'], []], $sleeping) === [], 'malformed sheets offer nothing');

// The doorman and the lands.
$hosts = ['41002' => 'asleep', '41003' => 'asleep', '41006' => 'asleep'];
$colds = ['41003' => true];
$woke = [];
$connector = new FakeConnector();
$connector->ports[$doorman] = function (array $q) use (&$hosts, &$colds, &$woke) {
    if (isset($q['host_status'])) {
        $instances = [];
        foreach ($hosts as $port => $state) {
            $instances[] = ['port' => (int) $port, 'state' => $state, 'cold' => $colds[$port] ?? false];
        }
        return json_encode(['instances' => $instances]);
    }
    if (isset($q['wake'])) {
        $woke[] = (int) $q['port'];
        if ((int) $q['port'] === 41006) {
            return json_encode(['ok' => false, 'error' => 'low memory']);
        }
        $hosts[$q['port']] = 'waking';
        return json_encode(['ok' => true]);
    }
    return null;
};
$meta = ['commodities' => ['logs' => 'Logs'], 'currencies' => ['copper' => 'Copper coins'], 'limits' => []];
$row = fn (string $faction) => ['slot' => 1, 'name' => 'Ada', 'faction' => $faction, 'board' => true, 'officer' => false, 'orders' => []];
$connector->ports[41001] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => [$row('Eagles')]] + $meta]);
$connector->ports[41002] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => [$row('Wolves')]] + $meta]);
$bridge = new AgentBridge(Loop::get(), $connector, fn () => resolve($root), 1.0);
$characters = fn (string $id) => resolve($id === '111111111111111111' ? ['ckey' => 'ada', 'slots' => [1 => ['summary' => ['region' => 'europe']], 2 => ['summary' => ['region' => 'asia']], 3 => ['summary' => ['region' => 'oceania']]]] : ['ckey' => 'bo', 'slots' => []]);
$boards = new WorkBoards($bridge, $characters, 0.5, 0.05);

check(settle($bridge->hostState('europe', 41002)) === ['state' => 'asleep', 'cold' => false], 'the doorman reports a land');
check(rejected($bridge->hostState('../x', 41002)) instanceof InvalidArgumentException, 'a region id never reaches the file system');
check(rejected($bridge->hostState('gaia', 49999)) instanceof Civ13\World\AgentBridgeError, 'a port the host does not know is refused');

$found = settle($boards->load('111111111111111111'));
check(array_column($found['boards'], 'faction') === ['Eagles'] && array_column($found['sleeping'], 'region') === ['europe', 'asia', 'oceania'], 'boards come from awake lands and sleeping homes are listed');
check(settle($boards->load('222222222222222222'))['sleeping'] === [], 'someone with no character in a sleeping land is offered none');
check(settle((new WorkBoards($bridge))->load('111111111111111111'))['sleeping'] === [], 'without the sheets loader no land is offered');

// Refusals.
check(str_contains(rejected($boards->wake('111111111111111111', 'asia'))->getMessage(), 'shut down, not just asleep') && $woke === [], 'a land shut down to disk is never started');
$colds = [];
$hosts['41003'] = 'stopped';
check(str_contains(rejected($boards->wake('111111111111111111', 'asia'))->getMessage(), 'shut down') && $woke === [], 'a stopped land is never started');
check(str_contains(rejected($boards->wake('222222222222222222', 'europe'))->getMessage(), 'None of your characters') && $woke === [], 'a land with none of your characters is not woken');
check(str_contains(rejected($boards->wake('111111111111111111', 'gaia2'))->getMessage(), "isn't asleep"), 'an unknown land is not woken');
check(settle($boards->wake('111111111111111111', 'gaia'))['awake'] === true && $woke === [], 'an awake land needs no wake');
$low = rejected($boards->wake('111111111111111111', 'oceania'));
check($low instanceof Civ13\World\AgentBridgeError && $low->code_name === 'refused' && str_contains($low->getMessage(), 'memory') && $woke === [41006], "the doorman's refusal reaches the caller");

// Waking: the doorman is asked once, then polled until the land is awake.
$woke = [];
Loop::addTimer(0.12, function () use (&$hosts) { $hosts['41002'] = 'awake'; });
$done = settle($boards->wake('111111111111111111', 'europe'));
check($done['awake'] === true && $done['land'] === 'Europe' && $woke === [41002], 'a suspended land is woken once and polled until awake');
$after = settle($boards->load('111111111111111111'));
check(array_column($after['boards'], 'faction') === ['Eagles', 'Wolves'] && ! in_array('europe', array_column($after['sleeping'], 'region'), true), 'a woken land is asked for boards before the snapshot catches up');

// A land still waking when the wait ends.
$hosts['41006'] = 'waking';
$slow = settle($boards->wake('111111111111111111', 'oceania'));
check($slow['awake'] === false && $slow['region'] === [] && $woke === [41002], 'a land already waking is not asked again and the card says it is still waking');

// The card.
[$line, $buttons] = WorkOrders::sleepingLands([['region' => 'europe', 'land' => 'Europe <b>', 'cold' => false], ['region' => 'asia', 'land' => 'Asia', 'cold' => true]]);
$json = json_encode($buttons);
check(str_contains($line, 'Europe \\<b\\> is asleep') && str_contains($line, 'Asia is shut down. It starts again when someone travels there in game.'), 'sleeping and shut-down lands are explained');
check(str_contains($json, json_encode(CustomId::act(WorkOrders::KEY, 'w-europe'))) && ! str_contains($json, 'w-asia'), 'only a suspended land gets a Wake button');
check(WorkOrders::sleepingLands([]) === [null, null], 'no sleeping land adds nothing');
[, $none] = WorkOrders::sleepingLands([['region' => 'asia', 'land' => 'Asia', 'cold' => true]]);
check($none === null, 'only shut-down lands add no empty button row');

$view = new WorkOrders(new WorkBoards($bridge, $characters, 0.5, 0.05));
$slash = fn (array $args = []) => new Invocation(Invocation::SOURCE_SLASH, '111111111111111111', null, $args);
$card = text(settle($view->run($slash())));
check(str_contains($card, 'Oceania is asleep') && str_contains($card, 'Asia is shut down'), 'the orders card lists sleeping homes');
$hosts['41006'] = 'asleep';
$connector->ports[41006] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => [$row('Owls')]] + $meta]);
$hosts['41006'] = 'asleep';
$connector->ports[$doorman] = (function ($old) use (&$hosts) {
    return function (array $q) use ($old, &$hosts) {
        if (isset($q['wake'])) { $hosts[$q['port']] = 'awake'; return json_encode(['ok' => true]); }
        return $old($q);
    };
})($connector->ports[$doorman]);
$woken = text(settle($view->run($slash(['value' => 'w-oceania']))));
check(str_contains($woken, 'Oceania is awake.') && str_contains($woken, 'Owls board'), 'the Wake button wakes the land and shows its boards');
check(str_contains(text(settle($view->run($slash(['value' => 'w-asia'])))), 'shut down, not just asleep'), 'the Wake button on a shut-down land explains why not');
$before = count($connector->requests);
check(str_contains(text(settle($view->run(new Invocation(Invocation::SOURCE_PREFIX, '111111111111111111', null, ['value' => 'w-oceania'])))), 'private to your faction') && count($connector->requests) === $before, 'a public reply never wakes a land');

array_map('unlink', array_merge(glob("$root/*/config/*") ?: [], glob("$root/*.*") ?: []));
foreach (glob("$root/*/config") ?: [] as $dir) { rmdir($dir); rmdir(dirname($dir)); }
@rmdir($root);
echo "work-orders-wake: ok\n";
