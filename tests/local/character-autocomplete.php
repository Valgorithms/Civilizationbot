<?php
declare(strict_types=1);

// Character slot autocomplete for /civ ai run and /civ ai order. Uses injected
// character loaders, a recording Discord double and interaction doubles only:
// no bot bootstrap, command registration or Discord transport.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\AiOrder;
use Civ13\Command\Actions\AiRun;
use Civ13\Command\CharacterSlots;
use Civ13\Command\CommandService;
use Civ13\Command\Completes;
use Civ13\Command\Param;
use Civ13\Command\Registry;
use Civ13\World\AiJobs;
use React\Promise\PromiseInterface;
use function React\Promise\reject;
use function React\Promise\resolve;

function check(bool $ok, string $what): void { if (!$ok) { throw new RuntimeException("FAIL $what"); } }
function settle(PromiseInterface $p): mixed { $out = null; $err = null; $p->then(function ($v) use (&$out) { $out = $v; }, function ($e) use (&$err) { $err = $e; }); if ($err) { throw $err; } return $out; }

final class SuggestInteraction extends \Discord\Parts\Interactions\Interaction
{
    public array $raw = [];
    public ?array $answered = null;
    public bool $fail = false;
    public function __get(string $name) { return null; }
    public function getRawAttributes(): array { return $this->raw; }
    public function autoCompleteResult(array $choices): PromiseInterface { $this->answered = $choices; return $this->fail ? reject(new RuntimeException('unknown interaction')) : resolve(null); }
}

$sheets = ['ckey' => 'examplekey', 'slots' => [
    2 => ['summary' => ['name' => 'Asha Venn', 'land' => 'Gaia', 'faction' => 'River Guild'], 'portraits' => null],
    1 => ['summary' => ['name' => 'Bran', 'land' => null, 'faction' => null], 'portraits' => null],
    7 => ['summary' => ['name' => 'Old slot', 'land' => 'Gaia', 'faction' => null], 'portraits' => null],
]];
$asked = [];
$characters = function (string $id) use (&$asked, $sheets) { $asked[] = $id; return resolve($sheets); };

// Suggestions: known characters first, by slot, then numbers for the rest; slots past 4 are never offered.
$all = settle(CharacterSlots::suggest($characters, '111111111111111111', ''));
check($asked === ['111111111111111111'], 'the caller\'s own characters are loaded');
check($all === [
    ['name' => 'Slot 1: Bran', 'value' => 1],
    ['name' => 'Slot 2: Asha Venn (Gaia, River Guild)', 'value' => 2],
    ['name' => 'Slot 3', 'value' => 3],
    ['name' => 'Slot 4', 'value' => 4],
], 'named slots, then the other numbers');
check(array_column(settle(CharacterSlots::suggest($characters, '1', 'asha')), 'value') === [2], 'typing part of a name filters');
check(array_column(settle(CharacterSlots::suggest($characters, '1', 'river')), 'value') === [2], 'typing a faction filters');
check(array_column(settle(CharacterSlots::suggest($characters, '1', '3')), 'value') === [3], 'typing a slot number filters');
check(settle(CharacterSlots::suggest($characters, '1', 'nobody')) === [], 'no match gives no suggestions');

// Not linked, a failing loader, a throwing loader or no loader: still the plain numbers.
$numbers = array_column(settle(CharacterSlots::suggest(fn () => reject(new InvalidArgumentException('not linked')), '1', '')), 'value');
check($numbers === [1, 2, 3, 4], 'an unlinked caller still gets slot numbers');
check(array_column(settle(CharacterSlots::suggest(function () { throw new RuntimeException('disk'); }, '1', '')), 'value') === [1, 2, 3, 4], 'a throwing loader still gets slot numbers');
check(array_column(settle(CharacterSlots::suggest(null, '1', '')), 'value') === [1, 2, 3, 4], 'no loader gives slot numbers');

// Names are single-line and capped; clean() keeps Discord's limits.
$long = CharacterSlots::choices([1 => ['summary' => ['name' => "Line\nBreak ".str_repeat('x', 150)]]], '');
check($long[0]['name'] === mb_substr('Slot 1: Line Break '.str_repeat('x', 150), 0, 100) && !str_contains($long[0]['name'], "\n"), 'names are one line and at most 100 characters');
$many = array_map(fn ($i) => ['name' => "n$i", 'value' => $i], range(1, 40));
check(count(CharacterSlots::clean($many)) === Completes::MAX, 'at most 25 suggestions');
check(CharacterSlots::clean([['name' => '', 'value' => 1], ['name' => 'x', 'value' => 1.5], ['name' => 'y', 'value' => str_repeat('v', 101)], ['name' => 'ok', 'value' => 'v']]) === [['name' => 'ok', 'value' => 'v']], 'bad suggestions are dropped');

// Schema: slot fields ask Discord for autocomplete; fixed choices never do.
check((Param::integer('slot', 'x')->withAutocomplete()->toOption()['autocomplete'] ?? false) === true, 'autocomplete is in the option');
check(!isset(Param::choice('job', 'x', ['A' => 'a'])->withAutocomplete()->toOption()['autocomplete']), 'fixed choices never autocomplete');
check(!isset(Param::integer('slot', 'x')->toOption()['autocomplete']), 'off unless asked for');
$a = ['name' => 'civ', 'options' => [['type' => 4, 'name' => 'slot', 'description' => 'x', 'autocomplete' => true]]];
$b = ['name' => 'civ', 'options' => [['type' => 4, 'name' => 'slot', 'description' => 'x']]];
check(CommandService::normalize($a) !== CommandService::normalize($b), 'turning autocomplete on counts as a schema change');

$jobs = (new ReflectionClass(AiJobs::class))->newInstanceWithoutConstructor();
$service = new CommandService(fn () => true, ['characters' => $characters, 'ai' => $jobs]);
$schema = $service->registry->schema(Registry::ROOT);
$ai = array_values(array_filter($schema['options'], fn (array $o) => $o['name'] === 'ai'))[0];
foreach ($ai['options'] as $sub) {
    if (in_array($sub['name'], ['run', 'order'], true)) {
        $slot = array_values(array_filter($sub['options'], fn (array $o) => $o['name'] === 'slot'))[0];
        check(($slot['autocomplete'] ?? false) === true && !isset($slot['choices']), "/civ ai {$sub['name']} slot autocompletes");
    }
}
check(Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, 'the /civ schema stays within budget');

// Wiring: only completing commands get an autocomplete callback, and it answers asynchronously.
$discord = new class {
    public array $listened = [];
    public function listenCommand($name, ?callable $callback = null, ?callable $autocomplete = null) { $this->listened[implode(' ', (array) $name)] = $autocomplete; return null; }
    public function on(string $event, callable $fn): void {}
};
$service->attachDiscord($discord);
check(is_callable($discord->listened['civ ai run'] ?? null) && is_callable($discord->listened['civ ai order'] ?? null), 'ai run and order register autocomplete');
check(array_key_exists('civ ai view', $discord->listened) && $discord->listened['civ ai view'] === null, 'other commands register none');

$interaction = (new ReflectionClass(SuggestInteraction::class))->newInstanceWithoutConstructor();
$interaction->raw = ['member' => (object) ['user' => (object) ['id' => '222222222222222222']]];
$asked = [];
check($discord->listened['civ ai order']($interaction, (object) ['name' => 'slot', 'value' => 'bran']) === null, 'the library is told nothing synchronously');
check($asked === ['222222222222222222'] && $interaction->answered === [['name' => 'Slot 1: Bran', 'value' => 1]], 'suggestions for the caller reach Discord');

$dm = (new ReflectionClass(SuggestInteraction::class))->newInstanceWithoutConstructor();
$dm->raw = ['user' => (object) ['id' => '333333333333333333']];
$asked = [];
settle($service->suggest($dm, new AiRun($jobs, $characters), (object) ['name' => 'slot', 'value' => '']));
check($asked === ['333333333333333333'] && count($dm->answered) === 4, 'a DM caller is read from the interaction user');

$other = (new ReflectionClass(SuggestInteraction::class))->newInstanceWithoutConstructor();
$other->raw = ['member' => (object) ['user' => (object) ['id' => '4']]];
settle($service->suggest($other, new AiOrder($jobs, $characters), (object) ['name' => 'quantity', 'value' => '3']));
check($other->answered === [], 'fields without suggestions answer empty, never hang');

$failing = (new ReflectionClass(SuggestInteraction::class))->newInstanceWithoutConstructor();
$failing->raw = $other->raw;
$failing->fail = true;
settle($service->suggest($failing, new AiRun($jobs, $characters), (object) ['name' => 'slot', 'value' => '']));
check(is_array($failing->answered), 'a refused answer is logged, not thrown');

echo "PASS character autocomplete: slot suggestions, filtering, fallbacks, limits, schema, wiring and caller identity\n";
