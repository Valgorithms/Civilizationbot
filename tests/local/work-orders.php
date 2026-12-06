<?php
declare(strict_types=1);

// Work orders from Discord: the discordbot bridge's world/Topic framing and
// replies, board gathering across awake lands, and the /civ orders cards,
// post and cancel. Temporary files and an injected socket double only: no bot
// bootstrap, Discord, network or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\WorkOrderCancel;
use Civ13\Command\Actions\WorkOrderPost;
use Civ13\Command\Actions\WorkOrders;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\World\AgentBridge;
use Civ13\World\AgentBridgeError;
use Civ13\World\WorkBoards;
use Civ13\World\WorldStatus;
use Evenement\EventEmitter;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\ConnectorInterface;
use React\Stream\WritableStreamInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

function check(bool $ok, string $label): void { if (! $ok) { throw new RuntimeException("FAIL $label"); } }
function text(object $reply): string { return json_encode(json_decode(json_encode($reply->toMessage()), true), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
function settle(PromiseInterface $promise): mixed
{
    $done = false; $out = null; $error = null;
    $promise->then(function ($v) use (&$out, &$done) { $out = $v; $done = true; }, function ($e) use (&$error, &$done) { $error = $e; $done = true; });
    if (! $done) { Loop::run(); }
    if ($error) { throw $error; }
    if (! $done) { throw new LogicException('promise is still pending'); }
    return $out;
}
function rejected(PromiseInterface $promise): ?Throwable
{
    try { settle($promise); } catch (Throwable $e) { return $e; }
    return null;
}
function packet(string $text): string { $body = "\x06".$text."\x00"; return "\x00\x83".pack('n', strlen($body)).$body; }

/** A loopback socket double: answers each request with the reply the test chose for that port. */
final class FakeConnection extends EventEmitter implements ConnectionInterface
{
    public function __construct(private Closure $answer) {}
    public function write($data): bool { $reply = ($this->answer)($data); Loop::futureTick(function () use ($reply) { foreach (str_split($reply, 7) as $chunk) { $this->emit('data', [$chunk]); } }); return true; }
    public function close(): void {}
    public function end($data = null): void {}
    public function isReadable(): bool { return true; }
    public function isWritable(): bool { return true; }
    public function pause(): void {}
    public function resume(): void {}
    public function pipe(WritableStreamInterface $dest, array $options = []) { return $dest; }
    public function getRemoteAddress(): ?string { return null; }
    public function getLocalAddress(): ?string { return null; }
}
final class FakeConnector implements ConnectorInterface
{
    public array $requests = [];
    /** @var array<int, Closure(array): string> port => reply for the decoded query */
    public array $ports = [];
    public function connect($uri): PromiseInterface
    {
        if (! preg_match('#^tcp://127\.0\.0\.1:(\d+)$#', $uri, $m) || ! isset($this->ports[(int) $m[1]])) {
            return reject(new RuntimeException('refused'));
        }
        $port = (int) $m[1];
        return resolve(new FakeConnection(function (string $data) use ($port) {
            check(str_starts_with($data, "\x00\x83") && unpack('n', substr($data, 2, 2))[1] === strlen($data) - 4 && str_ends_with($data, "\x00"), 'request is a framed world/Topic packet');
            parse_str(substr($data, 10, -1), $query);
            $query['args'] = json_decode($query['args'] ?? 'null', true);
            $this->requests[] = ['port' => $port] + $query;
            return packet(($this->ports[$port])($query));
        }));
    }
}

$root = sys_get_temp_dir().'/civ-work-orders-'.bin2hex(random_bytes(4));
mkdir($root, 0777, true);
$token = str_repeat('ab', 24);
file_put_contents("$root/".AgentBridge::TOKEN_FILE, "$token\n");
$region = fn (string $name, string $state, int $port, string $kind = 'SURFACE') => ['state' => $state, 'kind' => $kind, 'name' => $name, 'port' => $port];
file_put_contents("$root/".WorldStatus::FILE, json_encode(['schema' => 1, 'sampled_at' => time() - 5, 'status' => ['mainland' => 'gaia', 'regions' => [
    'gaia' => $region('Gaia', 'awake', 41001), 'europe' => $region('Europe', 'awake', 41002), 'asia' => $region('Asia', 'cold', 41003),
    'atlantic' => $region('Atlantic Ocean', 'awake', 41004, 'OCEANIC'), 'broken' => $region('Broken', 'awake', 0),
]]]));

// Framing and decoding.
check(AgentBridge::decode("\x00\x83") === false && AgentBridge::decode(substr(packet('hi'), 0, 5)) === false, 'partial replies wait for more bytes');
check(AgentBridge::decode(packet('{"ok":true}')) === '{"ok":true}', 'a string reply decodes');
check(AgentBridge::decode("\x00\x83\x00\x01\x00") === null, 'an empty reply is null');
check(rejected(resolve(null)->then(fn () => AgentBridge::decode("HTTP/1.1"))) instanceof AgentBridgeError, 'a non-Topic reply is refused');
check(array_keys(AgentBridge::awake(json_decode(file_get_contents("$root/".WorldStatus::FILE), true), time())) === ['gaia', 'europe', 'atlantic'], 'only awake regions with a valid port are asked');
check(AgentBridge::awake(['schema' => 1, 'sampled_at' => time() - 600, 'status' => ['regions' => ['gaia' => $region('Gaia', 'awake', 41001)]]], time()) === [], 'a stale snapshot asks no region');

$officerRow = ['slot' => 1, 'name' => 'Ada <b>Reeve</b>', 'faction' => 'Eagles', 'board' => true, 'officer' => true, 'treasury' => 'ready',
    'orders' => [['id' => 3, 'item' => 'logs', 'remaining' => 5, 'pay' => 2, 'coin' => 'copper', 'urgent' => true], ['id' => 4, 'item' => 'iron_ingots', 'remaining' => 2, 'pay' => 1, 'coin' => 'credit', 'urgent' => false]]];
$memberRow = ['slot' => 2, 'name' => 'Bo', 'faction' => 'Wolves', 'board' => true, 'officer' => false, 'orders' => []];
$meta = ['commodities' => ['logs' => 'Logs'], 'currencies' => ['copper' => 'Copper coins'], 'limits' => ['orders' => 8, 'units' => 100, 'unit_pay' => 50]];
$connector = new FakeConnector();
$posted = [];
$connector->ports[41001] = function (array $q) use (&$officerRow, $meta, &$posted, $token) {
    check($q['agent_control'] === '1' && $q['agent'] === AgentBridge::AGENT && $q['token'] === $token, 'the bridge sends its own agent name and token');
    return match ($q['action']) {
        'orders_list' => json_encode(['ok' => true, 'result' => ['characters' => $q['args']['discord'] === '111111111111111111' ? [$officerRow, ['slot' => 3, 'board' => false, 'faction' => null]] : []] + $meta]),
        'orders_post' => (function () use ($q, &$posted) {
            if ($q['args']['quantity'] === 100) {
                return json_encode(['ok' => false, 'error' => 'refused', 'detail' => 'The strongbox does not hold 5000 copper coins.']);
            }
            $posted[] = $q['args'];
            return json_encode(['ok' => true, 'result' => ['id' => 9, 'orders' => []]]);
        })(),
        'orders_cancel' => json_encode(['ok' => true, 'result' => ['orders' => []]]),
    };
};
$connector->ports[41002] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => $q['args']['discord'] === '111111111111111111' ? [$memberRow] : []] + $meta]);
// Atlantic never answers in time: its port is missing from the double, so the connect is refused.
$bridge = new AgentBridge(Loop::get(), $connector, fn () => resolve($root), 1.0);

check(rejected($bridge->call(41001, 'set_var', [])) instanceof InvalidArgumentException, 'only discord_bridge actions are sent');
check(rejected($bridge->call(70000, 'orders_list', [])) instanceof InvalidArgumentException, 'an invalid port is refused');
$reply = settle($bridge->call(41001, 'orders_list', ['discord' => '111111111111111111']));
check($reply['characters'][0]['faction'] === 'Eagles', 'a reply returns the action result');
$refused = rejected($bridge->call(41001, 'orders_post', ['discord' => '111111111111111111', 'slot' => 1, 'quantity' => 100]));
check($refused instanceof AgentBridgeError && $refused->code_name === 'refused' && str_contains($refused->getMessage(), 'strongbox'), "the game's refusal and reason reach the caller");
check(rejected($bridge->call(41009, 'orders_list', ['discord' => '1'])) instanceof AgentBridgeError, 'an unreachable land is a bridge error');

// Unauthorized drops the cached token, so a rotated token file is read again.
$connector->ports[41005] = fn (array $q) => json_encode(['ok' => false, 'error' => 'unauthorized']);
check(rejected($bridge->call(41005, 'orders_list', ['discord' => '1']))?->code_name === 'unauthorized', 'unauthorized is reported');
file_put_contents("$root/".AgentBridge::TOKEN_FILE, str_repeat('cd', 24));
settle($bridge->call(41002, 'orders_list', ['discord' => '1']));
check(end($connector->requests)['token'] === str_repeat('cd', 24), 'a rotated token is reread after unauthorized');
file_put_contents("$root/".AgentBridge::TOKEN_FILE, "$token\n");
$connector->ports[41005] = fn (array $q) => json_encode(['ok' => false, 'error' => 'unauthorized']);
rejected($bridge->call(41005, 'orders_list', ['discord' => '1']));
$noToken = new AgentBridge(Loop::get(), $connector, fn () => resolve(sys_get_temp_dir().'/civ-no-such-root-'.bin2hex(random_bytes(3))), 1.0);
check(rejected($noToken->call(41001, 'orders_list', ['discord' => '1']))?->code_name === 'unconfigured', 'a missing token file is not sent');

// Gathering boards.
$boards = new WorkBoards($bridge);
$found = settle($boards->load('111111111111111111'));
check(count($found['boards']) === 2 && $found['boards'][0]['region'] === 'gaia' && $found['boards'][1]['land'] === 'Europe', 'boards come from every awake land that answers');
check($found['unreachable'] === ['Atlantic Ocean'] && $found['meta']['limits']['units'] === 100, 'a land that does not answer is named, and the form limits are kept');
check(WorkBoards::parseOrderValue(WorkBoards::orderValue($found['boards'][0], 3)) === ['slot' => 1, 'order' => 3, 'region' => 'gaia'], 'cancel values round-trip');
check(WorkBoards::parseOrderValue('5-3-gaia') === null && WorkBoards::parseOrderValue('1-0-gaia') === null && WorkBoards::parseOrderValue('1-3-Gaia!') === null, 'bad cancel values are refused');
$junk = WorkBoards::collect(['gaia' => ['name' => 'Gaia', 'port' => 1]], ['gaia' => ['ok' => true, 'result' => ['characters' => [['slot' => 9, 'board' => true, 'faction' => 'X'], ['slot' => 1, 'board' => true, 'faction' => 'X', 'orders' => [['id' => '1']]]]]]]);
check(count($junk['boards']) === 1 && $junk['boards'][0]['orders'] === [], 'malformed rows and orders are dropped');

// Cards and privacy.
$slash = fn (array $args = []) => new Invocation(Invocation::SOURCE_SLASH, '111111111111111111', null, $args);
$view = new WorkOrders($boards);
$card = text(settle($view->run($slash())));
check(str_contains($card, 'Eagles board · Gaia') && str_contains($card, 'Wolves board · Europe') && str_contains($card, '**#3** 5 × Logs · 2 copper each · **urgent**'), 'the card lists each board and its orders');
check(str_contains($card, 'Iron ingots') && str_contains($card, '1 credit each'), 'research goods and credit pay are readable');
check(str_contains($card, 'Ada \\\\<b\\\\>Reeve\\\\</b\\\\>') && ! str_contains($card, '<b>'), 'game text is escaped');
check(str_contains($card, CustomId::run(WorkOrderPost::KEY)) && str_contains($card, CustomId::pick(WorkOrderCancel::KEY)) && str_contains($card, '1-3-gaia') && ! str_contains($card, '2-'), 'officers get Post and a Cancel menu with only their own orders');
check(str_contains($card, 'No answer from Atlantic Ocean'), 'a silent land is named on the card');
$nobody = text(settle($view->run(new Invocation(Invocation::SOURCE_SLASH, '222222222222222222', null))));
check(str_contains($nobody, 'belongs to a faction with a work board') && ! str_contains($nobody, CustomId::run(WorkOrderPost::KEY)), 'someone with no board gets an explanation and no Post');
foreach ([Invocation::SOURCE_PREFIX, Invocation::SOURCE_SHARE] as $source) {
    $before = count($connector->requests);
    check(str_contains(text(settle($view->run(new Invocation($source, '111111111111111111', null)))), 'private to your faction') && count($connector->requests) === $before, "a $source reply never reads faction orders");
}

// Posting.
$post = new WorkOrderPost($boards);
check(count($post->params()) <= 5, 'the post form fits one modal');
$before = count($connector->requests);
check(str_contains(text(settle($post->run($slash(['good' => 'logs', 'quantity' => 4, 'pay' => 3, 'payment' => 'copper'])))), 'No answer from Atlantic Ocean') && $posted === [], 'a post never picks a board while a land is silent');
check(str_contains(text(settle((new WorkOrderCancel($boards))->run($slash(['order' => 3])))), 'No answer from Atlantic Ocean') && ! in_array('orders_cancel', array_column($connector->requests, 'action'), true), 'a typed cancel never guesses while a land is silent');
$connector->ports[41004] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => []] + $meta]);
$done = text(settle($post->run($slash(['good' => 'logs', 'quantity' => 4, 'pay' => 3, 'payment' => 'copper', 'priority' => 'urgent']))));
check($posted === [['discord' => '111111111111111111', 'slot' => 1, 'commodity' => 'logs', 'quantity' => 4, 'denomination' => 'copper', 'pay' => 3, 'urgent' => true]], 'the post goes to the officer board with exact arguments');
check(str_contains($done, 'Posted order #9') && str_contains($done, 'Eagles board'), 'a posted order is confirmed on a refreshed card');
check(str_contains(text(settle($post->run($slash(['good' => 'logs', 'quantity' => 100, 'pay' => 50, 'payment' => 'copper'])))), 'The board refused: The strongbox does not hold'), "the board's reason is shown");
check(str_contains(text(settle($post->run($slash(['good' => 'gold', 'quantity' => 4, 'pay' => 3, 'payment' => 'copper'])))), 'Choose a good') && count($posted) === 1, 'bad input never reaches the game');
check(str_contains(text(settle($post->run(new Invocation(Invocation::SOURCE_SLASH, '222222222222222222', null, ['good' => 'logs', 'quantity' => 1, 'pay' => 1, 'payment' => 'copper'])))), 'leader or treasurer'), 'a non-officer is told why');
$officerRow2 = $officerRow; // a second officer board in Europe makes posting ambiguous
$connector->ports[41002] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => [['faction' => 'Wolves'] + $officerRow2]] + $meta]);
check(str_contains(text(settle($post->run($slash(['good' => 'logs', 'quantity' => 1, 'pay' => 1, 'payment' => 'copper'])))), 'more than one board') && count($posted) === 1, 'two officer boards are never guessed between');

// Cancelling.
$cancel = new WorkOrderCancel($boards);
$picked = text(settle($cancel->run(new Invocation(Invocation::SOURCE_HUB, '111111111111111111', null, ['value' => '1-3-gaia']))));
$last = array_values(array_filter($connector->requests, fn (array $r) => $r['action'] === 'orders_cancel'));
$last = end($last) ?: [];
check($last['action'] === 'orders_cancel' && $last['port'] === 41001 && $last['args'] === ['discord' => '111111111111111111', 'slot' => 1, 'order' => 3] && str_contains($picked, 'Cancelled order #3'), 'the Cancel menu cancels exactly the picked order');
check(str_contains(text(settle($cancel->run($slash(['order' => 77])))), "isn't open"), 'an unknown order is refused before the game is asked');
check(str_contains(text(settle($cancel->run($slash(['order' => 3])))), 'More than one of your boards'), 'an order number on two boards is not guessed');
check(str_contains(text(settle($cancel->run(new Invocation(Invocation::SOURCE_HUB, '111111111111111111', null, ['value' => '2-3-europe'])))), "isn't open"), 'a picked value must match a board you are an officer on');

// A lost reply is not reported as a refusal: the order may exist.
$connector->ports[41001] = fn (array $q) => $q['action'] === 'orders_list' ? json_encode(['ok' => true, 'result' => ['characters' => [$officerRow]] + $meta]) : null;
$connector->ports[41002] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => []] + $meta]);
$lost = text(settle($post->run($slash(['good' => 'logs', 'quantity' => 4, 'pay' => 3, 'payment' => 'copper']))));
check(str_contains($lost, 'may or may not have gone through') && ! str_contains($lost, 'refused'), 'an unanswered post asks the player to refresh before retrying');
check(str_contains(text(WorkOrders::failure(new AgentBridgeError('unauthorized', 'x'), 'order')), "set up to take orders"), 'a token refusal says nothing was changed');

// Two officers of one player on the same board are one board, not an ambiguity.
$twin = ['slot' => 2, 'name' => 'Cy'] + $officerRow;
$connector->ports[41001] = fn (array $q) => match ($q['action']) {
    'orders_list' => json_encode(['ok' => true, 'result' => ['characters' => [$officerRow, $twin]] + $meta]),
    'orders_cancel' => json_encode(['ok' => true, 'result' => ['orders' => []]]),
};
$twinCancel = text(settle($cancel->run($slash(['order' => 3]))));
check(str_contains($twinCancel, 'Cancelled order #3'), 'two officers on one board cancel without a false ambiguity');

// The card stays inside Discord's 4,000-character text limit.
$many = [];
foreach (range(1, 6) as $n) {
    $many[] = ['region' => "land$n", 'land' => "Land $n", 'port' => 41000 + $n, 'slot' => 1, 'name' => 'Ada', 'faction' => "Faction $n", 'officer' => true, 'treasury' => true,
        'orders' => array_map(fn ($i) => ['id' => $i, 'item' => 'logs', 'remaining' => 100, 'pay' => 50, 'coin' => 'copper', 'urgent' => true], range(1, 40))];
}
$big = WorkOrders::card(['boards' => $many, 'unreachable' => array_map(fn ($i) => str_repeat('L', 20)." $i", range(1, 30)), 'meta' => null], str_repeat('n', 600));
$texts = 0;
$tree = json_decode(json_encode($big->toMessage()), true);
array_walk_recursive($tree, function ($v, $k) use (&$texts) { if ($k === 'content' && is_string($v)) { $texts += mb_strlen($v); } });
check($texts <= 4000 && str_contains(text($big), 'left out to fit'), 'a card with many full boards fits and says what it left out');

// Select values round-trip for the longest region ids and order numbers.
$long = ['slot' => 4, 'region' => str_repeat('r', 24)];
check(WorkBoards::orderValue($long, 999999999) !== null && WorkBoards::parseOrderValue(WorkBoards::orderValue($long, 999999999)) === ['slot' => 4, 'order' => 999999999, 'region' => str_repeat('r', 24)], 'the longest value round-trips');
check(WorkBoards::orderValue($long, 1000000000) === null && CustomId::validPick(WorkBoards::orderValue($long, 3)), 'an order the parser cannot read gets no menu entry, and the router accepts every value it encodes');

// Registration and schema budget with every real /civ command.
$service = new CommandService(fn () => true, ['status' => fn () => null, 'lookup' => fn () => null, 'characters' => fn () => resolve([]), 'world' => fn () => resolve(null), 'boards' => $boards]);
$schema = $service->registry->schema(Registry::ROOT);
$orders = array_values(array_filter($schema['options'], fn (array $o) => $o['name'] === 'orders'))[0] ?? null;
check($orders !== null && $orders['type'] === 2 && array_column($orders['options'], 'name') === ['view', 'post', 'cancel'], '/civ orders is a group with view, post and cancel');
check(Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, 'the /civ schema stays within budget');

array_map('unlink', glob("$root/*"));
rmdir($root);
echo "PASS work orders: bridge framing, token, refusals, board gathering, cards, privacy, post, cancel and schema\n";
