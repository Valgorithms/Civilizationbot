<?php

declare(strict_types=1);

$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);
$loader->addPsr4('Civ14\\', __DIR__.'/../../src/Civ14/', true);

use Civ13\Civ13;
use Civ13\Command\Actions\NotifySettings;
use Civ13\Command\BaseAction;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Reply;
use Civ13\Command\Router;
use Civ13\CommandServiceManager;
use Civ13\MessageCommand\Commands\GetRound;
use Civ13\Panels;
use Civ13\Verifier;
use Civ13\World\Notices;
use Civ14\GameServer as Civ14GameServer;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Helpers\Collection;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\User\Member;
use Discord\Stats;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

function aCheck(bool $ok, string $msg): void
{
    if (! $ok) {
        throw new RuntimeException("FAIL: $msg");
    }
}

$dump = in_array('--dump-json', $argv, true);
$dumped = [];

// 1. Reply::countComponents(), Reply::textLength(), and Reply::fromLegacy() accent + thumbnail.
$nested = [
    Container::new()->setAccentColor(0x2ecc71)
        ->addComponent(Section::new()->addComponent(TextDisplay::new('Hello'))->setAccessory(Button::link('https://civ13.com')->setLabel('Play')))
        ->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, 'btn_1')->setLabel('OK'))),
];
aCheck(Reply::countComponents($nested) === 6, 'Expected 6 recursive components (Container, Section, TextDisplay, Link Button, ActionRow, Button)');
aCheck(Reply::textLength($nested) === 5, 'Expected 5 TextDisplay chars');

$legacy = Reply::fromLegacy(
    MessageBuilder::new()->addEmbed([
        'title' => 'Server Alpha',
        'description' => 'Running smoothly',
        'color' => 0x2ecc71,
        'thumbnail' => ['url' => 'https://example.com/thumb.png'],
        'footer' => ['text' => 'Civ13'],
    ])
);
$legacyPayload = json_decode(json_encode($legacy->toMessage(), JSON_THROW_ON_ERROR), true);
aCheck(($legacyPayload['components'][0]['accent_color'] ?? null) === 0x2ecc71, 'Reply::fromLegacy preserves embed color as Container accent');
aCheck(($legacyPayload['components'][0]['components'][0]['type'] ?? null) === 9, 'Reply::fromLegacy renders embed thumbnail via Section');
aCheck(($legacyPayload['components'][0]['components'][0]['accessory']['type'] ?? null) === 11, 'Reply::fromLegacy attaches Thumbnail accessory');
$dumped['legacy_converted'] = $legacyPayload;

// 2. Hub::form() uses Checkbox (23) for Param::BOOLEAN and RadioGroup (21) for required 2-5 choice; Router::formValues handles bool false.
$service = new CommandService(static fn (?Member $m, array $roles): bool => true, []);
$formAction = new class extends BaseAction {
    public function path(): array { return ['auditform']; }
    public function category(): string { return 'General'; }
    public function label(): string { return 'Audit form'; }
    public function description(): string { return 'Test modal fields'; }
    public function params(): array
    {
        return [
            Param::choice('mode', 'Pick mode', ['Normal' => 'normal', 'Urgent' => 'urgent'], true),
            Param::boolean('notify', 'Send DM notification', false),
            Param::choice('opt', 'Optional mode', ['A' => 'a', 'B' => 'b'], false),
        ];
    }
    public function run(Invocation $invocation): PromiseInterface { return resolve(Reply::text('ok')); }
};
$fields = json_decode(json_encode($service->hub->form($formAction), JSON_THROW_ON_ERROR), true);
aCheck(($fields[0]['type'] ?? null) === 18 && ($fields[0]['component']['type'] ?? null) === 21, 'Required 2-5 choice renders as RadioGroup (21) inside Label (18)');
aCheck(($fields[1]['type'] ?? null) === 18 && ($fields[1]['component']['type'] ?? null) === 23, 'Param::BOOLEAN renders as Checkbox (23) inside Label (18)');
aCheck(($fields[2]['type'] ?? null) === 18 && ($fields[2]['component']['type'] ?? null) === 3, 'Optional choice stays StringSelect (3) inside Label (18)');
$dumped['hub_form_modal'] = ['title' => 'Audit form', 'components' => $fields];

$parsed = Router::formValues([
    (object) ['component' => (object) ['custom_id' => 'notify_off', 'value' => false]],
    (object) ['component' => (object) ['custom_id' => 'notify_on', 'value' => true]],
    (object) ['component' => (object) ['custom_id' => 'mode', 'value' => 'urgent']],
    (object) ['component' => (object) ['custom_id' => 'opt', 'values' => ['b']]],
]);
aCheck($parsed === ['notify_off' => 'false', 'notify_on' => 'true', 'mode' => 'urgent', 'opt' => 'b'], 'Router::formValues preserves boolean false/true');

// 3. Panels::verifyModal uses Label (18), Panels::modalValue reads Label->component, and Panels::playerPanel uses Section + accent.
$discord = new class extends Discord {
    public function __construct() {}
    public function on($event, callable $listener): self { return $this; }
    public function __destruct() {}
};
$bot = (new ReflectionClass(Civ13::class))->newInstanceWithoutConstructor();
$bot->discord = $discord;
$bot->logger = new Logger('audit', [new NullHandler()]);
$verifier = new class extends Verifier {
    public function __construct() {}
    public function get(string $key, mixed $value = null): mixed { return null; }
};
$bot->verifier = $verifier;
$panel = (new ReflectionClass(Panels::class))->newInstanceWithoutConstructor();
$panel->civ13 = $bot;
$panel->discord = $discord;
$panel->logger = $bot->logger;

$member = new class($discord) extends Member {
    public function __construct(Discord $discord, array $attributes = [], bool $created = false) {}
    public function __get(string $name) { return $name === 'id' ? '100' : null; }
};
$playerPanel = json_decode(json_encode((new ReflectionMethod(Panels::class, 'playerPanel'))->invoke($panel, $member), JSON_THROW_ON_ERROR), true);
aCheck(($playerPanel['flags'] & 32768) === 32768, 'playerPanel sets IS_COMPONENTS_V2');
aCheck(($playerPanel['components'][0]['accent_color'] ?? null) === 0x5865f2, 'playerPanel sets unverified accent color');
aCheck(($playerPanel['components'][0]['components'][0]['type'] ?? null) === 9, 'playerPanel binds header and Verify CTA via Section');
$dumped['player_panel'] = $playerPanel;

$capturedModal = null;
$fakeInteraction = new class($discord) extends Interaction {
    public Member $m;
    public mixed $captured = null;
    public function __construct(Discord $discord, array $attributes = [], bool $created = false) {}
    public function __get(string $name) { return $name === 'member' ? $this->m : null; }
    public function showModal(string $title, string $custom_id, $components, ?callable $submit = null): PromiseInterface
    {
        $this->captured = ['title' => $title, 'custom_id' => $custom_id, 'components' => json_decode(json_encode($components, JSON_THROW_ON_ERROR), true)];
        return resolve(null);
    }
};
$fakeInteraction->m = $member;
(new ReflectionMethod(Panels::class, 'verifyModal'))->invoke($panel, $fakeInteraction);
$capturedModal = $fakeInteraction->captured;
aCheck(($capturedModal['components'][0]['type'] ?? null) === 18, 'Panels::verifyModal wraps TextInput in Label (18)');
aCheck(! isset($capturedModal['components'][0]['component']['label']), 'Panels::verifyModal omits deprecated TextInput.label inside Label');
$dumped['verify_modal'] = $capturedModal;

$submitInteraction = new class($discord) extends Interaction {
    public function __construct(Discord $discord, array $attributes = [], bool $created = false) {}
    public function __isset(string $name): bool { return $name === 'data'; }
    public function __get(string $name)
    {
        return $name === 'data'
            ? (object) ['components' => [(object) ['type' => 18, 'component' => (object) ['custom_id' => 'ckey', 'value' => 'johndoe']]]]
            : null;
    }
};
aCheck((new ReflectionMethod(Panels::class, 'modalValue'))->invoke($panel, $submitInteraction, 'ckey') === 'johndoe', 'Panels::modalValue reads Label->component');

// 4. NotifySettings::card uses Section accessories and fits <=40 components WITH notice + Hub nav.
$notices = new Notices([], static fn (array $p): bool => true, static fn (string $k): array => [], static fn (string $id, MessageBuilder $m) => resolve(null));
$nsReply = NotifySettings::card($notices->settings('100'), 'My work order was filled is on.');
$nsMsg = $nsReply->toMessage($service->hub->resultNavigation(new NotifySettings($notices)));
$nsJson = json_decode(json_encode($nsMsg, JSON_THROW_ON_ERROR), true);
$sections = array_filter($nsJson['components'][0]['components'], static fn (array $c): bool => ($c['type'] ?? 0) === 9);
aCheck(count($sections) === count(Notices::KINDS), 'NotifySettings emits one Section per notice kind');
aCheck(Reply::countComponents($nsJson['components']) <= Reply::COMPONENT_LIMIT, 'NotifySettings + notice + nav stays within 40 components: '.Reply::countComponents($nsJson['components']));
aCheck(Reply::textLength($nsJson['components']) <= Reply::TEXT_LIMIT, 'NotifySettings stays within 4000 chars');
$dumped['notify_settings'] = $nsJson;

// 5. Civ14\GameServer::toStatusCard() & createCurrentRoundCardMessageBuilder() (offline + online).
$civ14 = (new ReflectionClass(Civ14GameServer::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(Civ14GameServer::class, 'civ13'))->setValue($civ14, $bot);
$civ14->name = 'Civ14 Test';
$civ14->ip = '127.0.0.1';
$civ14->port = 1212;
$civ14->host = 'Aurora';
$civ14->playing = 3;
$civ14->soft_max_players = 50;
$civ14->map = 'Frontier';
$civ14->round_id = 42;
$civ14->round_start_time = null;
$civ14->players = ['Alice', 'Bob'];
$bot->ss14verifier = new class($bot) extends \Civ14\Verifier {
    public function __construct(Civ13 &$civ13) {}
    public function toCollection(string $discrim = 'ss14'): \Discord\Helpers\ExCollectionInterface { return new Collection([]); }
};
$statusProp = new ReflectionProperty(Civ14GameServer::class, '__status');
$statusProp->setValue($civ14, []);
$offCard = json_decode(json_encode($civ14->createCurrentRoundCardMessageBuilder(), JSON_THROW_ON_ERROR), true);
aCheck(($offCard['flags'] & 32768) === 32768 && ($offCard['components'][0]['accent_color'] ?? null) === 0x4f545c, 'Civ14 offline card uses V2 dark accent');
$statusProp->setValue($civ14, ['name' => 'Civ14 Test']);
$onCard = json_decode(json_encode($civ14->createCurrentRoundCardMessageBuilder(), JSON_THROW_ON_ERROR), true);
aCheck(($onCard['components'][0]['accent_color'] ?? null) === 0x2ecc71 && str_contains(json_encode($onCard), 'Alice, Bob'), 'Civ14 online card uses V2 green accent and player list');
$dumped['civ14_online'] = $onCard;

// 6. GetRound CV2 card + Log Section accessory.
$adminBot = new class extends Civ13 {
    public function __construct() {}
    public function hasRank(Member $member, array $allowed_ranks = []): bool { return true; }
};
$adminBot->discord = $discord;
$adminBot->verifier = $verifier;
$getRound = new GetRound($adminBot);
$roundMsg = json_decode(json_encode((new ReflectionMethod(GetRound::class, 'createBuilder'))->invoke(
    $getRound,
    $member,
    '999',
    ['Test Server' => ['server_key' => 'test', 'start' => '12:00', 'end' => '13:00', 'players' => ['alice' => ['ip' => ['1.2.3.4'], 'cid' => ['123'], 'login' => '12:00', 'logout' => '13:00']], 'log' => '/2026/round.log']],
    'alice'
), JSON_THROW_ON_ERROR), true);
aCheck(($roundMsg['flags'] & 32768) === 32768 && ($roundMsg['components'][0]['type'] ?? null) === 17, 'GetRound emits V2 Container');
aCheck(str_contains(json_encode($roundMsg), 'logs test;2026;round.log') && str_contains(json_encode($roundMsg), '"type":9'), 'GetRound attaches Admin Log button as Section accessory');
$dumped['get_round'] = $roundMsg;

// 7. CommandServiceManager::getHelpMessageBuilder() inline and overflow File attachment.
$csm = (new ReflectionClass(CommandServiceManager::class))->newInstanceWithoutConstructor();
$csm->civ13 = $bot;
$csm->global_commands = ['ping' => ['name' => 'ping', 'general_usage' => 'Pong']];
$csm->guild_commands = [];
$helpInline = json_decode(json_encode($csm->getHelpMessageBuilder(), JSON_THROW_ON_ERROR), true);
aCheck(($helpInline['flags'] & 32768) === 32768 && str_contains(json_encode($helpInline), 'ping'), 'Help inline card is V2');
$dumped['help_inline'] = $helpInline;

$csm->global_commands = [];
for ($k = 0; $k < 120; $k++) {
    $csm->global_commands["cmd$k"] = ['name' => "cmd$k", 'general_usage' => str_repeat('usage text ', 4)];
}
$helpOverflowBuilder = $csm->getHelpMessageBuilder();
$helpOverflow = json_decode(json_encode($helpOverflowBuilder, JSON_THROW_ON_ERROR), true);
aCheck(($helpOverflow['flags'] & 32768) === 32768 && str_contains(json_encode($helpOverflow), 'attachment:\/\/commands.txt'), 'Help overflow uses File component');
aCheck(count($helpOverflowBuilder->getFiles()) === 1, 'Help overflow attaches commands.txt');
$dumped['help_overflow'] = $helpOverflow;

// 8. Stats::handleCard() valid V2 payload.
$stats = (new ReflectionClass(Stats::class))->newInstanceWithoutConstructor();
$dumped['stats_card'] = json_decode(json_encode($stats->handleCard(), JSON_THROW_ON_ERROR), true);

if ($dump) {
    echo json_encode($dumped, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} else {
    echo "PASS cv2 audit upgrades: Reply helpers/fromLegacy, Hub Checkbox/RadioGroup, Panels Label modal & Section, NotifySettings Sections (<=40), Civ14 status card, GetRound Section, Help inline/File\n";
}
