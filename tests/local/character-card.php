<?php
declare(strict_types=1);

// Character cards: shared-record reading, portrait decoding and drawing, the
// /civ character view card and its select/share buttons. Temporary files and
// injected interaction doubles only: no bot bootstrap, Discord or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Character\CharacterRecords;
use Civ13\Character\Portrait;
use Civ13\Command\Actions\CharacterView;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Discord\Builders\MessageBuilder;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

function check(bool $ok, string $label): void { if (! $ok) { throw new RuntimeException("FAIL $label"); } }
function json(object|array $value): array { return json_decode(json_encode($value), true); }
function settle(PromiseInterface $promise): mixed
{
    $done = false; $out = null; $error = null;
    $promise->then(function ($v) use (&$out, &$done) { $out = $v; $done = true; }, function ($e) use (&$error, &$done) { $error = $e; $done = true; });
    if (! $done) { \React\EventLoop\Loop::run(); } // file reads and drawing happen on later loop ticks
    if ($error) { throw $error; }
    if (! $done) { throw new LogicException('promise is still pending'); }
    return $out;
}

// A temporary region group with one player's records.
$root = sys_get_temp_dir().'/civ-character-card-'.bin2hex(random_bytes(4));
mkdir("$root/shared-records/players/e", 0777, true);
file_put_contents("$root/group.json", json_encode(['root' => $root]));
$facing = ['#ff0000,#00ff00', '0~512.1~256.2~256.'];
$records = ['version' => 1, 'ckey' => 'examplekey', 'records' => [
    ['id' => 'a', 'kind' => 'character_summary', 'at' => '1795900000', 'body' => ['slot' => 1, 'name' => 'Old Name', 'skills' => []]],
    ['id' => 'b', 'kind' => 'character_summary', 'at' => '1795953600', 'body' => ['slot' => 1, 'name' => '@everyone *Aldric*', 'age' => 31, 'land' => 'Gaia', 'faction' => 'Rome',
        'sign' => 'the Ox', 'sign_text' => 'Born under the Ox, in early spring: a ploughman.', 'skills' => ['strength' => 12.34, 'farming' => 40, 'bogus skill!' => 5, 'medical' => -1],
        'flavor' => "He has short brown hair, blue eyes and fair skin.\nA scar runs down @here his *cheek*."]],
    ['id' => 'c', 'kind' => 'character_portraits', 'at' => '1795953600', 'body' => ['slot' => 1, 'size' => 32, 'hash' => 'x',
        'facings' => ['south' => $facing, 'north' => $facing, 'east' => $facing, 'west' => ['#zzzzzz', '0~1024.']]]],
    ['id' => 'd', 'kind' => 'character_summary', 'at' => '1795800000', 'body' => ['slot' => 2, 'name' => 'Second', 'portrait' => [32, 32, '#30271e,#0000ff', '1~1024.']]],
    ['id' => 'e', 'kind' => 'character_summary', 'at' => '1795999999', 'revoked' => ['id' => 'f'], 'body' => ['slot' => 3, 'name' => 'Revoked']],
    ['id' => 'h', 'kind' => 'character_equipment', 'at' => '1795953600', 'body' => ['slot' => 1, 'hash' => 'y', 'items' => [
        ['slot' => 'head', 'name' => 'felt hat', 'text' => "That's a felt hat.\nA soft felt hat with a narrow brim."],
        ['slot' => 'nowhere', 'name' => 'bad slot', 'text' => ''],
        ['slot' => 'right hand', 'name' => '@everyone sword', 'text' => 'A *sharp* sword.'],
    ]]],
    ['id' => 'g', 'kind' => 'admin_note', 'at' => '1795999999', 'body' => ['slot' => 4, 'text' => 'staff only']],
]];
file_put_contents("$root/shared-records/players/e/examplekey.json", json_encode($records));
file_put_contents("$root/shared-records/index.json", json_encode(['accounts' => ['d:123456789012345678' => 'examplekey']]));

// Reading.
check(settle(CharacterRecords::root("$root/group.json")) === $root && settle(CharacterRecords::root('')) === null && settle(CharacterRecords::root("$root/missing.json")) === null, 'the group root comes from the shard group file');
check(settle(CharacterRecords::accountCkey($root, '123456789012345678')) === 'examplekey' && settle(CharacterRecords::accountCkey($root, '999999999999999999')) === null && settle(CharacterRecords::accountCkey($root, '../x')) === null, 'Discord-login accounts resolve through the shared index');
$slots = settle(CharacterRecords::slots($root, 'examplekey'));
check(array_keys($slots) === [1, 2], 'newest saved slot first; revoked and unrelated records are ignored');
check($slots[1]['summary']['name'] === '@everyone *Aldric*' && $slots[1]['summary']['age'] === 31, 'the newest sheet for a slot wins');
check(array_keys($slots[1]['summary']['skills']) === ['farming', 'strength'] && $slots[1]['summary']['skills']['strength'] === 12.3, 'only sane skills are kept, highest first');
check(array_keys($slots[1]['portraits']) === ['south', 'north', 'east'], 'a facing that fails its check is dropped');
check($slots[2]['portraits'] === null && $slots[2]['summary']['portrait'] === ['#0000ff', '1~1024.'], 'an older sheet keeps its front portrait without the backdrop');
check(settle(CharacterRecords::slots($root, '../../etc')) === [] && settle(CharacterRecords::slots($root, 'nobody')) === [], 'bad or unknown ckeys read nothing');

// Decoding and drawing.
check(Portrait::unpack('0~4.ab', 6) === '0000ab' && Portrait::unpack('0~4.ab', 7) === null && Portrait::unpack('~4.', 4) === null && Portrait::unpack('0~9999.', 4) === null, 'runs expand exactly');
check(Portrait::valid(['#ff0000', '2~1024.']) === null && Portrait::valid(['#ff0000', '1~1023.']) === null && Portrait::valid(["#ff0000');", '1~1024.']) === null && Portrait::valid(['#ff0000', '1~1024.']) !== null, 'tampered facings are refused');
/** A tiny PNG reader for the encoder's own output: size and RGBA at a pixel, no image extension. */
function png_pixels(string $png): array
{
    check(substr($png, 0, 8) === "\x89PNG\r\n\x1a\n", 'the portrait is a PNG');
    $at = 8; $chunks = []; $idat = '';
    while ($at < strlen($png)) {
        $length = unpack('N', substr($png, $at, 4))[1];
        $type = substr($png, $at + 4, 4);
        $data = substr($png, $at + 8, $length);
        check(unpack('N', substr($png, $at + 8 + $length, 4))[1] === crc32($type.$data), "the $type chunk's checksum is right");
        $type === 'IDAT' ? $idat .= $data : $chunks[$type] = $data;
        $at += 12 + $length;
    }
    $header = unpack('Nwidth/Nheight/Cdepth/Ctype', $chunks['IHDR']);
    check($header['depth'] === 8 && $header['type'] === 3 && isset($chunks['IEND']), 'an 8-bit indexed PNG');
    $raw = gzuncompress($idat);
    return ['width' => $header['width'], 'height' => $header['height'], 'at' => function (int $x, int $y) use ($raw, $header, $chunks): array {
        $line = $header['width'] + 1;
        check($raw[$y * $line] === "\0", 'scanlines use no filter');
        $i = ord($raw[$y * $line + 1 + $x]);
        return ['index' => $i, 'rgb' => bin2hex(substr($chunks['PLTE'], $i * 3, 3)), 'alpha' => ord($chunks['tRNS'][$i] ?? "\xff")];
    }];
}
$png = png_pixels(Portrait::png($facing, 4));
check($png['width'] === 128 && $png['height'] === 128, 'a facing draws at four times its size');
check($png['at'](5, 5)['alpha'] === 0 && $png['at'](5, 70)['rgb'] === 'ff0000' && $png['at'](5, 100)['rgb'] === '00ff00' && $png['at'](5, 100)['alpha'] === 255, 'empty pixels stay transparent and colours land in their rows');
$pair = png_pixels(Portrait::draw([$facing, ['#0000ff', '1~1024.']]));
check($pair['width'] === 256 && $pair['at'](5, 70)['rgb'] === 'ff0000' && $pair['at'](200, 5)['rgb'] === '0000ff', 'facings are drawn side by side, each with its own colours');
check(Portrait::draw([['#ff0000', '2~1024.']]) === null && Portrait::draw([]) === null, 'a facing using a missing colour draws nothing');
$stored = (new ReflectionMethod(Portrait::class, 'zlib'));
$sample = str_repeat("portrait\0", 20000);
check(gzuncompress($stored->invoke(null, $sample)) === $sample && gzuncompress($stored->invoke(null, $sample, false)) === $sample, 'image data round-trips, compressed or in stored blocks without the zlib extension');

// The card.
$view = new CharacterView(fn (string $id): array => $id === '7' ? ['ckey' => 'examplekey', 'slots' => $slots] : throw new InvalidArgumentException('not linked'));
$reply = settle($view->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, [], null, null)));
$payload = json_encode(json($reply->toMessage()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(str_contains($payload, 'Aldric') && str_contains($payload, '31 years old') && str_contains($payload, 'Rome') && str_contains($payload, 'Born under the Ox'), 'the card shows the sheet');
check(substr_count($payload, 'Born under the Ox') === 1 && str_contains($payload, 'In early spring: a ploughman.'), 'the sign heading is not repeated in its description');
check(! str_contains($payload, '@everyone') && str_contains($payload, '\\\\*Aldric\\\\*'), 'player-chosen names cannot ping or format');
check(str_contains($payload, '### Flavour text') && str_contains($payload, 'He has short brown hair, blue eyes and fair skin.') && ! str_contains($payload, '@here') && str_contains($payload, '\\\\*cheek\\\\*'), 'flavour text shows, escaped so it cannot ping or format');
check(CharacterRecords::summary(['flavor' => str_repeat('x', 1201)], '1')['flavor'] === null && CharacterRecords::summary(['flavor' => '  '], '1')['flavor'] === null, 'overlong or blank flavour text is dropped');
check($slots[1]['equipment'] === [['slot' => 'head', 'name' => 'felt hat', 'text' => "That's a felt hat.\nA soft felt hat with a narrow brim."], ['slot' => 'right hand', 'name' => '@everyone sword', 'text' => 'A *sharp* sword.']] && ($slots[2]['equipment'] ?? null) === null, 'equipment keeps only checked items');
check(str_contains($payload, '### Equipment') && str_contains($payload, '**Head** felt hat') && ! str_contains($payload, 'narrow brim') && str_contains($payload, CustomId::pick('character.view', 'item')) && str_contains($payload, '"1-i0"') && str_contains($payload, '"1-i1"'), 'equipment is listed with a select to examine each item');
$examined = json_encode(json(settle($view->run(new Invocation(Invocation::SOURCE_HUB, '7', null, ['value' => '1-i0'], null, null)))->toMessage()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(str_contains($examined, '▸ **Head** felt hat') && str_contains($examined, 'A soft felt hat with a narrow brim.') && str_contains($examined, CustomId::share('character.view', '1-i0')), 'picking an item shows its examine text and shares with it open');
$sword = json_encode(json(settle($view->run(new Invocation(Invocation::SOURCE_HUB, '7', null, ['value' => '1-i1'], null, null)))->toMessage()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
check(! str_contains($sword, '@everyone') && str_contains($sword, '\\\\*sharp\\\\*'), 'item names and text cannot ping or format');
$missing = json_encode(json(settle($view->run(new Invocation(Invocation::SOURCE_HUB, '7', null, ['value' => '1-i9'], null, null)))->toMessage()));
check(str_contains($missing, 'Aldric') && ! str_contains($missing, 'narrow brim'), 'an unknown item shows the card without one open');
$long = [1 => ['summary' => ['at' => '1795953600', 'name' => str_repeat('n', 100), 'land' => str_repeat('l', 100), 'faction' => str_repeat('f', 100), 'sign' => 'the Ox', 'sign_text' => str_repeat('s', 400), 'flavor' => str_repeat('v', 1200), 'skills' => array_fill_keys(range('a', 'l'), 99.9), 'portrait' => null],
    'portraits' => null, 'equipment' => array_fill(0, 16, ['slot' => 'worn', 'name' => str_repeat('i', 100), 'text' => str_repeat('t', 600)])]];
$full = settle(CharacterView::card(1, $long, true, 3))->toMessage();
$texts = 0;
$data = json($full);
array_walk_recursive($data, function ($value, $key) use (&$texts) { if ($key === 'content' && is_string($value)) { $texts += mb_strlen($value); } });
check($texts > 3000 && $texts <= Reply::TEXT_LIMIT - 300 && str_contains(json_encode(json($full)), str_repeat('t', 600)), 'the fullest card keeps the opened item and fits the text limit');
$escaped = [1 => ['summary' => ['at' => '1795953600', 'name' => str_repeat('*', 400), 'land' => str_repeat('_', 400), 'faction' => str_repeat('#', 400), 'sign' => str_repeat('~', 400), 'sign_text' => str_repeat('-', 400), 'skills' => [], 'portrait' => null],
    'portraits' => null, 'equipment' => [['slot' => 'head', 'name' => 'felt hat', 'text' => 'A soft felt hat with a narrow brim.']]]];
$data = json(settle(CharacterView::card(1, $escaped, true, 0))->toMessage());
$texts = 0;
array_walk_recursive($data, function ($value, $key) use (&$texts) { if ($key === 'content' && is_string($value)) { $texts += mb_strlen($value); } });
check($texts <= Reply::TEXT_LIMIT - 300 && str_contains(json_encode($data), 'A soft felt hat with a narrow brim.'), 'the opened item shows even when escaped long fields crowd out the list');
$starred = $escaped;
$starred[1]['equipment'] = [['slot' => 'head', 'name' => str_repeat('*', 100), 'text' => str_repeat('*', 600)]];
$data = json(settle(CharacterView::card(1, $starred, true, 0))->toMessage());
$texts = 0;
array_walk_recursive($data, function ($value, $key) use (&$texts) { if ($key === 'content' && is_string($value)) { $texts += mb_strlen($value); } });
check($texts <= Reply::TEXT_LIMIT - 300 && str_contains(json_encode($data, JSON_UNESCAPED_SLASHES), str_repeat('\\\\*', 600)), 'an opened item keeps its whole text ahead of a long escaped header');
check(CustomId::decode(CustomId::pick('character.view', 'item')) === ['kind' => 'pick', 'key' => 'character.view'] && CustomId::decode('civ:v:character.view:x y') === null, 'a tagged select decodes to its command');
check(str_contains($payload, '**Farming** 40') && str_contains($payload, '**Strength** 12.3'), 'skills are listed');
if (true) { // portraits are drawn in plain PHP, with no image extension
    check(str_contains($payload, 'attachment://front.png') && array_keys($reply->files()) === ['front.png', 'south.png', 'north.png', 'east.png'], 'the avatar shows each side that was drawn');
}
check(str_contains($payload, CustomId::pick('character.view')) && str_contains($payload, CustomId::share('character.view', '1')), 'the owner can switch characters and share the card');
$shared = json_encode(json(settle($view->run(new Invocation(Invocation::SOURCE_SHARE, '7', null, ['value' => '2'], null, null)))->toMessage()));
check(str_contains($shared, 'Second') && ! str_contains($shared, 'civ:v:') && ! str_contains($shared, 'civ:p:'), 'a shared card shows the chosen slot without the owner\'s controls');
$bogus = json_encode(json(settle($view->run(new Invocation(Invocation::SOURCE_HUB, '7', null, ['value' => '99'], null, null)))->toMessage()));
check(str_contains($bogus, 'Aldric'), 'an unknown slot falls back to the newest character');
check((function () use ($view) { try { settle($view->run(new Invocation(Invocation::SOURCE_SLASH, '8', null, [], null, null))); } catch (InvalidArgumentException $e) { return $e->getMessage() === 'not linked'; } return false; })(), 'an unlinked caller gets the loader\'s message, as a rejection');
$empty = new CharacterView(fn (string $id): array => ['ckey' => 'x', 'slots' => []]);
check(str_contains(json_encode(json(settle($empty->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, [], null, null)))->toMessage())), 'No character sheet yet'), 'no sheet yet is explained');

// Ids and routing.
check(CustomId::decode('civ:a:character.view:2') === ['kind' => 'act', 'key' => 'character.view', 'value' => '2'] && CustomId::decode('civ:p:character.view:x y') === null && CustomId::decode('civ:v:character.view') === ['kind' => 'pick', 'key' => 'character.view'], 'card ids decode and refuse junk values');

final class CardInteraction extends \Discord\Parts\Interactions\Interaction
{
    public array $props = [];
    public array $calls = [];
    public function __isset(string $name): bool { return isset($this->props[$name]); }
    public function __get(string $name) { return $this->props[$name] ?? null; }
    public function getRawAttributes(): array { return []; }
    public function acknowledge(): PromiseInterface { $this->calls[] = ['ack']; return resolve(null); }
    public function acknowledgeWithResponse(bool $ephemeral = false): PromiseInterface { $this->calls[] = ['ackResponse', $ephemeral]; return resolve(null); }
    public function updateOriginalResponse(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['edit', json($builder), count($builder->getFiles())]; return resolve(null); }
    public function updateMessage(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['update', json($builder)]; return resolve(null); }
    public function respondWithMessage(MessageBuilder|string $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['respond', json($builder), $ephemeral]; return resolve(null); }
}
$member = (new ReflectionClass(Member::class))->newInstanceWithoutConstructor();
$service = new CommandService(fn (Member $m, array $ranks): bool => false, ['characters' => fn (string $id): array => ['ckey' => 'examplekey', 'slots' => $slots]]);
$schema = $service->registry->schema(Registry::ROOT);
$group = array_values(array_filter($schema['options'], fn ($o) => $o['name'] === 'character'))[0] ?? null;
check($group && $group['type'] === 2 && $group['options'][0]['name'] === 'view' && Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, '/civ character view sits in the character group');
$click = function (string $id, array $values = []) use ($member): CardInteraction {
    $i = (new ReflectionClass(CardInteraction::class))->newInstanceWithoutConstructor();
    $i->props = ['type' => \Discord\Parts\Interactions\Interaction::TYPE_MESSAGE_COMPONENT, 'data' => (object) ['custom_id' => $id, 'values' => $values], 'member' => $member, 'message' => (object) ['flags' => 64], 'user' => (object) ['id' => '7']];
    return $i;
};
$pick = $click(CustomId::pick('character.view'), ['2']);
settle($service->router->handle($pick));
check($pick->calls[0] === ['ack'] && $pick->calls[1][0] === 'edit' && str_contains(json_encode($pick->calls[1][1]), 'Second'), 'picking a character updates the private card in place');
$junk = $click(CustomId::pick('character.view'), ['../2']);
$service->router->handle($junk);
check($junk->calls[0][0] === 'update' && str_contains(json_encode($junk->calls[0][1]), "isn't valid"), 'a forged select value is refused');
$share = $click(CustomId::share('character.view', '1'));
settle($service->router->handle($share));
check($share->calls[0] === ['ackResponse', false] && str_contains(json_encode($share->calls[1][1]), 'Aldric') && ! str_contains(json_encode($share->calls[1][1]), 'civ:p:'), 'Share posts the card in the channel without controls');
if (true) {
    check($share->calls[1][2] === 4, 'the shared card carries its portrait files');
}

array_map('unlink', glob("$root/shared-records/players/e/*") ?: []);
@rmdir("$root/shared-records/players/e");
@rmdir("$root/shared-records/players");
@unlink("$root/shared-records/index.json");
@rmdir("$root/shared-records");
@unlink("$root/group.json");
@rmdir($root);

echo "PASS character card: shared-record reading, portrait decoding and drawing, card layout, privacy, select and share\n";
