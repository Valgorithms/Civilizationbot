<?php
declare(strict_types=1);

// Designs from Discord: the worker request, the pictures read from the spool, refusals, and the /civ design
// card with its designer choice, another layout, a change and a share. Temporary files and a fake worker on the loop only: no
// bot bootstrap, Discord, network, model or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\Design;
use Civ13\Command\CommandService;
use Civ13\Command\Gate;
use Civ13\Command\Hub;
use Civ13\Command\Invocation;
use Civ13\Command\PrefixParser;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Civ13\World\PlayerHelp;
use Civ13\World\PlayerHelpError;
use React\EventLoop\Loop;
use React\Promise\PromiseInterface;

require __DIR__.'/fixtures/bridge-doubles.php';

/** settle(), with the fake worker's timer stopped short once the promise is done. */
function finish(PromiseInterface $promise): mixed
{
    $waiting = false;
    $promise = $promise->finally(function () use (&$waiting) { if ($waiting) { Loop::futureTick(fn () => Loop::stop()); } });
    $waiting = true;

    return settle($promise);
}
function refusal(PromiseInterface $promise): string
{
    try { finish($promise); } catch (PlayerHelpError $e) { return $e->getMessage(); }

    return '';
}

$spool = sys_get_temp_dir().'/civ-design-'.bin2hex(random_bytes(4));
mkdir($spool);
$health = fn (array $more = ['design_planner' => 1]) => file_put_contents("$spool/health.json", json_encode(['enabled' => true, 'request_timeout_seconds' => 75] + $more));
$health();
$help = new PlayerHelp(Loop::get(), fn () => [], $spool, 0.01, null, 'salt');
$png = "\x89PNG\r\n\x1a\nroom";
$picked = ['designer' => 'house', 'room' => ['storeys' => ['workshop', 'bedroom']], 'cannot' => ['a moat']];
$answer = function (array $request, string $slot) use ($spool, $png, $picked): array {
    foreach ([1, 2] as $picture) {
        file_put_contents("$spool/$slot.room-$picture.png", $png.$picture);
    }

    return ['status' => 'ok', 'design' => ['ok' => true, 'designer' => 'house', 'title' => 'Workshop, bedroom', 'facts' => ['Inside 7 by 6 tiles.', 'Two storeys.'], 'parts' => '', 'built' => 'Peg it out.', 'left' => ['a moat'], 'more' => true, 'picked' => $picked,
        'code' => 'C13HOUSE/1/x/'.$request['design_plan']['seed'].'/',
        'pictures' => [['caption' => 'Ground floor: workshop', 'file' => "$slot.room-1.png", 'bytes' => 13], ['caption' => '', 'file' => "$slot.room-2.png", 'bytes' => 13]]]];
};
$reply = $answer;
$seen = [];
$worker = Loop::addPeriodicTimer(0.005, function () use ($spool, &$seen, &$reply) {
    foreach (glob("$spool/*.ready") as $ready) {
        $slot = basename($ready, '.ready');
        $request = json_decode((string) @file_get_contents("$spool/$slot.request.json"), true);
        if (is_array($request) && ! isset($seen[$request['id']])) {
            $seen[$request['id']] = $request;
            file_put_contents("$spool/$slot.response.json", json_encode(['id' => $request['id']] + $reply($request, $slot)));
        }
    }
});
$me = '111111111111111111';
$other = '222222222222222222';

// The worker request and its design.
$made = finish($help->design($me, 'a stone smithy', 1));
check(end($seen)['question'] === 'a stone smithy' && end($seen)['design_plan'] === ['seed' => '1'] && ! isset(end($seen)['discord_context']) && ! str_contains(json_encode(end($seen)), $me), 'words go to the worker with a seed, and nothing about the asker');
check(array_column($made['pictures'], 'bytes') === [$png.'1', $png.'2'] && $made['code'] === 'C13HOUSE/1/x/1/', 'the design comes back with its pictures and code');
check(glob("$spool/[0-9]*") === [], 'the slot and its pictures are removed once read');
$first = $help->design($me, 'a stone smithy', 1);
check(refusal($help->design($me, 'a barn', 1)) === 'Your last request is still being worked on.' && finish($first)['code'] === 'C13HOUSE/1/x/1/', 'a second request waits its turn, and the first still comes');
$health([]);
check(str_contains(refusal($help->design($me, 'x', 1)), 'not running'), 'a worker without the planner is not asked');
check(finish($help->find()) !== null, 'and still answers questions');
$health();
$bad = function (array $change) use (&$reply, $answer, $help, $me): string {
    $reply = fn (array $r, string $s) => array_replace_recursive($answer($r, $s), $change);

    return refusal($help->design($me, 'x', 1));
};
check(str_contains($bad(['design' => ['ok' => false, 'reason' => 'not-a-building']]), "doesn't read like a room") && str_contains($bad(['design' => ['ok' => false, 'reason' => 'not-a-design']]), 'something to build'), 'a request that is nothing to build says so');
check(str_contains($bad(['design' => ['ok' => false, 'reason' => 'no-room']]), 'Try a bigger one'), 'a size with no layout says so');
check(str_contains($bad(['status' => 'rate_limited', 'retry_seconds' => 4]), 'in 4 seconds'), 'the worker\'s limits are told');
file_put_contents("$spool/8.room-1.png", $png.'1');
foreach (['../../secret.png', '1.room-9.png', '8.room-1.png', 'x'] as $file) {
    check(str_contains($bad(['design' => ['pictures' => [['file' => $file]]]]), "couldn't draw"), "a picture is never read from $file");
}
check(str_contains($bad(['design' => ['pictures' => [['bytes' => 5]]]]), "couldn't draw") && str_contains($bad(['design' => ['code' => 'https://x']]), "couldn't draw"), 'a cut picture or something that is no design code is refused');
$reply = function (array $r, string $s) use ($answer, $spool, $png): array {
    $made = $answer($r, $s);
    file_put_contents("$spool/$s.room-1.png", str_pad($png, 1048577, 'x'));
    $made['design']['pictures'][0]['bytes'] = 1048577;

    return $made;
};
check(str_contains(refusal($help->design($me, 'x', 1)), "couldn't draw"), 'a picture past the size limit is refused, whatever it says it is');
$reply = $answer;

// The card.
$design = new Design($help);
$run = fn (string $source, string $who, array $args) => finish($design->run(new Invocation($source, $who, null, $args)));
$card = $run(Invocation::SOURCE_SLASH, $me, ['request' => " a stone\nsmithy "]);
$json = text($card);
check(str_contains($json, '## Workshop, bedroom\n> a stone smithy\nInside 7 by 6 tiles.\nTwo storeys.') && str_contains($json, '**Ground floor: workshop**') && str_contains($json, 'in game. Peg it out.') && str_contains($json, '**Left out:** a moat') && str_contains($json, '```\nC13HOUSE/1/x/1/\n```'), 'the card says what was made, what was left out and the code');
preg_match('/civ:a:design:(d[0-9a-f]{10})/', $json, $m);
$id = $m[1] ?? '';
check($id !== '' && str_contains($json, "civ:o:design:$id") && str_contains($json, "civ:p:design:$id"), 'the card can be laid out again, changed and shared');
check(array_keys($card->files()) === ["$id-1-1.png", "$id-1-2.png"] && str_contains($json, "attachment://$id-1-2.png"), 'each picture goes along');
$asked = count($seen);
$shared = $run(Invocation::SOURCE_SHARE, $me, ['value' => $id]);
check(count($seen) === $asked && $shared->files() === $card->files() && ! str_contains(text($shared), 'civ:'), 'sharing posts the kept card without asking again or buttons');
$again = $run(Invocation::SOURCE_HUB, $me, ['value' => $id]);
check(end($seen)['design_plan'] === ['seed' => '2', 'picked' => $picked] && str_contains(text($again), 'C13HOUSE/1/x/2/') && str_contains(text($again), 'a moat'), 'another layout keeps the choices and needs no model');
preg_match('/civ:a:design:(d[0-9a-f]{10})/', text($again), $m);
$second = $m[1] ?? '';
check(! $card->isUnder() && $again->isUnder() && $second !== $id && $second !== '', 'each version is a card of its own, and the one it came from stays');
$run(Invocation::SOURCE_HUB, $me, ['value' => $id]);
check(end($seen)['design_plan']['seed'] === '3', 'the first card goes on to a layout not shown yet');
$reply = fn (array $r, string $s) => ['status' => 'rate_limited', 'retry_seconds' => 4];
$failed = $run(Invocation::SOURCE_HUB, $me, ['value' => $id]);
$fresh = $run(Invocation::SOURCE_HUB, $me, ['request' => 'a barn']);
$reply = $answer;
check(str_contains(text($failed), 'in 4 seconds') && $failed->isUnder() && ! $fresh->isUnder(), 'a layout that fails leaves the card it came from');
$changed = $run(Invocation::SOURCE_HUB, $me, ['value' => $id, 'request' => 'make it bigger']);
check(end($seen)['question'] === 'a stone smithy. Change: make it bigger' && end($seen)['design_plan'] === ['seed' => '1'] && ! str_contains(text($changed), $id) && $changed->isUnder(), 'a change goes with the request it changes');
check(str_contains(text($run(Invocation::SOURCE_HUB, $other, ['value' => $id])), 'Only the person who asked'), 'nobody else can change it');
check(str_contains(text($run(Invocation::SOURCE_HUB, $me, ['value' => 'd0000000000'])), "isn't kept"), 'a forgotten design says so');
$asked = count($seen);
check(str_contains(text($run(Invocation::SOURCE_HUB, $me, ['value' => 'd0000000000', 'request' => 'make it bigger'])), "isn't kept") && count($seen) === $asked, 'a change to a forgotten design is not read as a new request');
preg_match('/civ:o:design:(d[0-9a-f]{10})/', text($run(Invocation::SOURCE_HUB, $me, ['value' => $id, 'request' => str_repeat('b', 200)])), $m);
check(str_contains(text($run(Invocation::SOURCE_HUB, $me, ['value' => $m[1], 'request' => str_repeat('c', 200)])), 'lot of changes'), 'changes stay within what the planner reads');
$made = fn (array $change): array => $change + ['designer' => 'ship', 'title' => 'Warship, large', 'facts' => ['Big.'], 'parts' => 'helm, `E` engine x2', 'built' => '', 'left' => [], 'more' => true, 'code' => 'C13SHIP/2/x/', 'pictures' => []];
$ship = text(Design::card('a warship', $made(['more' => false]), 'd1', 1, Invocation::SOURCE_SLASH));
check(str_contains($ship, '**Parts:** helm, `E` engine x2') && ! str_contains($ship, 'Left out') && ! str_contains($ship, 'civ:a:') && str_contains($ship, 'civ:o:design:d1'), 'the only design of its kind has no button for another');
check(str_contains(text(Design::card('a warship', $made([]), 'd1', 1, Invocation::SOURCE_SLASH)), 'Another design') && str_contains($json, 'Another layout'), 'a house has layouts, anything else designs');
$long = Design::card(str_repeat('w', 400), $made(['code' => 'C13SHIP/2/x/'.str_repeat('1', 9000).'/']), 'd1', 1, Invocation::SOURCE_PREFIX);
$longJson = text($long);
check(array_keys($long->files()) === ['d1-1.txt'] && str_contains($longJson, '"url":"attachment://d1-1.txt"') && ! str_contains($longJson, 'attachment://attachment://') && ! str_contains($longJson, 'civ:p:'), 'a long code goes along as a file with a single attachment:// prefix, and a public reply has no share');
$w = fn (int $n): string => str_repeat('w', $n);
$worst = Design::card($w(400), $made(['title' => $w(200), 'facts' => [$w(900)], 'parts' => $w(900), 'built' => $w(200), 'left' => [$w(400)], 'code' => $w(Design::CODE_CHARS), 'pictures' => array_fill(0, 4, ['caption' => $w(99), 'bytes' => 'x'])]), 'd1', 1, Invocation::SOURCE_SLASH);
$chars = function (array $components) use (&$chars): int { return array_sum(array_map(fn ($c) => (($c['type'] ?? 0) === 10 ? mb_strlen($c['content']) : 0) + $chars($c['components'] ?? []), $components)); };
check($chars(json_decode(json_encode($worst->toMessage()), true)['components']) <= Reply::TEXT_LIMIT, 'the fullest card fits one message');

// The designer they chose, from the slash command and kept through a change.
$chosen = $run(Invocation::SOURCE_SLASH, $me, ['request' => 'something to haul coal', 'designer' => 'train']);
check(end($seen)['design_plan'] === ['seed' => '1', 'designer' => 'train'], 'the chosen designer goes to the worker');
preg_match('/civ:o:design:(d[0-9a-f]{10})/', text($chosen), $m);
$run(Invocation::SOURCE_HUB, $me, ['value' => $m[1], 'request' => 'longer', 'designer' => null]);
check(end($seen)['design_plan'] === ['seed' => '1', 'designer' => 'train'], 'a change keeps the chosen designer');
$run(Invocation::SOURCE_HUB, $me, ['value' => $m[1], 'request' => 'make it a truck', 'designer' => 'car']);
check(end($seen)['design_plan']['designer'] === 'car', 'or takes another');

// Registration.
$schema = (new CommandService(fn () => true, ['help' => $help]))->registry->schema(Registry::ROOT);
$option = array_values(array_filter($schema['options'], fn (array $o) => $o['name'] === 'design'))[0] ?? null;
check($option !== null && array_column($option['options'], 'name') === ['request', 'designer'] && ! $option['options'][1]['required'] && count($option['options'][1]['choices']) === 16 && Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, '/civ design takes the request and a designer, within the schema budget');
$form = json_decode(json_encode((new Hub($registry = (new CommandService(fn () => true, ['help' => $help]))->registry, new Gate(fn () => true)))->form($registry->get('design'))), true);
$select = $form[1]['component'] ?? [];
check($select['custom_id'] === 'designer' && $select['required'] === false && $select['min_values'] === 0 && count($select['options']) === 16 && $form[0]['component']['required'] === true, 'the form may leave the designer empty, in the shape Discord takes');
$parsed = (new PrefixParser((new CommandService(fn () => true, ['help' => $help]))->registry))->parse(Registry::ROOT, 'design a night train');
check($parsed['raw'] === ['request' => 'a night train', 'designer' => null], '!civ design reads every word as the request');

Loop::cancelTimer($worker);
array_map('unlink', glob("$spool/*"));
rmdir($spool);
echo "PASS design: worker request, pictures, refusals, card, designer choice, another layout, change, share and schema\n";
