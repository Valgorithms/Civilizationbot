<?php
declare(strict_types=1);

// World cards: reading the host's status snapshot, the /civ world overview and
// region cards, the region picker, back and share buttons. Temporary files and
// injected interaction doubles only: no bot bootstrap, Discord or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\WorldOverview;
use Civ13\Command\Actions\WorldRegion;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\World\WorldStatus;
use Discord\Builders\MessageBuilder;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

function check(bool $ok, string $label): void { if (! $ok) { throw new RuntimeException("FAIL $label"); } }
function json(object|array $value): array { return json_decode(json_encode($value), true); }
function text(object $reply): string { return json_encode(json($reply->toMessage()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); }
function settle(PromiseInterface $promise): mixed
{
    $done = false; $out = null; $error = null;
    $promise->then(function ($v) use (&$out, &$done) { $out = $v; $done = true; }, function ($e) use (&$error, &$done) { $error = $e; $done = true; });
    if (! $done) { \React\EventLoop\Loop::run(); } // file reads and drawing happen on later loop ticks
    if ($error) { throw $error; }
    if (! $done) { throw new LogicException('promise is still pending'); }
    return $out;
}

$now = 1796500000;
$root = sys_get_temp_dir().'/civ-world-cards-'.bin2hex(random_bytes(4));
mkdir($root, 0777, true);
$write = fn (array $status, int $at = 1796499990) => file_put_contents("$root/".WorldStatus::FILE, json_encode(['schema' => 1, 'sampled_at' => $at, 'config_sha256' => 'x', 'status' => $status]));
$status = ['group' => 'earth', 'mainland' => 'gaia', 'start_region' => 'gaia', 'regions' => [
    'gaia' => ['port' => 41000, 'state' => 'awake', 'listening' => true, 'kind' => 'SURFACE', 'name' => 'Gaia', 'operation' => ['action' => 'secret'],
        'region_view' => ['players' => 12, 'map' => 'gaia', 'epoch' => ['ordinal' => 2, 'name' => '1013'], 'calendar' => ['clock' => '03:20 PM', 'phase' => 'Afternoon', 'season' => 'SUMMER', 'zone' => 1]],
        'land' => ['stage' => 'MAINLAND', 'paused' => false, 'by' => 'someadmin', 'at' => 1]],
    'europe' => ['port' => 41001, 'state' => 'asleep', 'kind' => 'SURFACE', 'name' => 'Europe &amp; Isles', 'land' => ['stage' => 'COLONY', 'paused' => true, 'by' => 'someadmin', 'at' => 2]],
    'africa' => ['port' => 41002, 'state' => 'awake', 'kind' => 'SURFACE', 'name' => '@everyone *Africa*', 'region_view' => ['error' => 'no matching shard_region answer'], 'land' => ['stage' => 'BOGUS']],
    'atlantic' => ['port' => 41003, 'state' => 'cold', 'kind' => 'OCEANIC', 'name' => 'Atlantic'],
    'pacific' => ['port' => 41004, 'state' => 'stopped', 'kind' => 'OCEANIC', 'name' => 'Pacific', 'keep_down' => true],
    'orbit' => ['port' => 41005, 'state' => 'awake', 'kind' => 'ORBIT', 'name' => 'Orbit'],
    'gateway' => ['port' => 1714, 'state' => 'awake', 'kind' => 'GATEWAY', 'name' => 'Gateway'],
    'BAD ID' => ['state' => 'awake', 'kind' => 'SURFACE', 'name' => 'Bad'],
    'noname' => ['state' => 'awake', 'kind' => 'SURFACE'],
]];

// Files are read in pieces across loop ticks, so other events run in between.
$bigFile = "$root/big.bin";
file_put_contents($bigFile, str_repeat('x', \Civ13\Async\FileReader::CHUNK * 3 + 5));
$order = [];
$read = \Civ13\Async\FileReader::read($bigFile, 1 << 20)->then(function (?string $bytes) use (&$order) { $order[] = 'read:'.strlen((string) $bytes); });
\React\EventLoop\Loop::futureTick(function () use (&$order) { $order[] = 'other event'; });
check($order === [], 'nothing is read before the loop runs');
\React\EventLoop\Loop::run();
check($order[0] === 'other event' && $order[1] === 'read:'.(\Civ13\Async\FileReader::CHUNK * 3 + 5), 'another event runs before a large read finishes');
check(settle(\Civ13\Async\FileReader::read($bigFile, 100)) === null && settle(\Civ13\Async\FileReader::read("$root/none", 100)) === null, 'too-large and missing files read as null');
unlink($bigFile);

// Reading.
check(settle(WorldStatus::read($root, $now)) === null, 'no snapshot reads nothing');
file_put_contents("$root/".WorldStatus::FILE, '{"schema":2}');
check(settle(WorldStatus::read($root, $now)) === null, 'an unknown schema reads nothing');
$write($status);
$world = settle(WorldStatus::read($root, $now));
check($world['fresh'] && $world['mainland'] === 'gaia' && array_keys($world['regions']) === ['gaia', 'europe', 'africa', 'atlantic', 'pacific'], 'only lands and oceans with good ids and names are kept, in order');
$gaia = $world['regions']['gaia'];
check($gaia['state'] === 'Online' && $gaia['players'] === 12 && $gaia['epoch'] === '1013' && $gaia['season'] === 'Summer' && $gaia['clock'] === '3:20 PM' && $gaia['phase'] === 'Afternoon' && $gaia['stage'] === 'Mainland', 'an online land shows its players, epoch, calendar and stage');
check(! str_contains(json_encode($world), 'someadmin') && ! str_contains(json_encode($world), 'secret') && ! str_contains(json_encode($world), '41000'), 'admin names, operations and ports never leave the reader');
$europe = $world['regions']['europe'];
check($europe['name'] === 'Europe & Isles' && $europe['state'] === 'Asleep' && $europe['players'] === null && $europe['stage'] === 'Colonised' && $europe['paused'], 'an asleep land shows no players but keeps its stage');
check($world['regions']['africa']['players'] === null && $world['regions']['africa']['stage'] === null, 'a world answering for something else and an unknown stage show nothing');
check($world['regions']['atlantic']['state'] === 'Asleep' && $world['regions']['atlantic']['stage'] === null && $world['regions']['pacific']['state'] === 'Offline', 'cold oceans read asleep, held-down ones offline');
$stale = settle(WorldStatus::read($root, $now + 600));
check(! $stale['fresh'] && $stale['regions']['gaia']['state'] === 'Unknown' && $stale['regions']['gaia']['players'] === null, 'an old snapshot reads as Unknown with no numbers');
check(WorldStatus::find($world['regions'], 'GAIA') === 'gaia' && WorldStatus::find($world['regions'], 'europe & isles') === 'europe' && WorldStatus::find($world['regions'], 'mars') === null, 'regions are found by id or name');

// Malformed values are skipped or read as unknown, never fatal.
$odd = $status;
$odd['regions']['weird'] = ['state' => [], 'kind' => [], 'name' => 'Weird'];
$odd['regions']['strange'] = ['state' => ['x'], 'kind' => 'SURFACE', 'name' => 'Strange', 'land' => ['stage' => ['MAINLAND']], 'region_view' => ['calendar' => ['season' => [], 'phase' => 5]]];
$write($odd);
$oddWorld = settle(WorldStatus::read($root, $now));
check(! isset($oddWorld['regions']['weird']) && $oddWorld['regions']['strange']['state'] === 'Unknown' && $oddWorld['regions']['strange']['stage'] === null, 'array-valued kinds are skipped and states or stages read as unknown');
$many = ['mainland' => 'land0', 'regions' => []];
for ($n = 0; $n < 40; $n++) {
    $many['regions']["land$n"] = ['state' => 'awake', 'kind' => $n % 2 ? 'OCEANIC' : 'SURFACE', 'name' => str_repeat('N', 60).$n,
        'region_view' => ['players' => 99, 'epoch' => ['ordinal' => 9], 'calendar' => ['clock' => '11:00 PM', 'phase' => 'Night', 'season' => 'Wet Season', 'zone' => 0]], 'land' => ['stage' => 'FRONTIER', 'paused' => true]];
}
$write($many);
$big = settle(WorldStatus::read($root, $now));
check(count($big['regions']) === 40, 'every land and ocean up to the cap is kept');
$bigCard = json(WorldOverview::card($big, true)->toMessage());
$texts = 0;
array_walk_recursive($bigCard, function ($value, $key) use (&$texts) { if ($key === 'content') { $texts += mb_strlen($value); } });
$options = $bigCard['components'][1]['components'][0]['options'] ?? [];
check($texts <= 4000 && count($options) === 25 && str_contains(json_encode($bigCard), 'more, in the picker below') && str_contains(json_encode($bigCard), CustomId::act(WorldOverview::KEY, '1')), 'a large overview stays within 4,000 characters and pages its picker');
$sharedBig = json_encode(json(WorldOverview::card($big, false)->toMessage()), JSON_UNESCAPED_SLASHES);
check(str_contains($sharedBig, 'more, with /civ world overview') && ! str_contains($sharedBig, 'picker'), 'a shared overview that runs long does not point at a picker it lacks');
$second = json(WorldOverview::card($big, true, 1)->toMessage());
$values = array_column($second['components'][1]['components'][0]['options'] ?? [], 'value');
check(count($values) === 15 && in_array('land39', $values, true) && str_contains(json_encode($second), CustomId::act(WorldOverview::KEY, '0')), 'the second page offers the remaining regions and wraps back');
check(str_contains(text(settle((new WorldRegion(fn () => $big))->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, ['region' => 'land39'], null, null)))), str_repeat('N', 60).'39'), 'a region past the first page can be opened by name');
$write($status);

// Cards.
$load = fn (): PromiseInterface => WorldStatus::read($root, $now);
$overview = new WorldOverview($load);
$card = text(settle($overview->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, [], null, null))));
check(str_contains($card, '🟢 **Gaia** · mainland · Online · 12 players · 1013 · Summer') && str_contains($card, '### Oceans') && str_contains($card, 'Colonised (paused)'), 'the overview lists lands and oceans');
check(strpos($card, 'Gaia') < strpos($card, 'Africa') && strpos($card, 'Africa') < strpos($card, 'Europe & Isles'), 'the overview lists online lands with most players first, before asleep lands');
check(! str_contains($card, '@everyone') && str_contains($card, '\\\\*Africa\\\\*'), 'region names cannot ping or format');
check(str_contains($card, CustomId::pick(WorldRegion::KEY)) && str_contains($card, CustomId::share(WorldOverview::KEY, 'all')), 'the overview has a region picker and Share');
check(! str_contains(text(settle($overview->run(new Invocation(Invocation::SOURCE_SHARE, '7', null, [], null, null)))), 'civ:'), 'a shared overview has no controls');
$characters = fn (string $id): array => $id === '7' ? ['ckey' => 'k', 'slots' => [1 => ['summary' => ['name' => 'Aldric', 'land' => 'Gaia']], 2 => ['summary' => ['name' => 'Bea', 'land' => 'Europe &amp; Isles']]]] : throw new InvalidArgumentException('not linked');
$region = new WorldRegion($load, $characters);
$card = text(settle($region->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, ['region' => 'gaia'], null, null))));
check(str_contains($card, '## Gaia') && str_contains($card, '**Local time** 3:20 PM (Afternoon)') && str_contains($card, '**Players online** 12') && str_contains($card, 'Your characters here') && str_contains($card, 'Aldric') && ! str_contains($card, 'Bea'), 'a region card shows its facts and the caller\'s characters there');
check(str_contains($card, CustomId::act(WorldOverview::KEY, 'all')) && str_contains($card, CustomId::share(WorldRegion::KEY, 'gaia')), 'a region card can go back or be shared');
$card = text(settle($region->run(new Invocation(Invocation::SOURCE_SHARE, '7', null, ['value' => 'europe'], null, null))));
check(str_contains($card, 'Europe & Isles') && str_contains($card, 'new starts paused') && ! str_contains($card, 'Bea') && ! str_contains($card, 'civ:'), 'a shared region card leaves out characters and controls');
$card = text(settle($region->run(new Invocation(Invocation::SOURCE_PREFIX, '7', null, ['region' => 'gaia'], null, null))));
check(str_contains($card, '## Gaia') && ! str_contains($card, 'Aldric') && ! str_contains($card, 'Your characters here'), 'a prefix reply, which posts in the channel, leaves out the caller\'s characters');
check(str_contains(text(settle($region->run(new Invocation(Invocation::SOURCE_SLASH, '8', null, ['region' => 'Gaia'], null, null)))), '## Gaia'), 'an unlinked caller still sees the region');
check(str_contains(text(settle($region->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, ['region' => 'mars'], null, null)))), 'Try one of: Gaia'), 'an unknown region lists the names');
$none = new WorldOverview(fn () => null);
check(str_contains(text(settle($none->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, [], null, null)))), "isn't available"), 'no snapshot is explained');

// Schema and routing.
final class WorldInteraction extends \Discord\Parts\Interactions\Interaction
{
    public array $props = [];
    public array $calls = [];
    /** Injected transport results: 'ack' or 'edit' => 'reject' | 'pending'. */
    public array $fail = [];
    public function __isset(string $name): bool { return isset($this->props[$name]); }
    public function __get(string $name) { return $this->props[$name] ?? null; }
    public function getRawAttributes(): array { return []; }
    private function result(string $step): PromiseInterface
    {
        return match ($this->fail[$step] ?? null) {
            'reject' => \React\Promise\reject(new RuntimeException("$step failed")),
            'pending' => (new \React\Promise\Deferred())->promise(),
            default => resolve(null),
        };
    }
    public function acknowledge(): PromiseInterface { $this->calls[] = ['ack']; return $this->result('ack'); }
    public function acknowledgeWithResponse(bool $ephemeral = false): PromiseInterface { $this->calls[] = ['ackResponse', $ephemeral]; return $this->result('ack'); }
    public function updateOriginalResponse(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['edit', json_encode(json($builder), JSON_UNESCAPED_UNICODE)]; return $this->result('edit'); }
    public function updateMessage(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['update', json_encode(json($builder))]; return resolve(null); }
    public function respondWithMessage(MessageBuilder|string $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['respond', json_encode(json($builder)), $ephemeral]; return resolve(null); }
}
$member = (new ReflectionClass(Member::class))->newInstanceWithoutConstructor();
// Interaction doubles carry no user id, so the router's loader answers for anyone.
$service = new CommandService(fn (Member $m, array $ranks): bool => false, ['characters' => fn (string $id): array => $characters('7'), 'world' => $load]);
$schema = $service->registry->schema(Registry::ROOT);
$group = array_values(array_filter($schema['options'], fn ($o) => $o['name'] === 'world'))[0] ?? null;
check($group && $group['type'] === 2 && array_column($group['options'], 'name') === ['overview', 'region'] && Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, '/civ world holds overview and region within the schema budget');
$click = function (string $id, array $values = []) use ($member): WorldInteraction {
    $i = (new ReflectionClass(WorldInteraction::class))->newInstanceWithoutConstructor();
    $i->props = ['type' => \Discord\Parts\Interactions\Interaction::TYPE_MESSAGE_COMPONENT, 'data' => (object) ['custom_id' => $id, 'values' => $values], 'member' => $member, 'message' => (object) ['flags' => 64], 'user' => (object) ['id' => '7']];
    return $i;
};
$pick = $click(CustomId::pick(WorldRegion::KEY), ['europe']);
settle($service->router->handle($pick));
check($pick->calls[0] === ['ack'] && $pick->calls[1][0] === 'edit' && str_contains($pick->calls[1][1], 'Europe & Isles') && str_contains($pick->calls[1][1], 'Bea'), 'picking a region opens its card in place');
$back = $click(CustomId::act(WorldOverview::KEY, 'all'));
settle($service->router->handle($back));
check($back->calls[1][0] === 'edit' && str_contains($back->calls[1][1], 'World overview'), 'All regions goes back to the overview');
$share = $click(CustomId::share(WorldRegion::KEY, 'gaia'));
settle($service->router->handle($share));
check($share->calls[0] === ['ackResponse', false] && str_contains($share->calls[1][1], 'Gaia') && ! str_contains($share->calls[1][1], 'Aldric'), 'Share posts the region card without the caller\'s characters');
$forged = $click(CustomId::pick(WorldRegion::KEY), ['../x']);
$service->router->handle($forged);
check($forged->calls[0][0] === 'update' && str_contains($forged->calls[0][1], "isn't valid"), 'a forged region value is refused');

// Failed and pending transport.
$rejected = function (PromiseInterface $promise): ?string { $error = null; $promise->then(null, function ($e) use (&$error) { $error = $e->getMessage(); }); \React\EventLoop\Loop::run(); return $error; };
$noAck = $click(CustomId::pick(WorldRegion::KEY), ['gaia']);
$noAck->fail = ['ack' => 'reject'];
check($rejected($service->router->handle($noAck)) === 'ack failed' && count($noAck->calls) === 1, 'a failed acknowledgement sends no edit and rejects');
$noEdit = $click(CustomId::share(WorldRegion::KEY, 'gaia'));
$noEdit->fail = ['edit' => 'reject'];
check($rejected($service->router->handle($noEdit)) === 'edit failed' && $noEdit->calls[1][0] === 'edit', 'a failed edit rejects the delivery');
$waiting = $click(CustomId::act(WorldOverview::KEY, 'all'));
$waiting->fail = ['ack' => 'pending'];
$pending = true;
$service->router->handle($waiting)->then(function () use (&$pending) { $pending = false; }, function () use (&$pending) { $pending = false; });
check($pending && count($waiting->calls) === 1, 'while the acknowledgement is pending nothing is edited');

@unlink("$root/".WorldStatus::FILE);
@rmdir($root);

echo "PASS world cards: status snapshot reading, freshness, privacy, overview and region cards, picker, back and share\n";
