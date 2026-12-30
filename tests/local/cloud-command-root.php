<?php

declare(strict_types=1);

// Offline coexistence contracts for opt-in `command_root` rebinding (e.g. `/cloud` + `/cloud_staff`)
// alongside an active `/civ` + `/civstaff` bot sharing the same Discord Application/Gateway.
// Uses temporary storage and injected Discord/HTTP/interaction doubles only; never boots bot.php or connects to Discord.

namespace Civ13 {
    function proc_open(...$arguments): never
    {
        throw new \RuntimeException('Unexpected shell process');
    }

    function exec(...$arguments): never
    {
        throw new \RuntimeException('Unexpected shell execution');
    }

    function shell_exec(...$arguments): never
    {
        throw new \RuntimeException('Unexpected shell execution');
    }

    function curl_exec($handle): never
    {
        throw new \RuntimeException('Offline test attempted curl_exec');
    }
}

namespace {
    $loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
    $loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);
    $loader->addPsr4('Civ14\\', __DIR__.'/../../src/Civ14/', true);

    use Civ13\Civ13;
    use Civ13\Command\Actions\Ask;
    use Civ13\Command\Actions\CharacterView;
    use Civ13\Command\Actions\ServerStatus;
    use Civ13\Command\Actions\StaffPanel;
    use Civ13\Command\Actions\StaffPlayer;
    use Civ13\Command\Actions\Verify;
    use Civ13\Command\Actions\WorldOverview;
    use Civ13\Command\CommandService;
    use Civ13\Command\CustomId;
    use Civ13\Command\Registry;
    use Civ13\DiscordEntry;
    use Civ13\HttpServiceManager;
    use Civ13\PortableProfile;
    use Civ13\Slash;
    use Civ13\World\Notices;
    use Civ13\World\PlayerHelp;
    use Discord\Builders\MessageBuilder;
    use Discord\Discord;
    use Discord\Factory\Factory;
    use Discord\Helpers\Collection;
    use Discord\Http\Http;
    use Discord\Parts\Channel\Message;
    use Discord\Parts\Interactions\Command\Command;
    use Discord\Parts\Interactions\Interaction;
    use Discord\Parts\User\Member;
    use Discord\Repository\Guild\GuildCommandRepository;
    use Discord\Repository\Interaction\GlobalCommandRepository;
    use Discord\Stats;
    use Monolog\Handler\NullHandler;
    use Monolog\Logger;
    use React\EventLoop\LoopInterface;
    use React\EventLoop\Timer\Timer;
    use React\EventLoop\TimerInterface;
    use React\Filesystem\Fallback\Adapter as FallbackFilesystem;
    use React\Http\Browser;
    use React\Promise\PromiseInterface;
    use React\Socket\ConnectorInterface;

    use function React\Promise\resolve;

    function check(bool $ok, string $what): void
    {
        if (! $ok) {
            throw new RuntimeException("FAIL: {$what}");
        }
    }

    function throws(callable $fn, string $class = Throwable::class): bool
    {
        try {
            $fn();
        } catch (Throwable $e) {
            return $e instanceof $class;
        }

        return false;
    }

    function settle(PromiseInterface $promise): mixed
    {
        $done = false;
        $value = null;
        $err = null;
        $promise->then(
            static function ($v) use (&$done, &$value): void {
                $done = true;
                $value = $v;
            },
            static function (Throwable $e) use (&$done, &$err): void {
                $done = true;
                $err = $e;
            }
        );
        if ($err !== null) {
            throw $err;
        }
        if (! $done) {
            throw new LogicException('Promise did not settle synchronously');
        }

        return $value;
    }

    /** @return list<array<string, mixed>> */
    function walkComponents(array $node): array
    {
        $out = [];
        foreach (['components', 'accessory', 'component'] as $key) {
            if (! isset($node[$key])) {
                continue;
            }
            $children = $key === 'components' ? $node[$key] : [$node[$key]];
            foreach ($children as $child) {
                if (is_array($child)) {
                    $out[] = $child;
                    array_push($out, ...walkComponents($child));
                }
            }
        }

        return $out;
    }

    final class CoexistConnector implements ConnectorInterface
    {
        public function connect($uri)
        {
            throw new RuntimeException('Offline test attempted network connection: '.$uri);
        }
    }

    final class CoexistLoop implements LoopInterface
    {
        public array $timers = [];
        public function addReadStream($stream, $listener) { throw new RuntimeException('Unexpected read stream'); }
        public function addWriteStream($stream, $listener) { throw new RuntimeException('Unexpected write stream'); }
        public function removeReadStream($stream) {}
        public function removeWriteStream($stream) {}
        public function addTimer($interval, $callback)
        {
            $t = new Timer($interval, $callback, false);
            $this->timers[spl_object_id($t)] = $t;

            return $t;
        }
        public function addPeriodicTimer($interval, $callback)
        {
            $t = new Timer($interval, $callback, true);
            $this->timers[spl_object_id($t)] = $t;

            return $t;
        }
        public function cancelTimer(TimerInterface $timer) { unset($this->timers[spl_object_id($timer)]); }
        public function futureTick($listener) { $listener(); }
        public function addSignal($signal, $listener) {}
        public function removeSignal($signal, $listener) {}
        public function run() { throw new RuntimeException('Offline loop must not run'); }
        public function stop() {}
        public function fireBootstrap(): void
        {
            $matching = array_filter($this->timers, static fn ($t) => ! $t->isPeriodic() && $t->getInterval() === 5.0);
            check(count($matching) === 1, 'Expected one 5s Slash bootstrap timer');
            $timer = reset($matching);
            $this->cancelTimer($timer);
            ($timer->getCallback())($timer);
        }
    }

    trait CoexistCommandRepo
    {
        public array $saved = [];
        public array $saveCalls = [];
        public array $deleteCalls = [];
        public int $freshens = 0;
        public function __construct($discord = null, array $vars = []) {}
        public function freshen(array $queryparams = []): PromiseInterface
        {
            ++$this->freshens;

            return resolve($this);
        }
        public function save(\Discord\Parts\Part $part, ?string $reason = null): PromiseInterface
        {
            $this->saveCalls[] = $part->name;
            $this->saved[$part->name] = $part;

            return resolve($part);
        }
        public function get(string $discrim, $key)
        {
            return $discrim === 'name' ? ($this->saved[$key] ?? null) : null;
        }
        public function &getIterator(): Traversable
        {
            foreach ($this->saved as $k => &$v) {
                yield $k => $v;
            }
        }
        public function delete($part, ?string $reason = null): PromiseInterface
        {
            $name = is_object($part) ? (string) ($part->name ?? '') : (string) $part;
            $this->deleteCalls[] = $name;
            unset($this->saved[$name]);

            return resolve($part);
        }
    }

    final class CoexistGlobalCommands extends GlobalCommandRepository { use CoexistCommandRepo; }
    final class CoexistGuildCommands extends GuildCommandRepository { use CoexistCommandRepo; }

    final class CoexistDiscord extends Discord
    {
        public CoexistGlobalCommands $globalCommands;
        public CoexistGuildCommands $guildCommands;
        private array $offline;
        public function __construct(private CoexistLoop $offlineLoop)
        {
            $this->globalCommands = new CoexistGlobalCommands();
            $this->guildCommands = new CoexistGuildCommands();
            $guild = (object) ['id' => '468979034571931648', 'owner_id' => '196253985072611328', 'commands' => $this->guildCommands, 'members' => [], 'roles' => []];
            $this->offline = [
                'id' => '999999999999999999',
                'application' => (object) ['commands' => $this->globalCommands],
                'guilds' => new Collection([$guild], 'id'),
                'username' => 'Centurion',
                'discriminator' => '0000',
                'user' => 'Centurion#0000',
            ];
            $this->http = (new ReflectionClass(Http::class))->newInstanceWithoutConstructor();
            $this->factory = new Factory($this);
        }
        public function __get(string $name) { return $this->offline[$name] ?? parent::__get($name); }
        public function getLoop(): LoopInterface { return $this->offlineLoop; }
        public function getChannel($channel_id): ?\Discord\Parts\Channel\Channel { return null; }
        public function commands(): array { return $this->application_commands ?? []; }
    }

    final class CoexistInteraction extends Interaction
    {
        public array $props = [];
        public array $calls = [];
        public array $raw = [];
        public static function make(): self
        {
            return (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        }
        public function __isset(string $name): bool { return isset($this->props[$name]); }
        public function __get(string $name) { return $this->props[$name] ?? null; }
        public function getRawAttributes(): array { return $this->raw; }
        public function acknowledge(): PromiseInterface { $this->calls[] = ['ack']; return resolve(null); }
        public function acknowledgeWithResponse(bool $ephemeral = false): PromiseInterface { $this->calls[] = ['ackResponse', $ephemeral]; return resolve(null); }
        public function updateOriginalResponse(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['edit', json_decode((string) json_encode($builder), true)]; return resolve(null); }
        public function updateMessage(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['update', json_decode((string) json_encode($builder), true)]; return resolve(null); }
        public function respondWithMessage(MessageBuilder|string $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['respond', json_decode((string) json_encode($builder), true), $ephemeral]; return resolve(null); }
        public function sendFollowUpMessage(MessageBuilder $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['followup', json_decode((string) json_encode($builder), true), $ephemeral]; return resolve(null); }
        public function showModal(string $title, string $custom_id, $components, ?callable $submit = null): PromiseInterface { $this->calls[] = ['modal', $title, $custom_id, json_decode((string) json_encode($components), true)]; return resolve(null); }
    }

    final class CoexistMessage extends Message
    {
        public array $props = [];
        public array $replies = [];
        public array $reactions = [];
        public static function make(): self
        {
            return (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        }
        public function __isset(string $name): bool { return isset($this->props[$name]); }
        public function __get(string $name) { return $this->props[$name] ?? null; }
        public function reply($message): PromiseInterface
        {
            $this->replies[] = is_string($message) ? $message : json_decode((string) json_encode($message), true);

            return resolve($this);
        }
        public function react($emoticon): PromiseInterface
        {
            $this->reactions[] = $emoticon;

            return resolve(null);
        }
    }

    // -------------------------------------------------------------------------
    // 1. Registry & CustomId Isolation (`civ:` vs `cloud:`)
    // -------------------------------------------------------------------------
    check(Registry::defaultStaffRoot('civ') === 'civstaff', 'Default staff root stays civstaff');
    check(Registry::defaultStaffRoot('cloud') === 'cloud_staff', 'Custom root staff root becomes cloud_staff');
    check(throws(static fn () => new Registry('BadRoot'), InvalidArgumentException::class), 'Uppercase command_root rejected');
    check(throws(static fn () => new Registry('toolongcommandrootname'), InvalidArgumentException::class), 'Overlong command_root rejected');

    $memberWithRoles = static function (array $roles): Member {
        $m = (new ReflectionClass(Member::class))->newInstanceWithoutConstructor();
        (fn () => $this->attributes = ['roles' => $roles])->call($m);

        return $m;
    };
    $roleIds = ['Admin' => '111', 'Owner' => '222', 'Verified' => '333'];
    $hasRank = static fn (Member $m, array $ranks): bool => CommandService::memberHasRank($roleIds, $m, $ranks);
    $admin = $memberWithRoles(['111']);
    $player = $memberWithRoles(['333']);

    $loop = new CoexistLoop();
    $commonServices = [
        'status' => static fn (): MessageBuilder => MessageBuilder::new()->setIsComponentsV2Flag(true)
            ->addComponent(\Discord\Builders\Components\Container::new()->addComponent(\Discord\Builders\Components\TextDisplay::new('## TDM Barracks'))),
        'lookup' => static fn (string $id): ?array => ['ss13' => 'alice'],
        'characters' => static fn (string $id): PromiseInterface => resolve([
            'ckey' => 'alice',
            'slots' => [1 => ['summary' => ['name' => 'Alice'], 'equipment' => [['slot' => 'head', 'name' => 'Helmet', 'text' => 'Steel']]]],
        ]),
        'world' => static fn (): PromiseInterface => resolve([
            'mainland' => 'barracks',
            'fresh' => true,
            'sampled_at' => time(),
            'updated_at' => time(),
            'regions' => [
                'barracks' => ['id' => 'barracks', 'name' => 'Barracks', 'kind' => 'Land', 'state' => 'Online', 'players' => 4, 'epoch' => 'Modern', 'clock' => null, 'phase' => null, 'season' => null, 'stage' => null, 'paused' => false],
            ],
        ]),
        'staff_panel' => [
            'servers' => static fn (): array => [['key' => 'tdm', 'name' => 'TDM', 'status' => 'Online', 'host' => 'OCI', 'players' => 4, 'gaia' => true]],
            'maps' => static fn (): array => ['THE_ART_OF_THE_DEAL'],
            'panic_bunker' => static fn (): bool => false,
            'can_control' => static fn (?Member $m): bool => true,
            'lifecycle' => static fn (string $k, string $op): PromiseInterface => resolve(['accepted' => true]),
            'map_swap' => static fn (string $k, string $map, string $actor): PromiseInterface => resolve(null),
            'toggle_bunker' => static fn (): bool => true,
            'refresh_admins' => static fn (): PromiseInterface => resolve(null),
            'sync_bans' => static fn (): PromiseInterface => resolve(null),
            'fix_roles' => static fn (): PromiseInterface => resolve(null),
        ],
        'staff_player' => [
            'inspect' => static fn (string $q): array => [
                'ckey' => 'alice', 'ckeys' => ['alice'], 'discords' => ['100000000000000001'],
                'ips' => [], 'cids' => [], 'regions' => [], 'verified' => true, 'verification_unavailable' => false,
                'banned' => false, 'altbanned' => false, 'permitted' => false, 'paroled' => false,
                'age' => null, 'ages' => [], 'avatar_url' => null, 'bans' => [], 'rounds' => [],
            ],
            'centcom' => static fn (string $c): array => ['status' => 'empty', 'entries' => [], 'raw' => '[]'],
            'toggle_parole' => static fn (): string => 'ok',
            'toggle_permit' => static fn (): string => 'ok',
            'unban' => static fn (): PromiseInterface => resolve(null),
        ],
        'verify' => [
            'status' => static fn (): array => ['civ13_ckey' => null, 'civ13_role' => false, 'ss14_linked' => false, 'ss14_available' => false, 'read_only' => true, 'softbanned' => false, 'dwa_url' => '', 'ss14_url' => '', 'ss14_steps' => []],
            'issue_code' => static fn (): string => '123456',
            'restore_civ13_role' => static fn (): PromiseInterface => resolve(null),
            'process_byond' => static fn (): string => 'ok',
            'process_ss14' => static fn (): PromiseInterface => resolve('ok'),
        ],
    ];

    $auroraSvc = new CommandService($hasRank, ['prefix' => '!'] + $commonServices);
    $cloudSvc = new CommandService($hasRank, ['command_root' => 'cloud', 'prefix' => '/cloud'] + $commonServices);

    check($auroraSvc->registry->roots() === ['civ', 'civstaff'], 'Aurora defaults to civ and civstaff');
    check($cloudSvc->registry->roots() === ['cloud', 'cloud_staff'], 'Cloud rebinds to cloud and cloud_staff');

    $cloudSchema = $cloudSvc->registry->schema('cloud');
    $cloudStaffSchema = $cloudSvc->registry->schema('cloud_staff');
    check($cloudSchema['name'] === 'cloud' && ! isset($cloudSchema['default_member_permissions']), '/cloud schema valid');
    check($cloudStaffSchema['name'] === 'cloud_staff' && $cloudStaffSchema['default_member_permissions'] === (string) (1 << 40), '/cloud_staff schema gated behind MODERATE_MEMBERS');
    check(Registry::schemaSize($cloudSchema) <= Registry::SCHEMA_BUDGET && Registry::schemaSize($cloudStaffSchema) <= Registry::SCHEMA_BUDGET, 'Cloud schemas fit budget');

    // Verify all custom_ids generated by /cloud Hub and Actions use `cloud:` and never `civ:`.
    $cloudHomePayload = json_decode((string) json_encode($cloudSvc->hub->home($admin)->toMessage()), true);
    $cloudHomeIds = array_values(array_filter(array_column(walkComponents($cloudHomePayload), 'custom_id')));
    check($cloudHomeIds !== [], 'Cloud home renders interactive components');
    foreach ($cloudHomeIds as $cid) {
        check(str_starts_with($cid, 'cloud:'), "Cloud hub home leaked non-cloud custom_id: {$cid}");
        check($auroraSvc->router->handle((function () use ($cid, $admin): CoexistInteraction {
            $i = CoexistInteraction::make();
            $i->props = ['type' => Interaction::TYPE_MESSAGE_COMPONENT, 'data' => (object) ['custom_id' => $cid], 'member' => $admin, 'message' => (object) ['flags' => 64], 'user' => (object) ['id' => '1']];

            return $i;
        })()) === null, "Aurora router must ignore cloud custom_id `{$cid}`");
    }

    // Verify Aurora `civ:` clicks are ignored by Cloud router (zero double-acknowledge races!).
    $auroraHomePayload = json_decode((string) json_encode($auroraSvc->hub->home($admin)->toMessage()), true);
    $auroraHomeIds = array_values(array_filter(array_column(walkComponents($auroraHomePayload), 'custom_id')));
    foreach ($auroraHomeIds as $cid) {
        check(str_starts_with($cid, 'civ:'), "Aurora hub home must keep civ: custom_id: {$cid}");
        $i = CoexistInteraction::make();
        $i->props = ['type' => Interaction::TYPE_MESSAGE_COMPONENT, 'data' => (object) ['custom_id' => $cid], 'member' => $admin, 'message' => (object) ['flags' => 64], 'user' => (object) ['id' => '1']];
        check($cloudSvc->router->handle($i) === null && $i->calls === [], "Cloud router must ignore Aurora custom_id `{$cid}` without acknowledging");
    }

    // Verify async Action cards (WorldOverview, CharacterView, StaffPanel, StaffPlayer, ServerStatus, Verify) emit `cloud:` custom_ids when invoked through Cloud router!
    foreach ([
        ['cloud:r:server.status', $player],
        ['cloud:r:world.overview', $player],
        ['cloud:r:character.view', $player],
        ['cloud:r:panel', $admin],
        ['cloud:r:verify', $player],
        ['cloud:a:panel:x_restart_0', $admin],
        ['cloud:a:player:xu_alice', $admin],
    ] as [$clickId, $who]) {
        $i = CoexistInteraction::make();
        $i->props = ['type' => Interaction::TYPE_MESSAGE_COMPONENT, 'data' => (object) ['custom_id' => $clickId], 'member' => $who, 'message' => (object) ['flags' => 64], 'user' => (object) ['id' => '1']];
        $promise = $cloudSvc->router->handle($i);
        check($promise !== null, "Cloud router must handle {$clickId}");
        settle($promise);
        $encodedCalls = json_encode($i->calls);
        check(! str_contains((string) $encodedCalls, '"civ:'), "Cloud action `{$clickId}` leaked a `civ:` custom_id: {$encodedCalls}");
        check(str_contains((string) $encodedCalls, '"cloud:'), "Cloud action `{$clickId}` did not emit `cloud:` custom_ids");
    }

    // Verify modal form custom_ids also use `cloud:f:...` and submit cleanly on Cloud while ignored on Aurora.
    $openWhois = CoexistInteraction::make();
    $openWhois->props = ['type' => Interaction::TYPE_MESSAGE_COMPONENT, 'data' => (object) ['custom_id' => 'cloud:r:whois'], 'member' => $admin, 'message' => (object) ['flags' => 64], 'user' => (object) ['id' => '1']];
    settle($cloudSvc->router->handle($openWhois));
    check($openWhois->calls[0][0] === 'modal' && $openWhois->calls[0][2] === 'cloud:f:whois', 'Cloud modal uses cloud:f:whois');
    check(CustomId::activePrefix() === CustomId::PREFIX, 'CustomId::activePrefix restored to civ: after router execution');

    // Ticket & Notices & DiscordEntry custom_id prefixing for custom command_root:
    $cloudTicket = HttpServiceManager::ticketCard('h1', 'ahelp', 'alice', null, 'open', 'cloud');
    $ticketJson = (string) json_encode($cloudTicket);
    check(str_contains($ticketJson, 'cloud_ticket:claim:h1') && str_contains($ticketJson, 'cloud:a:player:o_alice') && ! str_contains($ticketJson, '"civ:'), 'Cloud ticket cards namespace ticket and dossier custom_ids');
    $defaultTicket = HttpServiceManager::ticketCard('h1', 'ahelp', 'alice');
    $defaultTicketJson = (string) json_encode($defaultTicket);
    check(str_contains($defaultTicketJson, '"ticket:claim:h1"') && str_contains($defaultTicketJson, '"civ:a:player:o_alice"'), 'Default ticket cards stay unchanged');

    $sentNotices = [];
    $cloudNotices = new Notices(['100000000000000001' => ['plan_waiting' => true]], static fn () => true, static fn () => ['100000000000000001'], static function (string $id, MessageBuilder $m) use (&$sentNotices): void {
        $sentNotices[] = json_encode($m);
    }, null, null, 'cloud:');
    settle($cloudNotices->deliver(['ckey' => 'alice', 'kind' => 'plan_waiting', 'text' => 'Need bricks', 'slot' => 1, 'plan' => '9b61f56c', 'region' => 'gaia']));
    check(count($sentNotices) === 1 && str_contains((string) $sentNotices[0], 'cloud:r:orders.requests') && ! str_contains((string) $sentNotices[0], 'civ:'), 'Notices uses configured custom_id prefix');

    $entryButtonsJson = (string) json_encode(DiscordEntry::buttons('100000000000000001', 'cloud:'));
    check(str_contains($entryButtonsJson, 'cloud:a:discord-play:a-100000000000000001'), 'DiscordEntry buttons support cloud: prefix');

    // -------------------------------------------------------------------------
    // 2. Full Civ13 Coexistence Startup (`legacy_slash_enabled: false`, `passive_guild_events: false`, `command_symbol: "/cloud"`)
    // -------------------------------------------------------------------------
    $tmp = sys_get_temp_dir().'/centurion-cloud-coexist-'.bin2hex(random_bytes(8));
    mkdir($tmp, 0777, true);
    mkdir($tmp.'/vendor', 0777, true);
    mkdir($tmp.'/state', 0777, true);
    mkdir($tmp.'/git', 0777, true);
    mkdir($tmp.'/tdm/barracks/SQL', 0777, true);
    mkdir($tmp.'/tdm/battle/SQL', 0777, true);
    file_put_contents($tmp.'/vendor/autoload.php', '<?php');
    file_put_contents($tmp.'/separate.env', "TOKEN=synthetic\n");
    file_put_contents($tmp.'/python3', '');
    file_put_contents($tmp.'/shard_group.py', '');
    file_put_contents($tmp.'/group_deploy.py', '');
    $tdmGroupPath = $tmp.'/tdm.json';
    file_put_contents($tdmGroupPath, json_encode([
        'root' => $tmp.'/tdm',
        'mainland' => 'barracks',
        'regions' => [
            ['id' => 'barracks', 'name' => 'Barracks', 'port' => 1714],
            ['id' => 'battle', 'name' => 'Battle', 'port' => 1715],
        ],
    ]));

    $oldCwd = getcwd();
    $oldProfileEnv = getenv('CIVILIZATIONBOT_PROFILE');
    putenv('CIVILIZATIONBOT_PROFILE=offline-cloud-coexist');
    chdir($tmp.'/state');

    try {
        // Validate PortableProfile accepts Linux-style multi-shard server + cloud coexistence options.
        $profileData = [
            'schema' => 'civilizationbot.portable.v1',
            'root' => $tmp,
            'env_file' => $tmp.'/separate.env',
            'state_dir' => $tmp.'/state',
            'gitdir' => $tmp.'/git',
            'http_port' => 25565,
            'options' => [
                'owner_id' => '196253985072611328',
                'technician_id' => '116927250145869826',
                'civ13_guild_id' => '468979034571931648',
                'command_root' => 'cloud',
                'command_symbol' => '/cloud',
                'legacy_slash_enabled' => false,
                'passive_guild_events' => false,
                'status_channels' => [
                    [
                        'channel' => '188888888888888888',
                        'region_group' => $tdmGroupPath,
                        'name' => 'Oracle Cloud TDM',
                        'host' => 'Oracle Cloud',
                    ],
                ],
                'channel_ids' => [],
                'role_ids' => $roleIds,
            ],
            'servers' => [
                'tdm' => [
                    'enabled' => true,
                    'basedir' => $tmp.'/tdm/barracks',
                    'region_group' => $tdmGroupPath,
                    'follow_front_door' => true,
                    'shard_group' => [
                        'enabled' => true,
                        'python' => $tmp.'/python3',
                        'script' => $tmp.'/shard_group.py',
                        'config' => $tdmGroupPath,
                        'region' => 'barracks',
                        'kill' => 'stop',
                        'systemd_scope' => 'auto',
                    ],
                    'deploy' => [
                        'enabled' => true,
                        'python' => $tmp.'/python3',
                        'script' => $tmp.'/group_deploy.py',
                        'config' => $tdmGroupPath,
                        'host_unit' => 'civ13-host.service',
                        'systemd_scope' => 'auto',
                    ],
                    'ip' => '127.0.0.1',
                    'port' => 1714,
                    'name' => 'Cloud TDM',
                    'host' => 'Oracle Cloud',
                    'discussion' => '', 'playercount' => '', 'ooc' => '', 'lobby' => '', 'asay' => '', 'ic' => '',
                    'transit' => '', 'adminlog' => '', 'debug' => '', 'garbage' => '', 'runtime' => '', 'attack' => '',
                ],
                'tdmbattle' => [
                    'enabled' => true,
                    'shard_of' => 'tdm',
                    'basedir' => $tmp.'/tdm/battle',
                    'shard_group' => [
                        'enabled' => true,
                        'python' => $tmp.'/python3',
                        'script' => $tmp.'/shard_group.py',
                        'config' => $tdmGroupPath,
                        'region' => 'battle',
                        'kill' => 'stop',
                        'systemd_scope' => 'auto',
                    ],
                    'ip' => '127.0.0.1',
                    'port' => 1715,
                    'name' => 'Cloud TDM Battle',
                    'host' => 'Oracle Cloud',
                    'discussion' => '', 'playercount' => '', 'ooc' => '', 'lobby' => '', 'asay' => '', 'ic' => '',
                    'transit' => '', 'adminlog' => '', 'debug' => '', 'garbage' => '', 'runtime' => '', 'attack' => '',
                ],
            ],
        ];
        $profilePath = $tmp.'/centurion-profile.json';
        file_put_contents($profilePath, json_encode($profileData, JSON_PRETTY_PRINT));
        $loadedProfile = PortableProfile::load($profilePath);
        $runtimeOpts = PortableProfile::runtimeOptions($loadedProfile);
        check($runtimeOpts['command_root'] === 'cloud' && $runtimeOpts['command_symbol'] === '/cloud', 'PortableProfile preserves command_root and command_symbol');
        check($runtimeOpts['legacy_slash_enabled'] === false && $runtimeOpts['passive_guild_events'] === false, 'PortableProfile preserves coexistence booleans');

        $discord = new CoexistDiscord($loop);
        // Pre-seed Aurora's live global & guild commands to prove Cloud startup NEVER overwrites or deletes them!
        foreach (['civ', 'civstaff', 'ckey', 'ckeyinfo', 'bancheck', 'join_campaign', 'assign_faction', 'ping'] as $existingGlobal) {
            $discord->globalCommands->saved[$existingGlobal] = new Command($discord, ['id' => 'id_'.$existingGlobal, 'name' => $existingGlobal]);
        }
        foreach (['unban', 'parole', 'release', 'permit', 'revoke', 'approveme'] as $existingGuild) {
            $discord->guildCommands->saved[$existingGuild] = new Command($discord, ['id' => 'gid_'.$existingGuild, 'name' => $existingGuild]);
        }

        $initFuncRan = 0;
        $bot = new Civ13(array_merge([
            'discord' => $discord,
            'loop' => $loop,
            'logger' => new Logger('coexist-test', [new NullHandler()]),
            'stats' => (new ReflectionClass(Stats::class))->newInstanceWithoutConstructor(),
            'browser' => new Browser(new CoexistConnector()),
            'filesystem' => new FallbackFilesystem(),
            'functions' => [
                'init' => [static function () use (&$initFuncRan): void { ++$initFuncRan; }],
            ],
        ], $runtimeOpts), [], [], null);

        $discord->emit('init', [$discord]);
        $loop->fireBootstrap();

        check($bot->slash instanceof Slash, 'Slash service initialized');
        check(! isset($bot->panels), 'Panels service skipped when legacy_slash_enabled is false');
        check($initFuncRan === 0, 'Passive init status tickers skipped when passive_guild_events is false');
        check($discord->listeners('GUILD_MEMBER_ADD') === [], 'No duplicate GUILD_MEMBER_ADD welcome/role listeners attached');
        check($discord->listeners('THREAD_CREATE') === [], 'No duplicate THREAD_CREATE ban-appeal listeners attached');
        $periodicIntervals = array_map(static fn ($t) => $t->getInterval(), $loop->timers);
        check(in_array(15.0, $periodicIntervals, true) && in_array(60.0, $periodicIntervals, true) && in_array(600.0, $periodicIntervals, true), 'Explicit status_channels (#cloud) watcher stays active even when passive_guild_events is false');

        // Command registration reconciliation assertions:
        check($discord->globalCommands->saveCalls === ['cloud', 'cloud_staff'], 'Only cloud and cloud_staff were saved globally: '.implode(',', $discord->globalCommands->saveCalls));
        check($discord->globalCommands->deleteCalls === [], 'Zero global commands were deleted (Aurora /civ, /civstaff, and legacy commands untouched!)');
        check($discord->guildCommands->freshens === 0 && $discord->guildCommands->saveCalls === [] && $discord->guildCommands->deleteCalls === [], 'Zero guild commands touched when legacy_slash_enabled is false');
        check(isset($discord->globalCommands->saved['civ'], $discord->globalCommands->saved['civstaff'], $discord->globalCommands->saved['cloud'], $discord->globalCommands->saved['cloud_staff']), 'Both /civ* and /cloud* coexist in global command repository');

        // Registered slash listener assertions:
        $registeredKeys = array_keys($discord->commands());
        check(in_array('cloud', $registeredKeys, true) && in_array('cloud_staff', $registeredKeys, true), 'Bot listens to /cloud and /cloud_staff');
        check(! in_array('civ', $registeredKeys, true) && ! in_array('civstaff', $registeredKeys, true) && ! in_array('ping', $registeredKeys, true) && ! in_array('approveme', $registeredKeys, true), 'Bot registers zero listeners for /civ, /civstaff, /ping, or /approveme');

        // Text prefix isolation assertions:
        $guildObj = $discord->guilds->get('id', '468979034571931648');
        $mkMsg = static function (string $content) use ($guildObj, $player): CoexistMessage {
            $m = CoexistMessage::make();
            $m->props = [
                'content' => $content,
                'guild' => $guildObj,
                'guild_id' => '468979034571931648',
                'channel_id' => '799952134426591273',
                'user_id' => '100000000000000001',
                'author' => (object) ['id' => '100000000000000001', 'bot' => false],
                'member' => $player,
            ];

            return $m;
        };

        // Aurora prefixes (`!civ`, `@Centurion`, `!ping`, `/cloudberry`) MUST NOT trigger Cloud bot!
        foreach (['!civ server status', '!menu', '<@999999999999999999> ping', '<@!999999999999999999> help', 'civ ping', '/cloudberry'] as $ignoredText) {
            $msg = $mkMsg($ignoredText);
            check($bot->filterMessage($msg)['called'] === false, "Cloud bot must ignore `{$ignoredText}`");
            check($bot->messageServiceManager->handle($msg) === null && $msg->replies === [], "Cloud MessageServiceManager must not reply to `{$ignoredText}`");
        }

        // `/cloud` and `/cloud ping` and `/cloud menu` DO trigger Cloud bot!
        $cloudPingMsg = $mkMsg('/cloud ping');
        check($bot->filterMessage($cloudPingMsg)['called'] === true, '/cloud ping addresses Cloud bot');
        settle($bot->messageServiceManager->handle($cloudPingMsg));
        check(count($cloudPingMsg->replies) === 1 && str_contains(json_encode($cloudPingMsg->replies[0]), 'Pong!'), '/cloud ping replies Pong!');

        $cloudMenuMsg = $mkMsg('/cloud menu');
        settle($bot->messageServiceManager->handle($cloudMenuMsg));
        check(count($cloudMenuMsg->replies) === 1 && str_contains(json_encode($cloudMenuMsg->replies[0]), 'cloud:s'), '/cloud menu opens hub with cloud: custom_ids');
    } finally {
        chdir($oldCwd);
        putenv($oldProfileEnv === false ? 'CIVILIZATIONBOT_PROFILE' : 'CIVILIZATIONBOT_PROFILE='.$oldProfileEnv);
        $rm = static function (string $path) use (&$rm): void {
            if (! file_exists($path)) {
                return;
            }
            if (is_dir($path)) {
                foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $child) {
                    $rm($path.'/'.$child);
                }
                @rmdir($path);
            } else {
                @unlink($path);
            }
        };
        $rm($tmp);
    }

    echo "PASS cloud command-root coexistence: /cloud + /cloud_staff schemas, cloud: custom_id isolation, legacy slash & passive event suppression, text prefix isolation, and multi-shard portable profile\n";
}
