<?php
declare(strict_types=1);

// The Discord view card: lands asked Gaia first (absent passes on, account
// problems stop), parts joined in order, one view at a time, the launcher's
// picture service read from launcher-render.json, its answer checked, and the
// /civ character look and /civstaff look commands. Temporary files and
// injected socket and HTTP doubles only: no bot bootstrap, Discord, network,
// launcher or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\CharacterLook;
use Civ13\Command\Actions\StaffLook;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Tier;
use Civ13\World\AgentBridge;
use Civ13\World\AgentBridgeError;
use Civ13\World\ViewPictures;
use Civ13\World\WorldStatus;
use React\EventLoop\Loop;

use function React\Promise\reject;
use function React\Promise\resolve;

require __DIR__.'/fixtures/bridge-doubles.php';

$root = sys_get_temp_dir().'/civ-view-pictures-'.bin2hex(random_bytes(4));
mkdir($root, 0777, true);
file_put_contents("$root/".AgentBridge::TOKEN_FILE, str_repeat('ef', 24));
$region = fn (string $name, int $port) => ['state' => 'awake', 'kind' => 'SURFACE', 'name' => $name, 'port' => $port];
file_put_contents("$root/".WorldStatus::FILE, json_encode(['schema' => 1, 'sampled_at' => time() - 5, 'status' => ['mainland' => 'gaia', 'regions' => [
    'europe' => $region('Europe', 42002), 'gaia' => $region('Gaia', 42001),
]]]));
$serviceToken = str_repeat('Ab_-', 10);
$announce = fn (array $over = []) => file_put_contents("$root/".ViewPictures::ANNOUNCE_FILE, json_encode($over + ['schema' => 1, 'port' => 50123, 'token' => $serviceToken]));
$announce();

$me = '111111111111111111';
$png = "\x89PNG\r\n\x1a\n".str_repeat("\x01", 20);
$dump = json_encode(['region' => [1, 1, 15, 15, 2], 'icon_size' => 32, 'appearances' => [], 'icons' => [], 'cells' => [], 'note' => 'Æsir ünïcode']);
$pieces = [mb_substr($dump, 0, 40), mb_substr($dump, 40, 40), mb_substr($dump, 80)];
$views = 0;
// A land with the character: parts of $pieces under one view number; without part, a new view.
$land = function (array $q) use (&$views, $pieces, $me) {
    $args = $q['args'];
    if (($args['ckey'] ?? null) === 'someone' && $args['discord'] === $me) {
        return json_encode(['ok' => false, 'error' => 'refused', 'detail' => 'You can only view your own characters.']);
    }
    $part = $args['part'] ?? 1;
    if ($part === 1) {
        ++$views;
    } elseif (($args['view'] ?? null) !== $views) {
        return json_encode(['ok' => false, 'error' => 'view_gone', 'detail' => 'That view was replaced; start again with part 1.']);
    }

    return json_encode(['ok' => true, 'result' => ['view' => $views, 'part' => $part, 'parts' => count($pieces), 'chars' => mb_strlen(implode('', $pieces)), 'text' => $pieces[$part - 1]]
        + ($part === 1 ? ['name' => 'Ada @everyone'] : [])]);
};
$absent = fn (array $q) => json_encode(['ok' => false, 'error' => 'absent', 'detail' => 'No character is being played in this land now.']);
$connector = new FakeConnector();
$connector->ports[42001] = $absent;
$connector->ports[42002] = $land;
$posts = [];
$answer = ['status' => 200, 'type' => 'image/png', 'body' => $png];
$post = function (int $port, string $token, string $body) use (&$posts, &$answer) {
    $posts[] = ['port' => $port, 'token' => $token, 'body' => $body];

    return $answer instanceof Throwable ? reject($answer) : resolve($answer);
};
$bridge = new AgentBridge(Loop::get(), $connector, fn () => resolve($root), 1.0);
$pictures = new ViewPictures($bridge, fn () => resolve($root), $post);

// Checks on what the world and the launcher send back.
check(ViewPictures::service(['schema' => 1, 'port' => 50123, 'token' => $serviceToken]) === ['port' => 50123, 'token' => $serviceToken], 'a good announce file is read');
foreach ([null, [], ['schema' => 2, 'port' => 1, 'token' => $serviceToken], ['schema' => 1, 'port' => 0, 'token' => $serviceToken], ['schema' => 1, 'port' => 70000, 'token' => $serviceToken],
    ['schema' => 1, 'port' => '50123', 'token' => $serviceToken], ['schema' => 1, 'port' => 1, 'token' => 'short'], ['schema' => 1, 'port' => 1, 'token' => str_repeat('a', 40)."\n"]] as $bad) {
    check(ViewPictures::service($bad) === null, 'a bad announce file is ignored: '.json_encode($bad));
}
check(ViewPictures::png($answer) === $png, 'a PNG answer passes');
foreach ([['status' => 200, 'type' => 'application/json', 'body' => $png], ['status' => 200, 'type' => 'image/png', 'body' => 'GIF89a......'], ['status' => 500, 'type' => 'image/png', 'body' => $png],
    ['status' => 200, 'type' => 'image/png', 'body' => "\x89PNG\r\n\x1a\n".str_repeat('x', ViewPictures::MAX_PNG_BYTES)]] as $bad) {
    check(($e = rejected(resolve(null)->then(fn () => ViewPictures::png($bad)))) instanceof AgentBridgeError && $e->code_name === 'no_picture', 'a bad launcher answer is refused');
}
check(str_contains(rejected(resolve(null)->then(fn () => ViewPictures::png(['status' => 503, 'type' => 'application/json', 'body' => '{}'])))->getMessage(), 'busy'), 'a busy launcher says so');
foreach ([null, ['view' => 1, 'part' => 2, 'parts' => 2, 'text' => 'x'], ['view' => 1, 'part' => 1, 'parts' => ViewPictures::MAX_PARTS + 1, 'text' => 'x'], ['view' => 1, 'part' => 1, 'parts' => 1, 'text' => '']] as $bad) {
    check(rejected(resolve(null)->then(fn () => ViewPictures::part($bad, 1, null))) instanceof AgentBridgeError, 'a malformed part is refused');
}
check(rejected(resolve(null)->then(fn () => ViewPictures::part(['view' => 2, 'part' => 2, 'parts' => 3, 'text' => 'x'], 2, ['view' => 1, 'parts' => 3]))) instanceof AgentBridgeError, 'a part of another view is refused');

// The search and the picture.
$seen = settle($pictures->view($me, 2));
$asked = array_map(fn ($r) => [$r['port'], $r['args']], $connector->requests);
check($asked[0] === [42001, ['discord' => $me, 'slot' => 2]] && $asked[1] === [42002, ['discord' => $me, 'slot' => 2]], 'Gaia is asked first and an absent character passes to the next land');
check($asked[2] === [42002, ['discord' => $me, 'part' => 2, 'view' => 1]] && $asked[3] === [42002, ['discord' => $me, 'part' => 3, 'view' => 1]] && count($asked) === 4, 'the rest of the parts come from the land that answered');
check($seen === ['name' => 'Ada @everyone', 'png' => $png], 'the picture and the name come back');
check(count($posts) === 1 && $posts[0]['port'] === 50123 && $posts[0]['token'] === $serviceToken && $posts[0]['body'] === $dump, 'the joined dump goes to the announced launcher port with its token, unchanged');

$connector->requests = [];
$refused = rejected($pictures->view($me, null, 'someone'));
check($refused instanceof AgentBridgeError && $refused->code_name === 'refused' && str_contains($refused->getMessage(), 'own characters'), "the world's refusal is passed on");
$connector->ports[42001] = $land;
$connector->requests = [];
rejected($pictures->view($me, null, 'someone'));
check(count($connector->requests) === 1, 'a refusal stops at the first land');
$connector->ports[42001] = fn (array $q) => json_encode(['ok' => false, 'error' => 'not_found', 'detail' => 'No BYOND key is verified to this Discord account. Use Verify Discord in game first.']);
$connector->requests = [];
$unverified = rejected($pictures->view('222222222222222222'));
check($unverified instanceof AgentBridgeError && str_contains($unverified->getMessage(), 'Verify Discord') && count($connector->requests) === 1, 'an unverified account stops at the first land');
$connector->ports[42001] = $absent;
$connector->ports[42002] = $absent;
$nowhere = rejected($pictures->view($me));
check($nowhere instanceof AgentBridgeError && $nowhere->code_name === 'absent' && str_contains($nowhere->getMessage(), "Your character isn't in a land"), 'no land with the character is explained');
check(str_contains(rejected($pictures->view($me, null, 'bob'))->getMessage(), "That player's character"), 'staff get the same in their words');
unset($connector->ports[42001]);
$connector->ports[42002] = $land;
check(settle($pictures->view($me))['png'] === $png, 'a land that does not answer passes to the next');
$connector->ports[42001] = $absent;

// The launcher side.
unlink("$root/".ViewPictures::ANNOUNCE_FILE);
$off = rejected($pictures->view($me));
check($off instanceof AgentBridgeError && $off->code_name === 'no_picture' && str_contains($off->getMessage(), "isn't running"), 'no announce file means no picture service');
$announce(['token' => 'x']);
check(rejected($pictures->view($me))?->code_name === 'no_picture', 'a broken announce file means no picture service');
$announce();
$answer = new RuntimeException('connection refused 127.0.0.1:50123');
$lost = rejected($pictures->view($me));
check($lost instanceof AgentBridgeError && str_contains($lost->getMessage(), "didn't answer") && ! str_contains($lost->getMessage(), '127.0.0.1'), 'a launcher that does not answer is explained without details');
$answer = ['status' => 200, 'type' => 'image/png', 'body' => $png];

// One view at a time: the world keeps one view per bot while its parts are read.
$connector->requests = [];
$both = \React\Promise\all([$pictures->view($me, 1), $pictures->view($me, 2)]);
$results = settle($both);
$order = array_map(fn ($r) => ($r['args']['slot'] ?? '-').':'.($r['args']['part'] ?? 1), array_values(array_filter($connector->requests, fn ($r) => $r['port'] === 42002)));
check($order === ['1:1', '-:2', '-:3', '2:1', '-:2', '-:3'] && count($results) === 2, 'two views never interleave their parts: '.implode(',', $order));
$connector->ports[42002] = fn (array $q) => json_encode(['ok' => false, 'error' => 'refused', 'detail' => 'no']);
rejected($pictures->view($me));
$connector->ports[42002] = $land;
check(settle($pictures->view($me))['png'] === $png, 'a failed view never blocks the next one');

// /civ character look.
$look = new CharacterLook($pictures, fn () => resolve(['ckey' => 'ada', 'slots' => []]));
$slash = fn (array $args = []) => new Invocation(Invocation::SOURCE_SLASH, $me, null, $args);
check($look->path() === ['character', 'look'] && $look->tier() === Tier::Verified && Registry::root($look) === Registry::ROOT && $look->ephemeral(), '/civ character look is private and for verified players');
$reply = settle($look->run($slash(['slot' => 2])));
$card = text($reply);
check(isset($reply->files()['view.png']) && $reply->files()['view.png'] === $png && str_contains($card, 'attachment://view.png'), 'the card carries the picture');
check(str_contains($card, '## Around Ada') && ! str_contains($card, '@everyone') && str_contains($card, '"allowed_mentions":{"parse":[]}'), 'the name is shown without a mention');
check(str_contains($card, CustomId::act(CharacterLook::KEY, '2')) && ! str_contains($card, 'civ:p:'), 'Refresh keeps the slot and there is no Share button');
check(str_contains(text(settle($look->run($slash()))), CustomId::act(CharacterLook::KEY, 'now')), 'without a slot Refresh asks for the played character');
$connector->requests = [];
settle($look->run(new Invocation(Invocation::SOURCE_HUB, $me, null, ['value' => 'now'])));
check(($connector->requests[0]['args'] ?? null) === ['discord' => $me], 'Refresh without a slot sends none');
check(str_contains(text(settle($look->run($slash(['slot' => 5])))), 'slot from 1 to 4') && str_contains(text(settle($look->run(new Invocation(Invocation::SOURCE_HUB, $me, null, ['value' => '9'])))), 'Around'), 'a bad slot is refused and a forged value falls back to the played character');
foreach ([Invocation::SOURCE_PREFIX, Invocation::SOURCE_SHARE] as $source) {
    $before = count($connector->requests);
    check(str_contains(text(settle($look->run(new Invocation($source, $me, null)))), 'private') && count($connector->requests) === $before, "a $source reply never reads a view");
}
$connector->ports[42002] = $absent;
check(str_contains(text(settle($look->run($slash()))), "Your character isn't in a land"), "the card explains when the character isn't in an awake land");
$connector->ports[42002] = fn (array $q) => json_encode(['ok' => false, 'error' => 'runtime_error', 'detail' => '/datum/agent_control at line 40']);
check(str_contains(text(settle($look->run($slash()))), "didn't answer") && ! str_contains(text(settle($look->run($slash()))), 'line 40'), 'an unexpected game error is not shown');
$connector->ports[42002] = $land;

// /civstaff look.
$staff = new StaffLook($pictures);
check($staff->tier() === Tier::Admin && Registry::root($staff) === Registry::STAFF_ROOT && $staff->ephemeral(), '/civstaff look is for staff roles and private');
$connector->requests = [];
$staffCard = text(settle($staff->run($slash(['player' => 'Some_One 2', 'slot' => 3]))));
check(end($connector->requests)['args'] === ['discord' => $me, 'part' => 3, 'view' => $views] && $connector->requests[0]['args'] === ['discord' => $me, 'slot' => 3, 'ckey' => 'someone2'], 'the key is made a ckey and sent with the slot');
check(str_contains($staffCard, 'Player someone2') && str_contains($staffCard, 'logs it') && str_contains($staffCard, CustomId::act(StaffLook::KEY, 'someone2-3')), 'the staff card names the player and refreshes the same view');
$connector->requests = [];
settle($staff->run(new Invocation(Invocation::SOURCE_HUB, $me, null, ['value' => 'someone2-0'])));
check($connector->requests[0]['args'] === ['discord' => $me, 'ckey' => 'someone2'], 'Refresh with slot 0 asks for the played character');
check(str_contains(text(settle($staff->run($slash(['player' => '!!!'])))), 'BYOND key') && str_contains(text(settle($staff->run($slash(['player' => 'bob', 'slot' => 0])))), 'BYOND key'), 'an empty key or bad slot is refused before the game');
check(! str_contains(text(settle($staff->run($slash(['player' => str_repeat('a', 25)])))), 'civ:a:'), 'a key too long for a button id gets no Refresh');
check(str_contains(text(settle($staff->run($slash(['player' => 'someone'])))), 'own characters'), "the world's staff check is shown when it refuses");

// Registration.
$service = new CommandService(fn () => true, ['characters' => fn () => resolve([]), 'pictures' => $pictures]);
$main = $service->registry->schema(Registry::ROOT);
$character = array_values(array_filter($main['options'], fn (array $o) => $o['name'] === 'character'))[0] ?? null;
check($character !== null && in_array('look', array_column($character['options'], 'name'), true), '/civ character has look');
$staffSchema = $service->registry->schema(Registry::STAFF_ROOT);
check(in_array('look', array_column($staffSchema['options'], 'name'), true), '/civstaff has look');
check(Registry::schemaSize($main) < Registry::SCHEMA_BUDGET && Registry::schemaSize($staffSchema) < Registry::SCHEMA_BUDGET, 'both schemas stay within budget');

array_map('unlink', glob("$root/*"));
rmdir($root);
echo "PASS view pictures: lands in order, parts joined, one view at a time, launcher service checks, /civ character look and /civstaff look\n";
