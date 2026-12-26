<?php

declare(strict_types=1);

require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';

use Civ13\Command\Actions\AiView;
use Civ13\Command\Actions\CharacterLook;
use Civ13\Command\Actions\CharacterView;
use Civ13\Command\Actions\FortressListAction;
use Civ13\Command\Actions\FortressLook;
use Civ13\Command\Actions\FortressOrders;
use Civ13\Command\Actions\FortressStatus;
use Civ13\Command\Actions\ServerStatus;
use Civ13\Command\Actions\WorldOverview;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;

function p2Check(bool $ok, string $msg): void
{
    if (! $ok) {
        throw new RuntimeException($msg);
    }
}

function p2Settle(\React\Promise\PromiseInterface $p): mixed
{
    $done = false;
    $val = null;
    $err = null;
    $p->then(
        function ($v) use (&$done, &$val): void {
            $done = true;
            $val = $v;
        },
        function ($e) use (&$done, &$err): void {
            $done = true;
            $err = $e;
        }
    );
    if (! $done) {
        throw new RuntimeException('Promise did not settle synchronously');
    }
    if ($err !== null) {
        throw $err instanceof Throwable ? $err : new RuntimeException((string) $err);
    }

    return $val;
}

// 1. ServerStatus native CV2 card + cross-link action buttons (Refresh, World, Fortresses, Share).
$statusCard = MessageBuilder::new()->setIsComponentsV2Flag(true)->addComponent(
    Container::new()->setAccentColor(0x2ecc71)->addComponent(
        Section::new()
            ->addComponent(TextDisplay::new("## Persistence\n🟢 **Online**"))
            ->setAccessory(Button::link('https://civ13.com/persistence/')->setLabel('Play'))
    )
);
$action = new ServerStatus(static fn () => $statusCard, hasWorld: true, hasFortress: true);
$reply = p2Settle($action->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, [])));
$json = json_encode($reply->toMessage(), JSON_UNESCAPED_SLASHES);
p2Check(str_contains($json, 'https://civ13.com/persistence/') && str_contains($json, '"type":9'), 'ServerStatus must preserve Section Play button accessory');
p2Check(str_contains($json, CustomId::run(ServerStatus::KEY)) && str_contains($json, CustomId::run(WorldOverview::KEY)) && str_contains($json, CustomId::run(FortressListAction::KEY)) && str_contains($json, CustomId::repost(ServerStatus::KEY)), 'ServerStatus missing cross-link controls');

$shared = p2Settle($action->run(new Invocation(Invocation::SOURCE_SHARE, '1', null, [])));
p2Check(! str_contains(json_encode($shared->toMessage()), CustomId::run(ServerStatus::KEY)), 'Shared ServerStatus should omit interactive controls');

// 2. FortressListAction picker -> FortressStatus -> Orders, Look, All fortresses.
$fortList = FortressListAction::card(
    ['fortresses' => [
        ['id' => 'a1b2c3d4', 'name' => 'Boatmurdered', 'owner' => 'urist', 'state' => 'running', 'public' => true, 'members' => 4, 'created' => null, 'queue_number' => null],
        ['id' => 'e5f60718', 'name' => 'Hammerdeep', 'owner' => 'zon', 'state' => 'parked', 'public' => true, 'members' => 2, 'created' => null, 'queue_number' => null],
    ], 'max_running' => 2, 'allow_private' => true],
    ['fort1' => ['name' => 'Boatmurdered', 'port' => 43001, 'kind' => 'PS13_FORT', 'fortress_id' => 'a1b2c3d4', 'players' => 3]]
);
$fortListJson = json_encode($fortList->toMessage(), JSON_UNESCAPED_SLASHES);
p2Check(str_contains($fortListJson, CustomId::pick(FortressStatus::KEY)) && str_contains($fortListJson, '"value":"a1b2c3d4"'), 'FortressListAction missing fortress status picker');

$liveFort = FortressStatus::card(['source' => 'live', 'summary' => [
    'id' => 'a1b2c3d4', 'name' => 'Boatmurdered', 'title' => 'The Hold', 'season' => 'Spring', 'year' => 102,
    'population' => 14, 'players' => 3, 'wealth' => 4500, 'stockpiles' => null, 'squads' => null, 'threats' => null, 'chronicle_recent' => [],
]]);
$liveFortJson = json_encode($liveFort->toMessage(), JSON_UNESCAPED_SLASHES);
p2Check(str_contains($liveFortJson, CustomId::act(FortressOrders::KEY, 'list')) && str_contains($liveFortJson, CustomId::act(FortressLook::KEY, 'dwarf')) && str_contains($liveFortJson, CustomId::run(FortressListAction::KEY)), 'Live FortressStatus missing Orders/Look/All fortresses cross-links');

// 3. CharacterView cross-links to Look around & World overview.
$charReply = p2Settle(CharacterView::card(2, [2 => ['summary' => ['name' => 'Alden', 'age' => 29, 'land' => 'Gaia'], 'portraits' => []]], true, null, null, null, hasLook: true, hasWorld: true));
$charJson = json_encode($charReply->toMessage(), JSON_UNESCAPED_SLASHES);
p2Check(str_contains($charJson, CustomId::act(CharacterLook::KEY, '2')) && str_contains($charJson, CustomId::run(WorldOverview::KEY)), 'CharacterView missing Look around / World cross-links');

// 4. WorldOverview aggregate summary banner & Refresh button.
$worldCard = WorldOverview::card([
    'sampled_at' => 1700000000,
    'fresh' => true,
    'mainland' => 'gaia',
    'regions' => [
        'gaia' => ['id' => 'gaia', 'name' => 'Gaia', 'kind' => 'Land', 'state' => 'Online', 'players' => 5, 'epoch' => 'Medieval', 'season' => 'Spring', 'stage' => null, 'paused' => false],
        'europe' => ['id' => 'europe', 'name' => 'Europe', 'kind' => 'Land', 'state' => 'Online', 'players' => 3, 'epoch' => 'Medieval', 'season' => 'Spring', 'stage' => null, 'paused' => false],
        'mars' => ['id' => 'mars', 'name' => 'Mars', 'kind' => 'Land', 'state' => 'Offline', 'players' => null, 'epoch' => null, 'season' => null, 'stage' => null, 'paused' => false],
    ],
], true);
$worldJson = json_encode($worldCard->toMessage(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
p2Check(str_contains($worldJson, '2 regions online · 8 players') && str_contains($worldJson, CustomId::run(WorldOverview::KEY)), 'WorldOverview missing aggregate summary or Refresh button');

// 5. AiView >25 options guard and plain player copy.
$manySlots = [];
for ($s = 1; $s <= 8; $s++) {
    $manySlots[] = ['slot' => $s, 'name' => "Worker $s", 'active' => false, 'return_wait' => 0];
}
$aiReply = AiView::card(['slots' => $manySlots, 'jobs' => true, 'starts' => true]);
$aiJson = json_encode($aiReply->toMessage(), JSON_UNESCAPED_SLASHES);
$aiDecoded = json_decode($aiJson, true);
$selectOptions = $aiDecoded['components'][1]['components'][0]['options'] ?? [];
p2Check(count($selectOptions) === Registry::MAX_OPTIONS, 'AiView must cap select options at 25, got '.count($selectOptions));
p2Check(! str_contains($aiJson, 'awake-ready') && str_contains($aiJson, 'Discord menu limit'), 'AiView wording or truncation notice missing');

echo "PASS phase 2 cards: CV2 live status, ServerStatus cross-links, Fortress picker/links, Character links, World summary, AiView 25-option cap\n";
