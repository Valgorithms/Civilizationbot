<?php

declare(strict_types=1);

// PS13 Fortress Mode Discord Play offline contract tests:
// - AgentBridge PS13 target discovery (PS13_LOBBY / PS13_FORT), swift=1, JSON object args, BYOND 1/0 booleans
// - FortressPlay summary (live + parked fallback), orders (list/post/cancel + unlinked refusal), look (chunked discord_view + renderer)
// - /civ fortress {list, status, orders, look} Components V2 cards, privacy, schema budget
// - /webhook/fortress/{discord_verify, discord_entry, discord_link, player_notice} routing & X-Webhook-Key auth (including PS13 notice kinds)
// Uses temporary directories and injected doubles only: no bot bootstrap, .env, Discord, network, or game server.

$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);
$loader->addPsr4('Civ14\\', __DIR__.'/../../src/Civ14/', true);

use Civ13\Command\Actions\FortressListAction;
use Civ13\Command\Actions\FortressLook;
use Civ13\Command\Actions\FortressOrders;
use Civ13\Command\Actions\FortressStatus;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Tier;
use Civ13\DiscordEntry;
use Civ13\HttpServiceManager;
use Civ13\InGameVerification;
use Civ13\World\AgentBridge;
use Civ13\World\AgentBridgeError;
use Civ13\World\FortressPlay;
use Civ13\World\Notices;
use Civ13\World\ViewPictures;
use Civ13\World\WorldStatus;
use Discord\Builders\MessageBuilder;
use React\EventLoop\Loop;
use React\Http\Message\ServerRequest;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

require __DIR__.'/fixtures/bridge-doubles.php';

$remove = function (string $dir) use (&$remove): void {
    if (! is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            $path = "$dir/$entry";
            is_dir($path) ? $remove($path) : unlink($path);
        }
    }
    rmdir($dir);
};

$root = sys_get_temp_dir().'/civ-ps13-play-'.bin2hex(random_bytes(4));
$lobby = "$root/lobby";
$store = "$lobby/data/fortresses";
mkdir($store, 0700, true);
$token = str_repeat('ab', 24);
file_put_contents("$root/".AgentBridge::TOKEN_FILE, "$token\n");
$renderToken = str_repeat('Cd_-', 10);
file_put_contents("$root/".ViewPictures::ANNOUNCE_FILE, json_encode(['schema' => 1, 'port' => 50222, 'token' => $renderToken]));

// Seed FortressDirectory with one running, one queued, one parked fortress (BYOND 1/0 booleans).
$seedFort = function (string $id, string $name, string $state, int $queue, int $public = 1) use ($store): void {
    mkdir("$store/$id", 0700, true);
    file_put_contents("$store/$id/fortress.json", json_encode([
        'id' => $id,
        'name' => $name,
        'owner' => 'urist',
        'members' => ['urist', 'bomrek'],
        'whitelist' => ['hiddenkey'],
        'requests' => ['applicant' => 'please'],
        'public' => $public,
        'state' => $state,
        'slot' => $state === 'running' ? 1 : 0,
        'queue_number' => $queue,
        'created' => '2026-12-20 12:00',
    ]));
};
$seedFort('a1b2c3d4', 'Boatmurdered', 'running', 1, 1);
$seedFort('b2c3d4e5', 'Oilfurnace', 'queued', 2, 0);
$seedFort('c3d4e5f6', 'Hammerdeep', 'parked', 3, 1);
file_put_contents("$store/hosting.json", json_encode(['max_running' => 1, 'allow_private' => 1]));

// Host status snapshot containing PS13 lobby + awake fort + kept-down fort + Civ13 land.
$now = time();
$snapshot = [
    'schema' => 1,
    'sampled_at' => $now - 5,
    'status' => [
        'regions' => [
            'gaia' => ['kind' => 'SURFACE', 'name' => 'Gaia', 'state' => 'awake', 'port' => 41001],
            'lobby' => ['kind' => 'PS13_LOBBY', 'name' => 'Fortress Lobby', 'state' => 'awake', 'port' => 43000, 'region_view' => ['players' => 2]],
            'fort1' => ['kind' => 'PS13_FORT', 'name' => 'Boatmurdered', 'state' => 'awake', 'port' => 43001, 'fortress_id' => 'a1b2c3d4', 'region_view' => ['players' => 5]],
            'fort2' => ['kind' => 'PS13_FORT', 'name' => 'Sleeping Hold', 'state' => 'awake', 'port' => 43002, 'keep_down' => true],
            'fort3' => ['kind' => 'PS13_FORT', 'name' => 'Parked Hold', 'state' => 'asleep', 'port' => 43003],
        ],
    ],
];
file_put_contents("$root/".WorldStatus::FILE, json_encode($snapshot));

try {
    // 1. AgentBridge PS13 discovery & swift=1 framing.
    $discovered = AgentBridge::fortresses($snapshot, $now);
    check(array_keys($discovered) === ['lobby', 'fort1'], 'Only awake, non-keep_down PS13 worlds discovered: '.json_encode(array_keys($discovered)));
    check($discovered['fort1']['kind'] === 'PS13_FORT' && $discovered['fort1']['fortress_id'] === 'a1b2c3d4' && $discovered['fort1']['players'] === 5, 'fort1 metadata parsed');
    check(AgentBridge::awake($snapshot, $now) === ['gaia' => ['name' => 'Gaia', 'port' => 41001]], 'Civ13 awake() excludes PS13 worlds');
    $staleSnap = $snapshot;
    $staleSnap['sampled_at'] = $now - 600;
    check(AgentBridge::fortresses($staleSnap, $now) === [], 'Stale snapshot yields no PS13 targets');

    // Mock PS13 fortress world on port 43001.
    $orders = [
        ['id' => 1, 'title' => 'Brew plump helmet wine', 'kind' => 'brew', 'status' => 'open', 'repeat' => 1, 'condition' => 'drinks < 50', 'author' => 'urist', 'assigned' => 'Brewer'],
    ];
    $nextOrderId = 2;
    $png = "\x89PNG\r\n\x1a\n".str_repeat("\x02", 24);
    $dump = json_encode(['region' => [1, 1, 15, 15, 0], 'icon_size' => 32, 'appearances' => [], 'icons' => [], 'cells' => [], 'note' => 'Dwarf view']);
    $pieces = [substr($dump, 0, 45), substr($dump, 45)];
    $views = 0;

    $connector = new FakeConnector();
    $connector->ports[43001] = function (array $q) use (&$orders, &$nextOrderId, &$views, $pieces, $token) {
        check($q['agent_control'] === '1' && $q['agent'] === 'discordbot' && $q['token'] === $token, 'Auth query fields match contract');
        check(($q['swift'] ?? '') === '1', 'PS13 requests include swift=1');
        $args = $q['args'];
        return match ($q['action']) {
            'fortress_summary' => json_encode([
                'ok' => 1,
                'action' => 'fortress_summary',
                'result' => [
                    'name' => 'Boatmurdered',
                    'id' => 'a1b2c3d4',
                    'title' => 'The Crimson Bastion',
                    'season' => 'Granite',
                    'year' => 251,
                    'population' => 18,
                    'players' => 5,
                    'wealth' => 12450,
                    'stockpiles' => ['food' => 140, 'drinks' => 92],
                    'squads' => [['name' => 'Ironhammers', 'count' => 4]],
                    'threats' => 'None',
                    'chronicle_recent' => [
                        ['date' => '2nd Granite, 251', 'text' => 'Struck iron deep below.'],
                        'A caravan departed @everyone.',
                    ],
                ],
            ]),
            'fortress_orders_list' => json_encode(['ok' => 1, 'action' => 'fortress_orders_list', 'result' => ['orders' => $orders]]),
            'fortress_orders_post' => (function () use (&$orders, &$nextOrderId, $args) {
                $id = $nextOrderId++;
                $order = [
                    'id' => $id,
                    'title' => $args['title'],
                    'kind' => $args['kind'],
                    'status' => 'open',
                    'repeat' => ! empty($args['repeat']) ? 1 : 0,
                    'condition' => $args['condition'],
                    'author' => $args['ckey'],
                    'assigned' => '',
                ];
                $orders[] = $order;

                return json_encode(['ok' => 1, 'action' => 'fortress_orders_post', 'result' => ['id' => $id, 'order' => $order]]);
            })(),
            'fortress_orders_cancel' => (function () use (&$orders, $args) {
                foreach ($orders as $i => $row) {
                    if ($row['id'] == $args['id']) {
                        unset($orders[$i]);
                        $orders = array_values($orders);

                        return json_encode(['ok' => 1, 'action' => 'fortress_orders_cancel', 'result' => ['cancelled' => 1, 'id' => $row['id']]]);
                    }
                }

                return json_encode(['ok' => 0, 'error' => 'not_found', 'detail' => 'No such order.']);
            })(),
            'discord_view' => (function () use (&$views, $pieces, $args) {
                if (($args['ckey'] ?? '') === 'nodwarf' && ($args['center'] ?? '') === 'dwarf') {
                    return json_encode(['ok' => 0, 'error' => 'absent', 'detail' => 'No dwarf found.']);
                }
                $part = $args['part'] ?? 1;
                if ($part === 1) {
                    ++$views;
                } elseif (($args['view'] ?? null) !== $views) {
                    return json_encode(['ok' => 0, 'error' => 'view_gone', 'detail' => 'View expired.']);
                }

                return json_encode([
                    'ok' => 1,
                    'result' => [
                        'view' => $views,
                        'part' => $part,
                        'parts' => count($pieces),
                        'text' => $pieces[$part - 1],
                    ] + ($part === 1 ? ['name' => 'Urist McDorf'] : []),
                ]);
            })(),
            default => json_encode(['ok' => 0, 'error' => 'unknown_action', 'detail' => $q['action']]),
        };
    };

    // Verify swift=1 NUL-terminated padding decodes cleanly.
    $padded = "\x00\x83".pack('n', 4201)."\x06".'{"ok":1,"result":{"ping":1}}'."\x00".str_repeat(' ', 4172);
    check(AgentBridge::decode($padded) === '{"ok":1,"result":{"ping":1}}', 'swift=1 padded reply stops at NUL terminator');

    $rendered = [];
    $bridge = new AgentBridge(Loop::get(), $connector, fn () => resolve($root), 1.0);
    $linked = ['111111111111111111' => 'Urist_McTest'];
    $fortress = new FortressPlay(
        $bridge,
        fn () => resolve($root),
        fn () => $lobby,
        function (int $port, string $tok, string $body) use (&$rendered, $png): PromiseInterface {
            $rendered[] = ['port' => $port, 'token' => $tok, 'body' => $body];

            return resolve(['status' => 200, 'type' => 'image/png', 'body' => $png]);
        },
        function (string $discordId) use (&$linked): ?string {
            return $linked[$discordId] ?? null;
        },
    );

    $me = '111111111111111111';
    $unlinked = '999999999999999999';
    $slash = fn (string $user, array $args = []): Invocation => new Invocation(Invocation::SOURCE_SLASH, $user, null, $args);

    // 2. Verify empty args {} encodes as JSON object on the wire for fortress_summary.
    $statusAction = new FortressStatus($fortress);
    $statusReply = text(settle($statusAction->run($slash($me))));
    check(str_contains($statusReply, 'Boatmurdered') && str_contains($statusReply, 'The Crimson Bastion') && str_contains($statusReply, 'Granite, Year 251') && str_contains($statusReply, '12,450') && str_contains($statusReply, 'Ironhammers (4)'), 'Live status card renders summary fields: '.$statusReply);
    check(! str_contains($statusReply, '@everyone') && str_contains($statusReply, 'Struck iron deep below.'), 'Chronicle rendered safely without pings');
    $rawSummaryReq = end($connector->requests);
    check($rawSummaryReq['action'] === 'fortress_summary' && $rawSummaryReq['args'] === [], 'fortress_summary sent empty args');

    // Verify parked fortress gracefully falls back to FortressDirectory.
    $parkedReply = text(settle($statusAction->run($slash($me, ['fortress' => 'Hammerdeep']))));
    check(str_contains($parkedReply, 'Hammerdeep') && str_contains($parkedReply, '**State** asleep') && ! str_contains($parkedReply, '(parked)') && str_contains($parkedReply, 'lobby'), 'Parked status falls back to FortressDirectory: '.$parkedReply);
    check(! str_contains($parkedReply, 'hiddenkey') && ! str_contains($parkedReply, 'applicant'), 'Parked status never leaks whitelist/requests');

    // Verify /civ fortress list Components V2 card (and running-most-players-first ordering).
    $listAction = new FortressListAction($fortress);
    $listReply = text(settle($listAction->run($slash($me))));
    check(str_contains($listReply, 'Boatmurdered') && str_contains($listReply, '5 online') && str_contains($listReply, 'Oilfurnace') && str_contains($listReply, 'Hammerdeep') && ! str_contains($listReply, 'hiddenkey'), 'Fortress list card overlays live player count and hides secrets');
    $sortedForts = text(FortressListAction::card(
        ['fortresses' => [
            ['id' => '11111111', 'name' => 'AlphaHold', 'owner' => 'a', 'state' => 'running', 'public' => true, 'members' => 2, 'created' => null, 'queue_number' => 1],
            ['id' => '22222222', 'name' => 'BetaHold', 'owner' => 'b', 'state' => 'running', 'public' => true, 'members' => 2, 'created' => null, 'queue_number' => 2],
        ], 'max_running' => 2, 'allow_private' => true],
        [
            'fort1' => ['name' => 'AlphaHold', 'port' => 43001, 'kind' => 'PS13_FORT', 'fortress_id' => '11111111', 'players' => 1],
            'fort2' => ['name' => 'BetaHold', 'port' => 43002, 'kind' => 'PS13_FORT', 'fortress_id' => '22222222', 'players' => 7],
        ]
    ));
    $betaPos = strpos($sortedForts, 'BetaHold');
    $alphaPos = strpos($sortedForts, 'AlphaHold');
    check($betaPos !== false && $alphaPos !== false && $betaPos < $alphaPos, 'Fortress list did not sort running fortresses by most players first');

    // 3. /civ fortress orders: unlinked refusal, list, post (with repeat:), cancel (BYOND 1 boolean).
    $ordersAction = new FortressOrders($fortress);
    check(str_contains(text(settle($ordersAction->run($slash($unlinked, ['action' => 'list'])))), "isn't linked"), 'Unlinked user refused on fortress orders');
    check(str_contains(text(settle($ordersAction->run(new Invocation(Invocation::SOURCE_PREFIX, $me, null, ['action' => 'list'])))), 'private'), 'Prefix source refused on private fortress orders');

    $listOrders = text(settle($ordersAction->run($slash($me, ['action' => 'list']))));
    check(str_contains($listOrders, 'Brew plump helmet wine') && str_contains($listOrders, 'repeat') && str_contains($listOrders, 'drinks') && str_contains($listOrders, '50') && ! str_contains($listOrders, 'drinks < 50'), 'Orders list card shows existing order safely escaped');

    $posted = text(settle($ordersAction->run($slash($me, ['action' => 'post', 'title' => 'Forge iron picks', 'kind' => 'smelt', 'condition' => 'repeat: picks < 10']))));
    check(str_contains($posted, 'Posted order #2') && str_contains($posted, 'Forge iron picks'), 'Post order confirms creation and reloads list');
    $postReq = array_values(array_filter($connector->requests, fn (array $r): bool => $r['action'] === 'fortress_orders_post'))[0];
    check($postReq['args'] === ['ckey' => 'uristmctest', 'title' => 'Forge iron picks', 'kind' => 'smelt', 'repeat' => true, 'condition' => 'picks < 10'], 'Post order wire args match contract: '.json_encode($postReq['args']));

    $cancelled = text(settle($ordersAction->run($slash($me, ['action' => 'cancel', 'order_id' => '2']))));
    check(str_contains($cancelled, 'Cancelled order #2') && ! str_contains($cancelled, 'Forge iron picks'), 'Cancel order confirms removal and reloads list');
    $cancelReq = array_values(array_filter($connector->requests, fn (array $r): bool => $r['action'] === 'fortress_orders_cancel'))[0];
    check($cancelReq['args'] === ['ckey' => 'uristmctest', 'id' => 2], 'Cancel order wire args match contract');

    // 4. /civ fortress look: unlinked refusal, chunked discord_view + renderer, absent fallback hint.
    $lookAction = new FortressLook($fortress);
    check(str_contains(text(settle($lookAction->run($slash($unlinked)))), "isn't linked"), 'Unlinked user refused on fortress look');
    $connector->requests = [];
    $lookReply = settle($lookAction->run($slash($me, ['center' => 'embark', 'fortress' => 'a1b2c3d4'])));
    $lookJson = text($lookReply);
    check(isset($lookReply->files()['view.png']) && $lookReply->files()['view.png'] === $png && str_contains($lookJson, 'attachment://view.png'), 'Look returns PNG attachment in V2 MediaGallery');
    check(str_contains($lookJson, CustomId::act(FortressLook::KEY, 'embark')), 'Look refresh preserves center');
    check($connector->requests[0]['args'] === ['ckey' => 'uristmctest', 'center' => 'embark', 'radius' => 7], 'Part 1 sends ckey, center, radius=7');
    check($connector->requests[1]['args'] === ['ckey' => 'uristmctest', 'part' => 2, 'view' => 1], 'Part 2 sends ckey, part, view');
    check(count($rendered) === 1 && $rendered[0]['port'] === 50222 && $rendered[0]['token'] === $renderToken && $rendered[0]['body'] === $dump, 'Joined dump sent to launcher-render.json renderer');

    $linked['222222222222222222'] = 'nodwarf';
    check(str_contains(text(settle($lookAction->run($slash('222222222222222222', ['center' => 'dwarf'])))), 'embark'), 'Absent dwarf suggests embark center');

    // 5. CommandService registration & schema budget with fortress enabled.
    $service = new CommandService(fn () => true, [
        'status' => fn () => null,
        'lookup' => fn () => null,
        'characters' => fn () => null,
        'world' => fn () => null,
        'boards' => new Civ13\World\WorkBoards($bridge, fn () => resolve([])),
        'ai' => new Civ13\World\AiJobs($bridge),
        'pictures' => ViewPictures::create(Loop::get(), $bridge, fn () => resolve($root)),
        'mail' => new Civ13\World\Mail($bridge),
        'notices' => new Notices(null, fn () => null, fn () => [], fn () => null),
        'help' => new Civ13\World\PlayerHelp(Loop::get(), fn () => []),
        'entry' => new DiscordEntry(null, fn () => true, fn () => resolve(null), fn () => false, fn () => resolve(null)),
        'fortress' => $fortress,
    ]);
    $schema = $service->registry->schema(Registry::ROOT);
    $fortGroup = array_values(array_filter($schema['options'], fn (array $o): bool => $o['name'] === 'fortress'))[0] ?? null;
    check($fortGroup !== null && $fortGroup['type'] === 2 && array_column($fortGroup['options'], 'name') === ['list', 'status', 'orders', 'look'], '/civ fortress exposes list, status, orders, look');
    check(Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, 'Full /civ schema including fortress fits budget ('.Registry::schemaSize($schema).'/'.Registry::SCHEMA_BUDGET.')');
    check($listAction->tier() === Tier::Everyone && $statusAction->tier() === Tier::Everyone && $ordersAction->tier() === Tier::Verified && $lookAction->tier() === Tier::Verified, 'Tiers match expectations');

    // 6. PS13 notice kinds & X-Webhook-Key POST routing for player_notice, discord_verify, discord_entry.
    foreach (['died', 'hurt', 'siege', 'megabeast', 'caravan', 'order_filled', 'restart'] as $kind) {
        check(isset(Notices::KINDS[$kind]), "PS13 notice kind $kind registered in Notices::KINDS");
        check(Notices::validate(['ckey' => 'uristmctest', 'kind' => $kind, 'text' => "Event: $kind", 'land' => 'Boatmurdered']) !== null, "Notice kind $kind validates");
    }

    $civ = (new ReflectionClass(Civ13\Civ13::class))->newInstanceWithoutConstructor();
    $civ->options = ['http_key' => 'ps13-test-secret'];
    $deliveredNotices = [];
    $ps13Notices = new Notices(
        [$me => ['siege' => true, 'megabeast' => true, 'caravan' => true, 'died' => true]],
        fn () => null,
        fn (string $ckey): array => $ckey === 'uristmctest' ? [$me] : [],
        function (string $id, MessageBuilder $msg) use (&$deliveredNotices): PromiseInterface {
            $deliveredNotices[] = [$id, json_decode(json_encode($msg), true)];

            return resolve(null);
        },
        fn () => 1000
    );
    $manager = (new ReflectionClass(HttpServiceManager::class))->newInstanceWithoutConstructor();
    $manager->civ13 = $civ;
    $manager->logger = new Monolog\Logger('ps13-offline', [new Monolog\Handler\NullHandler()]);
    $server = (new ReflectionClass(Civ13\GameServer::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($server, 'key'))->setValue($server, 'fortress');
    $server->legacy_relay = false;

    $postNotice = fn (array $body, string $key = 'ps13-test-secret', string $method = 'POST'): int => $manager->handlePlayerNoticeWebhook(
        new ServerRequest($method, 'http://localhost/webhook/fortress/player_notice', ['X-Webhook-Key' => $key, 'Content-Type' => 'application/json'], json_encode($body)),
        $server,
        $ps13Notices
    )->getStatusCode();

    check($postNotice(['ckey' => 'uristmctest', 'kind' => 'siege', 'text' => 'Goblins at the gate!', 'land' => 'Boatmurdered']) === 202, 'POST X-Webhook-Key player_notice siege accepted');
    check($postNotice(['ckey' => 'uristmctest', 'kind' => 'megabeast', 'text' => 'A forgotten beast arrived!']) === 202, 'POST X-Webhook-Key player_notice megabeast accepted');
    check($postNotice(['ckey' => 'uristmctest', 'kind' => 'caravan', 'text' => 'Elven caravan arrived.']) === 202, 'POST X-Webhook-Key player_notice caravan accepted');
    check(count($deliveredNotices) === 3, 'All 3 PS13 notices delivered to opted-in owner');
    check($postNotice(['ckey' => 'uristmctest', 'kind' => 'siege', 'text' => 'Bad key'], 'wrong') === 403, 'Wrong X-Webhook-Key rejected on player_notice');
    check($postNotice(['ckey' => 'uristmctest', 'kind' => 'unknown', 'text' => 'Bad kind']) === 400, 'Unknown notice kind rejected');
    check($postNotice(['ckey' => 'uristmctest', 'kind' => 'siege', 'text' => 'Bad method'], 'ps13-test-secret', 'DELETE') === 405, 'Unsupported HTTP method rejected on player_notice');

    // Verify discord_verify / discord_entry / discord_link route auth checks exist for /webhook/fortress.
    $httpSrc = (string) file_get_contents(__DIR__.'/../../src/Civ13/HttpServiceManager.php');
    $httpControllerDir = __DIR__.'/../../src/Civ13/Http';
    if (is_dir($httpControllerDir)) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($httpControllerDir, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $httpSrc .= "\n".(string) file_get_contents($file->getPathname());
            }
        }
    }
    foreach (['/player_notice', '/discord_verify', '/discord_entry', '/discord_link', '/ticket', '/voice_roster', '/respawn_notice', '/fortress_event'] as $route) {
        check(
            str_contains($httpSrc, "\$serverEndpoint.'$route'") || str_contains($httpSrc, "\$server_endpoint.'$route'"),
            "Route $route registered for every server including /webhook/fortress"
        );
    }

    // Verify discord_verify rejects wrong key and bad payload cleanly without live verifier.
    check($manager->handleDiscordVerifyWebhook(new ServerRequest('POST', 'http://localhost/webhook/fortress/discord_verify', ['X-Webhook-Key' => 'wrong'], '{}'), $server)->getStatusCode() === 403, 'discord_verify rejects bad X-Webhook-Key');
    check($manager->handleDiscordVerifyWebhook(new ServerRequest('POST', 'http://localhost/webhook/fortress/discord_verify', ['X-Webhook-Key' => 'ps13-test-secret'], '{"ckey":"BAD KEY"}'), $server)->getStatusCode() === 400, 'discord_verify rejects malformed payload');
    check($manager->handleDiscordEntryWebhook(new ServerRequest('POST', 'http://localhost/webhook/fortress/discord_entry', ['X-Webhook-Key' => 'wrong'], '{}'), $server)->getStatusCode() === 403, 'discord_entry rejects bad X-Webhook-Key');
    check($manager->handleDiscordEntryWebhook(new ServerRequest('POST', 'http://localhost/webhook/fortress/discord_entry', ['X-Webhook-Key' => 'ps13-test-secret'], '{"discord":"not-an-id"}'), $server)->getStatusCode() === 400, 'discord_entry rejects malformed payload');

    echo "PASS ps13-fortress-play: AgentBridge swift=1 discovery, summary (live + parked), orders (list/post/cancel + unlinked), look (chunked view + renderer), /civ fortress schema, PS13 notices & X-Webhook-Key webhooks\n";
} finally {
    $remove($root);
}
