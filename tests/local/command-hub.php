<?php
declare(strict_types=1);

// Command registry, Components V2 hub and interaction router. Uses injected
// interaction, message and repository doubles only: no bot bootstrap, command
// registration, Discord transport or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Action;
use Civ13\Command\BaseAction;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\PrefixParser;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Civ13\Command\Router;
use Civ13\Command\Tier;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\MessageBuilder;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;
use function React\Promise\resolve;

function check(bool $ok, string $what): void { if (!$ok) { throw new RuntimeException("FAIL $what"); } }
function json(object|array $value): array { return json_decode(json_encode($value), true); }
/** @return list<array> every component in a payload tree */
function walk(array $node): array
{
    $out = [];
    foreach (['components', 'accessory', 'component'] as $key) {
        if (!isset($node[$key])) { continue; }
        $children = $key === 'components' ? $node[$key] : [$node[$key]];
        foreach ($children as $child) { $out[] = $child; array_push($out, ...walk($child)); }
    }
    return $out;
}
/** Resolved value of an already-settled promise; throws its rejection. */
function settle(PromiseInterface $promise): mixed
{
    $done = false; $out = null; $error = null;
    $promise->then(function ($v) use (&$out, &$done) { $out = $v; $done = true; }, function ($e) use (&$error, &$done) { $error = $e; $done = true; });
    if ($error) { throw $error; }
    if (! $done) { throw new LogicException('promise is still pending'); }
    return $out;
}
function throws(callable $fn, string $class): bool { try { $fn(); } catch (Throwable $e) { return $e instanceof $class; } return false; }

final class FixtureInteraction extends \Discord\Parts\Interactions\Interaction
{
    public array $props = [];
    public array $calls = [];
    public function __isset(string $name): bool { return isset($this->props[$name]); }
    public function __get(string $name) { return $this->props[$name] ?? null; }
    /** Set to a pending or rejected promise to model a slow or failing gateway. */
    public ?PromiseInterface $ackResult = null;
    public ?PromiseInterface $editResult = null;
    public array $raw = [];
    public function getRawAttributes(): array { return $this->raw; }
    public function acknowledge(): PromiseInterface { $this->calls[] = ['ack']; return $this->ackResult ?? resolve(null); }
    public function acknowledgeWithResponse(bool $ephemeral = false): PromiseInterface { $this->calls[] = ['ackResponse', $ephemeral]; return $this->ackResult ?? resolve(null); }
    public function updateOriginalResponse(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['edit', json($builder)]; return $this->editResult ?? resolve(null); }
    public function updateMessage(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['update', json($builder)]; return resolve(null); }
    public function respondWithMessage(MessageBuilder|string $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['respond', json($builder), $ephemeral]; return resolve(null); }
    public function sendFollowUpMessage(MessageBuilder $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['followup', json($builder), $ephemeral]; return resolve(null); }
    public function showModal(string $title, string $custom_id, $components, ?callable $submit = null): PromiseInterface { $this->calls[] = ['modal', $title, $custom_id, json($components)]; return resolve(null); }
}

final class FailingInteraction extends \Discord\Parts\Interactions\Interaction
{
    public array $props = [];
    public array $calls = [];
    public function __isset(string $name): bool { return isset($this->props[$name]); }
    public function __get(string $name) { return $this->props[$name] ?? null; }
    public function acknowledge(): PromiseInterface { $this->calls[] = ['ack']; return \React\Promise\reject(new RuntimeException('gateway down')); }
    public function acknowledgeWithResponse(bool $ephemeral = false): PromiseInterface { $this->calls[] = ['ackResponse', $ephemeral]; return \React\Promise\reject(new RuntimeException('gateway down')); }
    public function updateOriginalResponse(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['edit']; return resolve(null); }
    public function sendFollowUpMessage(MessageBuilder $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['followup']; return resolve(null); }
}

final class FixtureMessage extends \Discord\Parts\Channel\Message
{
    public array $props = [];
    public array $replies = [];
    public function __isset(string $name): bool { return isset($this->props[$name]); }
    public function __get(string $name) { return $this->props[$name] ?? null; }
    public function reply($message): PromiseInterface { $this->replies[] = json($message); return resolve(null); }
}

final class FixtureHandler
{
    public array $set = [];
    public function offsetSet(int|string $offset, callable $callback, ?array $required_permissions = [], ?string $method = 'str_starts_with', ?string $description = ''): self
    {
        class_exists(\Civ13\MessageHandler::class);
        \Civ13\MessageHandlerCallback::validate($callback, true);
        $this->set[$offset] = [$callback, $required_permissions, $method];
        return $this;
    }
}

$member = static fn (): Member => (new ReflectionClass(Member::class))->newInstanceWithoutConstructor();
$admin = $member();
$player = $member();
$hasRank = static fn (Member $m, array $ranks): bool => $m === $admin && in_array('Admin', $ranks, true);
$lookups = [];
$service = new CommandService($hasRank, [
    'status' => static fn (): MessageBuilder => MessageBuilder::new()
        ->addEmbed(['title' => 'Persistent world', 'description' => '3 players', 'fields' => [['name' => 'Map', 'value' => 'Gaia']]])
        ->addComponent(ActionRow::new()->addComponent(Button::new(Button::STYLE_LINK)->setLabel('Play')->setUrl('https://example.invalid/play'))),
    'lookup' => static function (string $id) use (&$lookups): ?array { $lookups[] = $id; return $id === '123456789012345678' ? ['ss13' => 'examplekey'] : null; },
    'prefix' => '!',
]);

// Registry and slash schema.
$civ = $service->registry->schema(Registry::ROOT);
$staff = $service->registry->schema(Registry::STAFF_ROOT);
$names = array_column($civ['options'], 'name');
check($names === ['menu', 'help', 'ping', 'server'], 'player schema lists menu, help, ping and the server group');
check($civ['options'][3]['type'] === 2 && $civ['options'][3]['options'][0]['name'] === 'status', 'server status is a subcommand inside a group');
check(!isset($civ['default_member_permissions']), 'player command has no permission gate');
check(array_column($staff['options'], 'name') === ['whois'] && $staff['default_member_permissions'] === (string) (1 << 40), 'staff command holds whois behind moderate members');
check($staff['options'][0]['options'][0]['type'] === 6 && $staff['options'][0]['options'][0]['required'] === true, 'whois takes a required user option');
check(Registry::schemaSize($civ) < Registry::SCHEMA_BUDGET, 'player schema within budget');

final class UnderAction extends BaseAction
{
    public function path(): array { return ['under']; }
    public function category(): string { return 'General'; }
    public function label(): string { return 'Under'; }
    public function description(): string { return 'A fixture command'; }
    public function run(Invocation $invocation): PromiseInterface { return resolve(Reply::text('below')->under()); }
}
final class FixtureAction extends BaseAction
{
    public function __construct(private array $path, private array $params = [], private string $label = 'Fixture', private Tier $tier = Tier::Everyone) {}
    public function path(): array { return $this->path; }
    public function category(): string { return 'Fixtures'; }
    public function label(): string { return $this->label; }
    public function description(): string { return 'A fixture command'; }
    public function params(): array { return $this->params; }
    public function tier(): Tier { return $this->tier; }
    public function run(Invocation $invocation): PromiseInterface { return resolve(Reply::text(json_encode($invocation->args))); }
}
check(throws(fn () => (new Registry())->add(new FixtureAction(['a', 'b', 'c'])), LengthException::class), 'three-deep paths are refused');
check(throws(fn () => (new Registry())->add(new FixtureAction(['Bad'])), InvalidArgumentException::class), 'upper-case names are refused');
check(throws(fn () => (new Registry())->add(new FixtureAction(['x'], [], str_repeat('l', 46))), LengthException::class), 'labels longer than a modal title are refused');
check(throws(fn () => (new Registry())->add(new FixtureAction(['x'], [Param::string('a', 'a', false), Param::string('b', 'b')])), LogicException::class), 'required after optional is refused');
check(throws(fn () => (new Registry())->add(new FixtureAction(['x'], array_map(fn ($i) => Param::string("p$i", 'p', false), range(1, 6)))), LengthException::class), 'more parameters than a form holds are refused');
check(throws(fn () => (new Registry())->add(new FixtureAction(['x']), new FixtureAction(['x'])), LogicException::class), 'duplicate commands are refused');
$crowded = new Registry();
foreach (range(1, 26) as $i) { $crowded->add(new FixtureAction(["c$i"])); }
check(throws(fn () => $crowded->schema(Registry::ROOT), LengthException::class), 'a 26th top-level subcommand is refused');
$fat = new Registry();
foreach (range(1, 20) as $i) { $fat->add(new FixtureAction(["g$i", 'x'], [Param::choice('pick', str_repeat('d', 100), array_combine(array_map(fn ($n) => str_repeat('c', 20).$n, range(1, 10)), range(1, 10)))])); }
check(throws(fn () => $fat->schema(Registry::ROOT), LengthException::class), 'a schema over the character budget is refused');

// Custom IDs.
check(CustomId::decode(CustomId::run('server.status')) === ['kind' => 'run', 'key' => 'server.status'], 'run ids round-trip');
check(CustomId::decode(CustomId::category('moderation', 2)) === ['kind' => 'category', 'category' => 'moderation', 'page' => 2], 'category ids round-trip');
check(CustomId::decode('vote_yes') === null && CustomId::decode('civ:r:../x') === null && CustomId::decode('civ:'.str_repeat('a', 120)) === null, 'foreign, malformed and long ids are ignored');

// Parameters and prefix parsing.
check(throws(fn () => Param::integer('n', 'n')->coerce('4x'), InvalidArgumentException::class) && Param::integer('n', 'n')->coerce('42') === 42, 'integers are checked');
check(Param::user('u', 'u')->coerce('<@!123456789012345678>') === '123456789012345678', 'mentions become user IDs');
check(Param::choice('c', 'c', ['Logs' => 'logs'])->coerce('LOGS') === 'logs' && throws(fn () => Param::choice('c', 'c', ['Logs' => 'logs'])->coerce('gold'), InvalidArgumentException::class), 'choices are enforced');
$parser = new PrefixParser($service->registry);
check(Registry::key($parser->parse('civ', 'server status')['action']) === 'server.status', 'prefix finds grouped commands');
check($parser->parse('civ', 'whois 1') === null, 'staff commands are not reachable under the player root');
check($parser->parse('civstaff', 'whois <@123456789012345678>')['raw'] === ['user' => '<@123456789012345678>'], 'prefix fills parameters');
check(PrefixParser::words('say "hello there" world') === ['say', 'hello there', 'world'], 'quotes keep words together');

// Legacy replies.
$legacy = Reply::fromLegacy(MessageBuilder::new()->setContent('Hi')->addEmbed(['title' => 'T', 'fields' => [['name' => 'N', 'value' => 'V']]]));
$payload = json($legacy->toMessage());
check(($payload['flags'] & 32768) === 32768 && !isset($payload['embeds']) && str_contains(json_encode($payload), '**N**'), 'embeds become V2 text');
check(Reply::fromLegacy(MessageBuilder::new()->addFileFromContent('a.txt', 'x'))->isLegacy(), 'replies with files stay legacy');

// Hub views and permissions.
$home = json($service->hub->home($player)->toMessage());
check(!str_contains(json_encode($home), 'moderation') && str_contains(json_encode($home), '"general"'), 'players never see staff categories');
check(str_contains(json_encode(json($service->hub->home($admin)->toMessage())), 'moderation'), 'staff see the moderation category');
$page = json($service->hub->category('general', 0, $player)->toMessage());
$all = array_merge(...array_map('walk', $page['components']));
check(count($all) + count($page['components']) <= 40, 'a category page fits in 40 components');
$ids = array_values(array_filter(array_column($all, 'custom_id')));
check(in_array('civ:r:ping', $ids, true) && in_array('civ:h', $ids, true), 'category page has run and menu buttons');
foreach ($ids as $id) { check(strlen($id) <= 100 && CustomId::decode($id) !== null, "id $id resolves"); }
check($service->hub->category('moderation', 0, $player)->toMessage() !== null && !str_contains(json_encode(json($service->hub->category('moderation', 0, $player)->toMessage())), 'whois'), 'a hidden category falls back to the menu');

$click = static function (string $id, ?Member $who, bool $private = true, array $extra = []): FixtureInteraction {
    $i = (new ReflectionClass(FixtureInteraction::class))->newInstanceWithoutConstructor();
    $i->props = ['type' => \Discord\Parts\Interactions\Interaction::TYPE_MESSAGE_COMPONENT, 'data' => (object) (['custom_id' => $id] + $extra), 'member' => $who, 'message' => (object) ['flags' => $private ? 64 : 0], 'user' => (object) ['id' => '1']];
    return $i;
};
$router = $service->router;
$i = $click('civ:r:ping', $player);
$router->handle($i);
check($i->calls[0] === ['ack'] && $i->calls[1][0] === 'edit' && str_contains(json_encode($i->calls[1][1]), 'Pong!') && str_contains(json_encode($i->calls[1][1]), 'civ:c:general:0'), 'private hub runs in place with a back button');
$under = new CommandService($hasRank, []);
$under->registry->add(new UnderAction());
foreach ([true, false] as $private) {
    $i = $click('civ:a:under:r1', $player, $private);
    $under->router->handle($i);
    check(array_column($i->calls, 0) === ($private ? ['ack', 'followup'] : ['ackResponse', 'edit']), 'an answer that goes under its card leaves the card as it is');
}
$i = $click('civ:r:ping', $player, false);
$router->handle($i);
check($i->calls[0] === ['ackResponse', true], 'public panel clicks open a private reply');
$i = $click('civ:r:whois', $player);
$router->handle($i);
check($i->calls[0][0] === 'update' && str_contains(json_encode($i->calls[0][1]), 'available to you') && $lookups === [], 'a player clicking a staff button is refused before anything runs');
$i = $click('civ:r:whois', $admin);
$router->handle($i);
check($i->calls[0][0] === 'modal' && $i->calls[0][2] === 'civ:f:whois' && $i->calls[0][3][0]['component']['type'] === 5, 'staff get a form with a user picker');
$submit = $click('civ:f:whois', $admin, true);
$submit->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MODAL_SUBMIT;
$submit->props['data']->components = [(object) ['component' => (object) ['custom_id' => 'user', 'values' => ['123456789012345678']]]];
$router->handle($submit);
check(str_contains(json_encode($submit->calls[1][1] ?? []), 'examplekey') && $lookups === ['123456789012345678'], 'form submit runs the command with the picked user');
// Every Share names who pressed it on the public post, without pinging them.
$i = $click('civ:p:ping:x', null);
$router->handle($i);
$posted = json_encode($i->calls[1][1] ?? []);
check($i->calls[0] === ['ackResponse', false] && str_contains($posted, 'Pong!') && str_contains($posted, '-# Shared by <@1>') && str_contains($posted, '"parse":[]'), 'a shared result names who shared it and pings nobody');
$i = $click('civ:x:ping', null);
$i->raw = ['message' => ['components' => [['type' => 17, 'components' => [['type' => 10, 'content' => "Pong!\n-# Only you see this."]]]]]];
$router->handle($i);
$posted = json_encode($i->calls[1][1] ?? []);
check(str_contains($posted, 'Pong!') && ! str_contains($posted, 'Only you see this') && str_contains($posted, '-# Shared by <@1>'), 'a reposted card names who shared it');
check(str_contains(json_encode(json(Reply::v2([])->toMessage([Router::sharedBy('')]))), 'Shared from a private answer') && str_contains(json_encode(json(Reply::v2([])->toMessage([Router::sharedBy('abc')]))), 'Shared from a private answer'), 'an unknown sharer still gets a plain credit line');
$full = Reply::v2([\Discord\Builders\Components\Container::new()->addComponent(\Discord\Builders\Components\TextDisplay::new(str_repeat('a', Reply::TEXT_LIMIT - 10)))]);
[$first, $apart] = Router::credited($full, '123456789012345678');
check(Router::textLength($first) <= Reply::TEXT_LIMIT && $apart !== null && str_contains(json_encode(json($apart)), 'Shared by <@123456789012345678>'), 'a full card keeps its text and the credit goes in its own message');
[$first, $apart] = Router::credited(Reply::text('short'), '1');
check($apart === null && str_contains(json_encode(json($first)), 'Shared by <@1>'), 'a short card carries the credit itself');
check(Reply::error('x')->isError() && ! Reply::text('x')->isError(), 'errors are marked so a failed share carries no credit');
$forged = $click('civ:f:whois', $player, true);
$forged->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MODAL_SUBMIT;
$forged->props['data']->components = [(object) ['component' => (object) ['custom_id' => 'user', 'values' => ['123456789012345678']]]];
$router->handle($forged);
check(count($lookups) === 1, 'a forged form submit from a player runs nothing');
$i = $click('civ:s', $player, true, ['values' => ['server']]);
$router->handle($i);
check($i->calls[0][0] === 'update' && str_contains(json_encode($i->calls[0][1]), 'civ:r:server.status'), 'category select switches page in place');
$i = $click('civ:r:server.status', $player);
$router->handle($i);
$edited = json_encode($i->calls[1][1] ?? []);
check(str_contains($edited, 'Persistent world') && str_contains($edited, 'https:\/\/example.invalid\/play'), 'legacy status embeds render as V2 with their link buttons');
check($router->handle($click('vote_yes', $player)) === null, 'other buttons are left to their own listeners');

// Slash commands.
$slash = (new ReflectionClass(FixtureInteraction::class))->newInstanceWithoutConstructor();
$slash->props = ['type' => 2, 'member' => $admin, 'user' => (object) ['id' => '1'], 'data' => (object) ['options' => [(object) ['type' => 1, 'name' => 'whois', 'options' => [(object) ['type' => 6, 'name' => 'user', 'value' => '123456789012345678']]]]]];
$router->handleSlash($slash, $service->registry->get('whois'));
check($slash->calls[0] === ['ackResponse', true] && str_contains(json_encode($slash->calls[1][1]), 'examplekey'), 'slash options below a subcommand reach the command');
$slash = (new ReflectionClass(FixtureInteraction::class))->newInstanceWithoutConstructor();
$slash->props = ['type' => 2, 'member' => $player, 'user' => (object) ['id' => '1'], 'data' => (object) ['options' => []]];
$router->handleSlash($slash, $service->registry->get('whois'));
check($slash->calls[0][0] === 'respond' && $slash->calls[0][2] === true && count($lookups) === 2, 'slash permission is checked again at run time');

// Prefix commands.
$handler = new FixtureHandler();
$service->attachPrefix($handler);
check(array_keys($handler->set) === ['civ', 'menu', 'civ ', 'civstaff '] && $handler->set['civ'][2] === 'exact' && $handler->set['civ '][2] === 'str_starts_with', 'prefix routes are registered with safe match methods');
$message = (new ReflectionClass(FixtureMessage::class))->newInstanceWithoutConstructor();
$message->props = ['author' => (object) ['id' => '1'], 'member' => $player];
$handler->set['civ '][0]($message, 'civ ', ['message_content' => 'civ ping', 'message_content_lower' => 'civ ping']);
check(str_contains(json_encode($message->replies[0]), 'Pong!'), 'prefix runs a command');
$handler->set['civstaff '][0]($message, 'civstaff ', ['message_content' => 'civstaff whois 123456789012345678', 'message_content_lower' => 'civstaff whois 123456789012345678']);
check(str_contains(json_encode($message->replies[1]), 'private') && count($lookups) === 2, 'prefix never runs staff commands in a channel');
$staffMessage = (new ReflectionClass(FixtureMessage::class))->newInstanceWithoutConstructor();
$staffMessage->props = ['author' => (object) ['id' => '2'], 'member' => $admin];
$handler->set['civstaff '][0]($staffMessage, 'civstaff ', ['message_content' => 'civstaff whois 123456789012345678', 'message_content_lower' => 'civstaff whois 123456789012345678']);
check(str_contains(json_encode($staffMessage->replies[0]), '/civstaff whois') && !str_contains(json_encode($staffMessage->replies[0]), 'examplekey') && count($lookups) === 2, 'staff prefix results are pointed at the private slash command');
$handler->set['menu'][0]($message, 'menu', ['message_content' => 'menu', 'message_content_lower' => 'menu']);
check(str_contains(json_encode($message->replies[2]), 'civ:s'), 'menu opens the hub');
check(str_contains(json_encode($message->replies[0]), '"allowed_mentions":{"parse":[]}'), 'V2 replies never ping mentioned users');

// Schema reconciliation.
$repo = new class { public array $commands = []; public function get(string $key, string $value) { return $this->commands[$value] ?? null; } };
$saved = [];
check(settle($service->reconcile($repo, function (array $s) use (&$saved) { $saved[] = $s; })) === ['civ', 'civstaff'] && !isset($saved[0]['id']), 'new commands are saved once');
$repo->commands['civ'] = (object) ($civ + ['id' => '900']);
$repo->commands['civstaff'] = (object) (json_decode(json_encode($staff)) ? $staff + ['id' => '901'] : []);
$repo->commands['civ'] = json_decode(json_encode($civ + ['id' => '900', 'version' => '1']));
$repo->commands['civstaff'] = json_decode(json_encode($staff + ['id' => '901', 'version' => '1']));
$saved = [];
$kept = [];
check(settle($service->reconcile($repo, function (array $s) use (&$saved) { $saved[] = $s; }, function (string $root) use (&$kept) { $kept[] = $root; })) === [] && $saved === [] && $kept === ['civ', 'civstaff'], 'unchanged commands are not saved again and are reported as kept');
$repo->commands['civ']->description = 'old';
check(settle($service->reconcile($repo, function (array $s) use (&$saved) { $saved[] = $s; })) === ['civ'] && $saved[0]['id'] === '900', 'a changed command is saved under its id');

// Review follow-ups.
$conflict = new Registry();
$conflict->add(new FixtureAction(['server', 'status']));
$conflict->add(new FixtureAction(['server']));
check(throws(fn () => $conflict->schema('civ'), LogicException::class), 'a group and a subcommand with one name are refused in either order');
check(Registry::slug('2026') === 'c-2026' && is_string(array_key_first([Registry::slug('2026') => 1])), 'numeric categories keep string slugs');
$choice = Param::choice('speed', 'Speed', ['fast' => 'slow', 'Fast mode' => 'fast']);
check($choice->coerce('fast') === 'fast' && $choice->coerce('Fast mode') === 'fast' && $choice->coerce('SLOW') === 'slow', 'exact choice values win over labels');
$withFile = MessageBuilder::new()->setV2Flag()->addFileFromContent('a.txt', 'x');
check(Reply::fromLegacy($withFile)->isLegacy(), 'a V2 reply with files keeps its files');
check(\Civ13\Command\CommandService::normalize(['name' => 'civ', 'contexts' => [2, 0, 1]]) !== \Civ13\Command\CommandService::normalize(['name' => 'civ', 'contexts' => [0]]), 'contexts count as a schema change');

$withRoles = function (array $roles): Member {
    $m = (new ReflectionClass(Member::class))->newInstanceWithoutConstructor();
    (fn () => $this->attributes = ['roles' => $roles])->call($m);
    return $m;
};
$ids = ['Admin' => '111', 'Owner' => '222'];
check(CommandService::memberHasRank($ids, $withRoles(['111']), ['Admin']) && !CommandService::memberHasRank($ids, $withRoles(['333']), ['Admin', 'Owner']) && !CommandService::memberHasRank($ids, $withRoles([]), ['Admin']), 'ranks are read from the role IDs sent with the member, with no role cache');

// Failed transport.
check(throws(fn () => settle($service->reconcile(new class { public function get(string $k, string $v) { return null; } }, fn (array $s) => \React\Promise\reject(new RuntimeException('rate limited')))), RuntimeException::class), 'a failed save rejects instead of reporting the root as saved');
$failing = (new ReflectionClass(FailingInteraction::class))->newInstanceWithoutConstructor();
$failing->props = ['type' => 2, 'member' => $admin, 'user' => (object) ['id' => '1'], 'data' => (object) ['options' => [(object) ['type' => 1, 'name' => 'whois', 'options' => [(object) ['type' => 6, 'name' => 'user', 'value' => '123456789012345678']]]]]];
$before = count($lookups);
check(throws(fn () => settle($router->handleSlash($failing, $service->registry->get('whois'))), RuntimeException::class) && count($lookups) === $before && $failing->calls === [['ackResponse', true]], 'a rejected acknowledgement stops the command before it runs');
$failing->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MESSAGE_COMPONENT;
$failing->props['data'] = (object) ['custom_id' => 'civ:r:ping'];
$failing->props['message'] = (object) ['flags' => 64];
$failing->calls = [];
check(throws(fn () => settle($router->handle($failing)), RuntimeException::class), 'a rejected hub acknowledgement rejects the returned promise');
check($failing->calls === [['ack']], 'a rejected hub acknowledgement sends nothing more');

// Pending acknowledgement: nothing runs until Discord accepts it.
$deferred = new \React\Promise\Deferred();
$slow = $click('civ:r:ping', $player);
$slow->ackResult = $deferred->promise();
$pending = $router->handle($slow);
check(throws(fn () => settle($pending), LogicException::class) && $slow->calls === [['ack']], 'a pending acknowledgement holds the command back');
$deferred->resolve(null);
settle($pending);
check($slow->calls[1][0] === 'edit' && str_contains(json_encode($slow->calls[1][1]), 'Pong!'), 'the command runs once the acknowledgement lands');
// Failed response delivery rejects the returned promise.
$lost = $click('civ:r:ping', $player);
$lost->editResult = \React\Promise\reject(new RuntimeException('message deleted'));
check(throws(fn () => settle($router->handle($lost)), RuntimeException::class), 'a reply Discord refuses rejects the returned promise');

// Roles come from the interaction payload, not the member cache.
$roleService = new CommandService(fn (Member $m, array $ranks): bool => CommandService::memberHasRank(['Admin' => '111'], $m, $ranks), ['lookup' => static fn (string $id): ?array => ['ss13' => 'examplekey']]);
$stale = $withRoles(['111']);   // cached: still Admin
$revoked = $withRoles(['999']); // payload: role removed
$form = $click('civ:f:whois', $stale, true);
$form->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MODAL_SUBMIT;
$form->props['data']->components = [(object) ['component' => (object) ['custom_id' => 'user', 'values' => ['123456789012345678']]]];
$form->raw = ['member' => $revoked];
$roleService->router->handle($form);
check(str_contains(json_encode($form->calls[0][1] ?? []), 'available to you') && !str_contains(json_encode($form->calls), 'examplekey'), 'a role removed since the cache was filled is refused on submit');
$fresh = $click('civ:f:whois', $withRoles([]), true);
$fresh->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MODAL_SUBMIT;
$fresh->props['data']->components = $form->props['data']->components;
$fresh->raw = ['member' => $withRoles(['111'])];
$roleService->router->handle($fresh);
check(str_contains(json_encode($fresh->calls), 'examplekey'), 'an allowed role in the payload passes without a role cache');

// Older ! commands in the menu.
final class FixtureLegacyHandler
{
    public array $handlers = [];
    public array $ranks = [];
    public array $about = [];
    public function add(array $names, callable $callback, array $ranks = [], string $about = ''): self
    {
        foreach ($names as $name) { $this->handlers[$name] = $callback; $this->ranks[$name] = $ranks; $this->about[$name] = $about; }
        return $this;
    }
    public function toArray(): array { return ['handlers' => $this->handlers, 'required_permissions' => $this->ranks, 'match_methods' => [], 'descriptions' => $this->about]; }
}
$legacyCalls = [];
$pong = new class { public function __invoke(\Discord\Parts\Channel\Message $message, string $command, array $filtered): PromiseInterface { return $message->reply('Pong (old)!'); } };
$legacy = (new FixtureLegacyHandler())
    ->add(['oldping', 'op'], $pong, [], 'Old ping')
    ->add(['ckeyof'], function (\Discord\Parts\Channel\Message $message, string $command, array $filtered) use (&$legacyCalls): PromiseInterface {
        $legacyCalls[] = [$command, $filtered['message_content'], $message->user_id];
        return $message->react('👍');
    }, ['Owner', 'Admin'], 'Look up a ckey')
    ->add(['broken'], fn (\Discord\Parts\Channel\Message $message, string $command, array $filtered): PromiseInterface => $message->react('🔥'), ['Admin'])
    ->add(['civ', 'menu', 'civ ', 'civstaff '], $pong);
$before = $service->registry->schema(Registry::ROOT);
check($service->attachLegacy($legacy) === 3, 'each older command is added once; aliases and the menu routes are skipped');
check($service->registry->schema(Registry::ROOT) === $before && $service->registry->schema(Registry::STAFF_ROOT) === $staff, 'older commands never enter the slash schemas');
check($service->parser->parse('civ', 'legacy oldping') === null, 'older commands keep their own ! form, not a civ subcommand');
$playerHome = json_encode(json($service->hub->home($player)->toMessage()));
$adminHome = json_encode(json($service->hub->home($admin)->toMessage()));
check(str_contains($playerHome, 'more-commands') && !str_contains($playerHome, 'staff-commands') && str_contains($adminHome, 'staff-commands'), 'older commands are grouped by their rank list and hidden from people who lack it');
check(str_contains(json_encode(json($service->hub->category('staff-commands', 0, $admin)->toMessage())), '!ckeyof'), 'the menu shows how to type an older command');
$run = $click('civ:f:legacy.oldping', $player, true);
$run->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MODAL_SUBMIT;
$run->props['data']->components = [(object) ['component' => (object) ['custom_id' => 'text', 'value' => '']]];
settle($router->handle($run));
check(str_contains(json_encode($run->calls), 'Pong (old)!'), 'an older command\'s reply is shown privately in the menu');
$staffRun = $click('civ:f:legacy.ckeyof', $admin, true);
$staffRun->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MODAL_SUBMIT;
$staffRun->props['data']->components = [(object) ['component' => (object) ['custom_id' => 'text', 'value' => 'Some Key']]];
settle($router->handle($staffRun));
check(array_map(fn ($c) => array_slice($c, 0, 2), $legacyCalls) === [['ckeyof', 'ckeyof Some Key']] && str_contains(json_encode($staffRun->calls), 'Done.'), 'arguments reach the older command as if typed, and a reaction becomes a result');
$denied = $click('civ:f:legacy.ckeyof', $player, true);
$denied->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MODAL_SUBMIT;
$denied->props['data']->components = $staffRun->props['data']->components;
$router->handle($denied);
check(count($legacyCalls) === 1 && str_contains(json_encode($denied->calls), 'available to you'), 'the older command\'s rank list is enforced on every run');
$fail = $click('civ:f:legacy.broken', $admin, true);
$fail->props['type'] = \Discord\Parts\Interactions\Interaction::TYPE_MODAL_SUBMIT;
$fail->props['data']->components = [(object) ['component' => (object) ['custom_id' => 'text', 'value' => '']]];
settle($router->handle($fail));
check(str_contains(json_encode($fail->calls), 'reported a problem'), 'a failure reaction is shown as an error');
$helpText = json_encode(json(settle($service->registry->get('help')->run(new Invocation('hub', '1', $admin, [], null, null)))->toMessage()));
check(str_contains($helpText, 'older') && !str_contains($helpText, 'ckeyof'), 'help lists slash commands and counts the older ones');


// Older commands carry plain names, descriptions and input hints.
use Civ13\Command\Legacy\Catalog;
use Civ13\Command\Legacy\MessageCommandAction;
$servers = ['test1714' => 'Persistent Earth', 'tdm' => 'TDM'];
$noop = fn () => resolve(null);
$named = fn (string $endpoint, array $ranks = ['Verified']) => new MessageCommandAction($endpoint, $noop, $ranks, '', '@Civilizationbot', [CommandService::class, 'hubMessage'], $servers);
check($named('bancheck_centcom')->label() === "Check other communities' bans" && str_contains($named('bancheck_centcom')->description(), 'CentCom'), 'a known older command shows its plain name and what it does');
check($named('bancheck')->usage() === '@Civilizationbot bancheck' && Catalog::typed('!', 'bancheck') === '!bancheck', 'a word prefix is followed by a space when shown');
check($named('test1714ranking')->label() === 'Persistent Earth: top players' && $named('test1714rank')->label() === 'Persistent Earth: my rank', 'per-server commands are named after their server');
check($named('tdmban', ['Admin'])->label() === 'TDM: ban' && $named('ban', ['Admin'])->label() === 'Ban on all servers' && $named('tdmunban', ['Admin'])->label() === 'TDM: unban', 'server suffixes win over plain names and longer suffixes first');
check($named('checkip')->params() === [] && $named('getround')->params()[0]->required && ! $named('bancheck')->params()[0]->required, 'commands with nothing to type get Run; required input is required');
check($named('mysterycmd')->label() === 'Mysterycmd' && count($named('mysterycmd')->params()) === 1, 'an unknown older command still gets a readable name and a free text box');
$longest = str_repeat('W', 30);
foreach (array_keys(Catalog::COMMANDS) as $endpoint) {
    $a = $named($endpoint);
    check(mb_strlen($a->label()) <= 45 && mb_strlen($a->description()) <= Registry::MAX_DESCRIPTION && ! str_ends_with($a->description(), '…'), "catalog entry `$endpoint` fits Discord limits");
}
foreach (Catalog::PER_SERVER as $suffix => [$label, $about]) {
    $a = new MessageCommandAction("tdm$suffix", $noop, [], '', '!', [CommandService::class, 'hubMessage'], ['tdm' => 'TDM']);
    check(mb_strlen($a->description()) <= Registry::MAX_DESCRIPTION, "per-server `$suffix` fits Discord limits");
}
$hidden = (new FixtureLegacyHandler())->add(['ping'], $pong)->add(['help', 'commands'], fn () => resolve(null))->add(['checkip'], fn () => resolve(null), ['Verified']);
$fresh = new CommandService(fn ($member, array $ranks): bool => true, ['prefix' => '!']);
check($fresh->attachLegacy($hidden) === 1, 'older help and ping stay typeable but leave the menu, which has its own');
// Every older command the bot registers is in the catalog.
preg_match_all("/offsetSets?\\(\\s*(?:\\[([^\\]]*)\\]|'([a-z0-9_]+)')/", file_get_contents(__DIR__.'/../../src/Civ13/MessageServiceManager.php'), $m, PREG_SET_ORDER);
$missing = [];
foreach ($m as $hit) {
    foreach (($hit[2] ?? '') !== '' ? [$hit[2]] : (preg_match_all("/'([a-z0-9_]+)'/", $hit[1], $n) ? $n[1] : []) as $endpoint) {
        if (! isset(Catalog::COMMANDS[$endpoint]) && ! in_array($endpoint, Catalog::HIDDEN, true) && ! in_array($endpoint, ['approvme', 'aproveme', 'restart'], true)) {
            $missing[] = $endpoint;
        }
    }
}
check($missing === [], 'every registered older command has a menu entry; missing: '.implode(', ', $missing));
preg_match_all('/"\{\$gameserver->key\}([a-z]+)"/', file_get_contents(__DIR__.'/../../src/Civ13/MessageServiceManager.php'), $m);
check(array_diff($m[1], array_keys(Catalog::PER_SERVER), ['notes', 'sportsteam']) === [], 'every per-server command has a menu entry');

echo "PASS command hub: registry limits, slash schema, custom ids, prefix parsing, V2 hub views, permission re-checks, forms, legacy replies and schema reconciliation\n";
