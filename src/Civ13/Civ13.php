<?php

declare(strict_types=1);

/*
 * This file is a part of the Civilizationbot project.
 *
 * Copyright (c) 2021-present Valithor Obsidion <valithor@civ13.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Civ13;

use Byond\Byond;
use Civ13\Core\BanCoordinator;
use Civ13\Core\BotContainer;
use Civ13\Core\Civ13Config;
use Civ13\Core\Civ13LifecycleService;
use Civ13\Core\ComponentTextHelper;
use Civ13\Core\DiscordMessagingService;
use Civ13\Core\DiscordRoleService;
use Civ13\Core\JsonStateStore;
use Civ13\Core\LogFileNavigator;
use Civ13\Core\RegionSyncHelper;
use Civ13\Player\BanIndex;
use Civ13\Player\CkeyGraphResolver;
use Civ13\Player\CkeyInfoFormatter;
use Civ13\Player\IpLookupService;
use Civ13\Player\LogIndex;
use Civ14\GameServer as SS14GameServer;
use Civ14\Verifier as SS14Verifier;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Helpers\BigInt;
use Discord\Helpers\Collection;
use Discord\Helpers\CollectionInterface;
use Discord\Helpers\ExCollectionInterface;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message;
use Discord\Parts\Embed\Embed;
use Discord\Parts\Guild\Guild;
use Discord\Parts\Guild\Role;
use Discord\Parts\Thread\Thread;
use Discord\Parts\User\Activity;
use Discord\Parts\User\Member;
use Discord\Stats;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Filesystem\AdapterInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use VerifierServer\Server as VerifierServer;

use function React\Promise\resolve;

class Civ13
{
    public const string VERSION = '5.0.0-dev';
    public const maps = '/code/__defines/maps.dm';
    public const log_basedir = '/data/logs';
    public const playernotes_basedir = '/data/player_saves';
    public const discord2ooc = '/SQL/discord2ooc.txt';
    public const discord2admin = '/SQL/discord2admin.txt';
    public const discord2lobby = '/SQL/discord2lobby.txt';
    public const discord2team = '/SQL/discord2team.txt';
    public const discord2dm = '/SQL/discord2dm.txt';
    public const discord2ticket = '/SQL/discord2ticket.txt';
    public const discord2ban = '/SQL/discord2ban.txt';
    public const discord2unban = '/SQL/discord2unban.txt';
    public const admins = '/SQL/admins.txt';
    public const whitelist = '/SQL/whitelist.txt';

    /** Bot state kept as JSON in the file cache: property name => file name. Loaded by {@see __loadOrInitializeVariables()}. */
    public const array STATE_FILES = [
        'tests' => 'tests.json',
        'paroled' => 'paroled.json',
        'permitted' => 'permitted.json',
        'softbanned' => 'softbanned.json',
        'panic_bans' => 'panic_bans.json',
        'ooc_badwords_warnings' => 'ooc_badwords_warnings.json',
        'ic_badwords_warnings' => 'ic_badwords_warnings.json',
        'ages' => 'ages.json',
        'ip_data' => 'ip_data.json',
        'vpn_bans' => 'vpn_bans.json',
    ];

    public const bans = '/SQL/bans.txt';
    public const playerlogs = '/SQL/playerlogs.txt';
    public const factionlist = '/SQL/factionlist.txt';
    public const sportsteams = '/SQL/sports_teams.txt';
    public const awards = '/SQL/awards.txt';
    public const awards_br = '/SQL/awards_br.txt';
    public const updateserverabspaths = '/scripts/updateserverabspaths.py';
    public const serverdata = '/serverdata.txt';
    public const killsudos = '/scripts/killsudos.py';
    public const killciv13 = '/scripts/killciv13.py';
    public const mapswap = '/scripts/mapswap.py';
    public const dmb = '/civ13.dmb';
    public const ooc_path = '/ooc.log';
    public const asay_path = '/admin.log';
    public const ranking_path = '/ranking.txt';
    public const insults_path = 'insults.txt';
    public const status = 'status.txt';
    /** @var array<string> */
    public const array faction_teams = ['Red Faction', 'Blue Faction'];
    /** @var array<string> */
    public const array faction_admins = ['Faction Organizer'];
    public const IP_DATA_TTL = 604800;
    public const DISCORD_ROLE_AUTHORITY_MESSAGE = 'Discord roles are managed by the primary CivilizationBot on civ13.com.';

    public readonly string $gitdir;
    public string $portable_state_dir = '';
    public array $faction_ids = [];
    public bool $ready = false;
    public ?\Civ13\Calendar\PublicCalendar $calendarSync = null;
    private ?DiscordEntry $discordEntry = null;
    public array $options = [];
    public Byond $byond;
    public Moderator $moderator;
    public Verifier $verifier;
    private ?AdminFileSync $adminFileSync = null;
    private ?AccessFileSync $accessFileSync = null;
    private ?RegionSyncHelper $regionSyncHelper = null;
    public ?SS14Verifier $ss14verifier = null;
    public string $welcome_message = '';
    public \Closure $onFulfilledDefault;
    public \Closure $onRejectedDefault;
    public Slash $slash;
    public Panels $panels;
    public HttpServiceManager $httpServiceManager;
    public MessageServiceManager $messageServiceManager;
    public CommandServiceManager $commandServiceManager;
    public string $webserver_url = 'www.valzargaming.com';
    public LoopInterface $loop;
    public Discord $discord;
    public Browser $browser;
    public AdapterInterface $filesystem;
    public LoggerInterface $logger;
    public Stats $stats;
    public string $filecache_path = '';
    public array $softbanned = [];
    public array $paroled = [];
    public array $ages = [];
    public array $ip_data = [];
    public string $minimum_age = '-21 days';
    public array $permitted = [];
    public array $blacklisted_regions = ['77.124', '77.125', '77.126', '77.127', '77.137.', '77.138.', '77.139.', '77.238.175', '77.91.69', '77.91.71', '77.91.74', '77.91.79', '77.91.88', '77.75.145.'];
    /** @var TimerInterface[] */
    public array $timers = [];
    public array $serverinfo = [];
    public array $players = [];
    public array $seen_players = [];
    public int $playercount_ticker = 0;
    /** @var GameServer[] */
    public array $gameservers = [];
    /** @var GameServer[] */
    public array $enabled_gameservers = [];
    /** @var SS14GameServer[] */
    public array $civ14_gameservers = [];
    /** @var SS14GameServer[] */
    public array $civ14_enabled_gameservers = [];
    public bool $moderate = true;
    public array $ooc_badwords = [];
    public array $ooc_badwords_warnings = [];
    public array $ic_badwords = [];
    public array $ic_badwords_warnings = [];
    public bool $legacy = true;
    public array $functions = ['init' => [], 'ready_slash' => [], 'messages' => [], 'misc' => []];
    public array $server_funcs_uncalled = [];
    public string $command_symbol = '@Civilizationbot';
    public string $command_root = \Civ13\Command\Registry::ROOT;
    public bool $legacy_slash_enabled = true;
    public bool $passive_guild_events = true;
    public bool $allow_mention_prefix = true;
    public string $owner_id = '196253985072611328';
    public string $technician_id = '116927250145869826';
    public string $embed_footer = '';
    public string $civ13_guild_id = '468979034571931648';
    public string $civ_token = '';
    public string $github = 'https://github.com/VZGCoders/Civilizationbot';
    public string $discord_invite = 'https://civ13.com/discord';
    public string $discord_formatted = 'civ13.com slash discord';
    public string $rules = 'civ13.com slash rules';
    public string $verify_url = 'http://valzargaming.com:8080/verified/';
    public string $serverinfo_url = '';
    public bool $webserver_online = true;
    public bool $verifier_online = true;
    public array $folders = [];
    public array $files = [];
    public array $ips = [];
    public array $ports = [];
    public array $channel_ids = [];
    public array $role_ids = [];
    public array $unsetRoleKeys = [];
    public array $tests = [];
    public bool $panic_bunker = false;
    public array $panic_bans = [];
    public array $vpn_bans = [];
    public Message $restart_message;

    private string $constructed_file;
    private RestartPolicy $restartPolicy;
    private PromiseMiddleware $then;
    private ?BotContainer $container = null;
    private ?JsonStateStore $stateStore = null;
    private ?LogIndex $logIndex = null;
    private ?BanIndex $banIndex = null;
    private ?CkeyGraphResolver $ckeyGraph = null;
    private ?IpLookupService $ipLookup = null;
    private ?DiscordRoleService $roleService = null;
    private ?DiscordMessagingService $messagingService = null;
    private ?BanCoordinator $banCoordinator = null;

    public function __construct(
        array $options = [],
        array $civ13_server_settings = [],
        array $civ14_server_settings = [],
        public ?VerifierServer $verifier_server = null,
    ) {
        if (PHP_INT_SIZE === 4 && ! BigInt::init()) {
            throw new \RuntimeException('ext-gmp is not loaded. Permissions will NOT work correctly!');
        }
        $this->constructed_file = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'];
        $this->restartPolicy = new RestartPolicy($options['restart_mode'] ?? 'legacy');
        $this->portable_state_dir = $options['portable_state_dir'] ?? '';
        $this->logger = Civ13Config::initialLogger($options);
        if (! in_array(php_sapi_name(), ['cli', 'micro'], true)) {
            $this->logger->critical('DiscordPHP will not run on a webserver. Please use PHP CLI to run a DiscordPHP bot.');
        }

        $options = $this->resolveOptions($options);
        $this->options = &$options;
        if (isset($options['discord']) && ($options['discord'] instanceof Discord)) {
            $this->discord = &$options['discord'];
        } elseif (isset($options['discord_options']) && is_array($options['discord_options'])) {
            $this->discord = new Discord($options['discord_options']);
        } else {
            $this->logger->error('No Discord instance or options passed in options!');
        }

        $this->loop = $options['loop'];
        $this->browser = $options['browser'];
        $this->filesystem = $options['filesystem'];
        $this->stats = $options['stats'];
        $this->filecache_path = getcwd() . '/json/';
        if (isset($options['filecache_path']) && is_string($options['filecache_path'])) {
            $this->filecache_path = rtrim($options['filecache_path'], '/') . '/';
            $options['filecache_path'] = $this->filecache_path;
        }
        if (! is_dir($this->filecache_path)) {
            mkdir($this->filecache_path, 0755, true);
        }
        if (isset($options['gitdir'])) {
            $this->gitdir = $options['gitdir'];
        }
        Civ13LifecycleService::hydrateOptions($this, $options);
        $this->container = new BotContainer($this->loop, $this->logger, $this->browser, $this->filecache_path, $this->discord);
        $this->stateStore = $this->container->stateStore;
        $this->logIndex = $this->container->logIndex;
        $this->banIndex = $this->container->banIndex;
        $this->ckeyGraph = $this->container->ckeyGraph;
        $this->ipLookup = $this->container->ipLookup;
        $this->afterConstruct($options, $civ13_server_settings, $civ14_server_settings);
    }

    private function afterConstruct(array $options = [], array $civ13_server_settings = [], array $civ14_server_settings = []): void
    {
        $this->__loadOrInitializeVariables();
        new Moderator($this);
        new Verifier($this, $options);
        if ($this->verifier_server !== null) {
            new SS14Verifier($this);
        }
        foreach ($civ13_server_settings as $gameserver_options) {
            new GameServer($this, $gameserver_options);
        }
        foreach ($civ14_server_settings as $gameserver_options) {
            new SS14GameServer($this, $gameserver_options);
        }
        $this->byond = new Byond();
        try {
            $this->calendarSync = \Civ13\Calendar\PublicCalendar::attach($this, $options['calendar_sync']);
        } catch (\Throwable) {
            $this->logger->warning('Public calendar synchronization inactive: configuration or storage unavailable');
        }
        $this->httpServiceManager = new HttpServiceManager($this);
        $this->messageServiceManager = new MessageServiceManager($this);
        Civ13LifecycleService::registerInitHandler(
            $this,
            $options,
            fn () => $this->initializeAdminFileSync($options['admin_file_sync']),
            fn () => $this->initializeAccessFileSync($options['access_file_sync']),
            fn () => $this->__UpdateDiscordVariables(),
        );
    }

    private function initializeAdminFileSync(array $adminSync): void
    {
        if (($adminSync['enabled'] ?? false) !== false) {
            try {
                $this->adminFileSync = AdminFileSync::attach($this, $adminSync, $adminSync['admin_file'] ?? '');
            } catch (\Throwable) {
                $this->adminFileSync = null;
                try {
                    $this->logger->warning('Admin file synchronization inactive: runtime attachment failed');
                } catch (\Throwable) {
                }
            }
        }
    }

    /** Strict flag validation reports direct-config mistakes; false remains inert. */
    private function initializeAccessFileSync(array $settings): void
    {
        Civ13LifecycleService::initializeAccessFileSync($this, $settings, $this->accessFileSync);
    }

    private function resolveOptions(array &$options = []): array
    {
        $logger = $this->logger ?? Civ13Config::initialLogger($options);
        $resolved = Civ13Config::resolve($options, $logger, $this->unsetRoleKeys);
        $options = $resolved['options'];
        $this->welcome_message = $options['welcome_message'];
        $this->logger = $options['logger'];
        $this->onFulfilledDefault = $resolved['onFulfilledDefault'];
        $this->onRejectedDefault = $resolved['onRejectedDefault'];
        $this->then = $resolved['then'];

        return $options;
    }

    private function __loadOrInitializeVariables(): void
    {
        foreach ($this->stateStore()->loadAll(self::STATE_FILES) as $property => $data) {
            $this->{$property} = $data;
        }
        if (! $this->serverinfo_url) {
            $this->serverinfo_url = "http://{$this->webserver_url}/servers/serverinfo.json";
        }
        $this->embed_footer = $this->github ? $this->github . PHP_EOL : '';
        $this->faction_ids = array_values(array_filter(array_map(fn ($key) => $this->role_ids[$key] ?? null, self::faction_teams)));
    }

    private function __UpdateDiscordVariables(): void
    {
        $this->embed_footer .= "{$this->discord->username}#{$this->discord->discriminator} by valithor" . PHP_EOL;
        $this->messagingService?->setEmbedFooter($this->embed_footer);
    }

    public function then(PromiseInterface $promise, ?callable $onFulfilled = null, ?callable $onRejected = null): PromiseInterface
    {
        return ($this->then)($promise, $onFulfilled, $onRejected);
    }

    public function deferUntilReady(callable $callback, ?string $function = null): void
    {
        if ($this->ready) {
            $callback();

            return;
        }
        $this->logger->info($function ? "Deferring callback until ready. Event: $function" : 'Deferring callback until ready. Function: ' . (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function'] ?? 'unknown'));
        $this->discord->once('init', $callback);
    }

    public function filterMessage(Message $message): array
    {
        if (! $message->guild || $message->guild->owner_id !== $this->owner_id) {
            return ['message_content' => '', 'message_content_lower' => '', 'called' => false];
        }
        $prefixes = $this->allow_mention_prefix ? ["<@{$this->discord->id}>", "<@!{$this->discord->id}>", $this->command_symbol] : [$this->command_symbol];
        $call = null;
        foreach ($prefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($message->content, $prefix)) {
                if (! $this->allow_mention_prefix && preg_match('/^[\/!]?[a-z0-9_-]+$/iD', $prefix) === 1) {
                    $next = $message->content[strlen($prefix)] ?? '';
                    if ($next !== '' && ! ctype_space($next)) {
                        continue;
                    }
                }
                $call = $prefix;
                break;
            }
        }
        $content = $call ? trim(substr($message->content, strlen($call))) : $message->content;

        return ['message_content' => $content, 'message_content_lower' => strtolower($content), 'called' => $call !== null];
    }

    public static function sanitizeInput(string $input = '', bool $lower = true): string
    {
        return trim(str_replace(['<@!', '<@&', '<@', '>', '.', '_', '-', '+', ' '], '', $lower ? strtolower($input) : $input));
    }

    public function hasRequiredConfigRoles(array $required_roles = []): bool { return $this->roleService()->hasRequiredConfigRoles($required_roles); }

    public function resolveRoleIds(): void
    {
        $res = $this->roleService()->resolveRoleIds($this->role_ids, $this->unsetRoleKeys);
        $this->role_ids = $res['role_ids'];
        $this->faction_ids = $res['faction_ids'];
    }

    public function applyRoleNames(array $names): void
    {
        $res = $this->roleService()->applyRoleNames($names, $this->role_ids, $this->unsetRoleKeys);
        $this->role_ids = $res['role_ids'];
        $this->faction_ids = $res['faction_ids'];
    }

    public static function fallbackRoleIds(array $roleIds, array $roles): array { return DiscordRoleService::fallbackRoleIds($roleIds, $roles); }

    public function run(): void
    {
        if (isset($this->verifier_server) && $this->verifier_server !== null) {
            $this->logger->info('Starting verifier server');
            $this->verifier_server->start();
        }
        $this->logger->info('Starting Discord loop');
        if (! isset($this->discord)) {
            $this->logger->warning('Discord not set!');
        }
    }

    public function stop(bool $closeLoop = true): void
    {
        $this->stateStore?->flushAll();
        $this->stopOptionalSyncs();
        $this->logger->info('Shutting down');
        if (isset($this->httpServiceManager->socket)) {
            $this->httpServiceManager->socket->close();
        }
        if (isset($this->verifier_server)) {
            $this->verifier_server->close();
        }
        if (isset($this->discord)) {
            $this->discord->close(false);
        }
        if ($closeLoop) {
            $this->loop->stop();
        }
    }

    public function hostedVerificationRefreshed(Verifier $verifier): void
    {
        if (! isset($this->verifier) || $this->verifier !== $verifier) {
            return;
        }
        $this->adminFileSync?->verificationChanged();
        $this->accessFileSync?->verificationChanged();
        if (($verifier->readOnly ?? false) && ! empty($this->enabled_gameservers)) {
            $this->regionSyncHelper = Civ13LifecycleService::publishRegionSync($this->regionSyncHelper, $this->enabled_gameservers, $this->options['access_file_sync'] ?? [], $verifier->hostedRecords(), $this->logger ?? null);
        }
    }

    public function accessFileSyncPreview(): array
    {
        return Civ13LifecycleService::accessFileSyncPreview($this->options['access_file_sync'] ?? [], $this->accessFileSync);
    }

    public function restart(?string $file = null): PromiseInterface
    {
        if (getenv('CIVILIZATIONBOT_PROFILE')) {
            $this->stop();

            return resolve(null);
        }

        return $this->restartPolicy->restart($file, fn () => $this->stop(), fn (?string $entry) => OSFunctions::restart($entry ?? $this->constructed_file));
    }

    public function CPU(): string { return Civ13Config::cpuUsage($this->loop ?? null); }
    public function cpuAsync(): PromiseInterface { return Civ13Config::cpuUsageAsync($this->loop ?? null); }
    public function statusChanger(Activity $activity, string $state = 'online'): void { $this->discord->updatePresence($activity, false, $state); }

    public function canWriteDiscordRoles(): bool
    {
        return $this->portable_state_dir === '' && ! ($this->options['verification_read_only'] ?? false) && ! (isset($this->verifier->readOnly) && $this->verifier->readOnly);
    }

    public function addDiscordRole(Member $member, mixed $role, ?string $reason = null): PromiseInterface { return $this->canWriteDiscordRoles() ? $member->addRole($role, $reason) : resolve($member); }
    public function removeDiscordRole(Member $member, mixed $role, ?string $reason = null): PromiseInterface { return $this->canWriteDiscordRoles() ? $member->removeRole($role, $reason) : resolve($member); }
    public function replaceDiscordRoles(Member $member, mixed $roles, ?string $reason = null): PromiseInterface { return $this->canWriteDiscordRoles() ? $member->setRoles($roles, $reason) : resolve($member); }
    public function removeRoles(Member $member, Collection|array|Role|string|int $roles, bool $patch = true): PromiseInterface { return $this->roleService()->removeRoles($member, $roles, $patch, $this->canWriteDiscordRoles()); }
    public function addRoles(Member $member, Collection|array|Role|string|int $roles, bool $patch = true): PromiseInterface { return $this->roleService()->addRoles($member, $roles, $patch, $this->canWriteDiscordRoles()); }
    public function setRoles(Member $member, Collection|array|Role|string|int $add_roles = [], Collection|array|Role|string|int $remove_roles = []): PromiseInterface { return $this->roleService()->setRoles($member, $add_roles, $remove_roles, $this->canWriteDiscordRoles()); }

    public function sendMessage(Channel|Thread|string $channel, MessageBuilder|string $content, string $file_name = 'message.txt', bool $prevent_mentions = false): PromiseInterface { return $this->messagingService()->sendMessage($channel, $content, $file_name, $prevent_mentions); }
    public function startForumThread(Channel|string $channel, string $title, string $message): PromiseInterface { return $this->messagingService()->startForumThread($channel, $title, $message); }
    public function reply(Message|Thread $message, string $content, string $file_name = 'message.txt', bool $prevent_mentions = false): PromiseInterface { return $this->messagingService()->reply($message, $content, $file_name, $prevent_mentions); }
    public function sendEmbed(Channel|Thread|string $channel, Embed $embed, string $content, bool $prevent_mentions = false): ?PromiseInterface { return $this->messagingService()->sendEmbed($channel, $embed, $content, $prevent_mentions); }
    public function createEmbed(?bool $footer = true, int $color = 0xE1452D): Embed { return $this->messagingService()->createEmbed($footer, $color); }
    public static function createBuilder(bool $prevent_mentions = false): MessageBuilder { return DiscordMessagingService::createBuilder($prevent_mentions); }
    public static function aggregatePlayServers(iterable $gameservers): array { return DiscordMessagingService::aggregatePlayServers($gameservers); }
    public function createServerstatusEmbed(): MessageBuilder { return $this->messagingService()->createServerstatusEmbed($this->enabled_gameservers, $this->civ14_enabled_gameservers ?? []); }
    public function createServerstatusCard(): MessageBuilder { return DiscordMessagingService::createServerstatusCard($this->enabled_gameservers, $this->civ14_enabled_gameservers ?? []); }

    public function OOCMessage(string $message, string $sender, string|int|null $server_key = null): bool { return Civ13LifecycleService::dispatchServerMessage($this->enabled_gameservers, 'OOCMessage', [$message, $sender], $server_key); }
    public function AdminMessage(string $message, string $sender, string|int|null $server_key = null): bool { return Civ13LifecycleService::dispatchServerMessage($this->enabled_gameservers, 'AdminMessage', [$message, $sender], $server_key); }
    public function DirectMessage(string $message, string $sender, string $recipient, string|int|null $server_key = null): bool { return Civ13LifecycleService::dispatchServerMessage($this->enabled_gameservers, 'DirectMessage', [$message, $sender, $recipient], $server_key); }

    public function checkRolePosition(string $role_id, Guild $guild): bool { return $this->roleService()->checkRolePosition($role_id, $guild); }
    public function comparePositionTo(Role $role, Role $role2): int { return DiscordRoleService::comparePositionTo($role, $role2); }
    public function getHighestRole(ExCollectionInterface $roles): ?Role { return DiscordRoleService::getHighestRole($roles); }
    public function hasRank(Member $member, array $allowed_ranks = ['Owner', 'Chief Technical Officer', 'Ambassador']): bool { return $this->roleService()->hasRank($member, $allowed_ranks, $this->role_ids); }
    public function getRole(string $input): ?Role { return $this->roleService()->getRole(self::sanitizeInput($input)); }

    public function VarSave(string $filename, array $assoc_array = []): bool { return $this->stateStore()->save($filename, $assoc_array, true); }
    public function VarLoad(string $filename = ''): ?array { return $this->stateStore()->load($filename); }
    public function stateStore(): JsonStateStore { return $this->stateStore ??= new JsonStateStore($this->filecache_path, $this->loop ?? null, $this->logger ?? null); }
    public function logIndex(): LogIndex { return $this->logIndex ??= new LogIndex($this->logger ?? null); }
    public function banIndex(): BanIndex { return $this->banIndex ??= new BanIndex($this->logger ?? null); }
    public function hasSeenCkey(string $ckey): bool { return $this->logIndex()->hasCkey($this->enabledServerBasedirs(), $ckey); }
    public function logNavigation(string $request): array { return LogFileNavigator::navigate($this->enabled_gameservers, $request); }
    public function FileNav(string $basedir, array $subdirs): array { return LogFileNavigator::walk($basedir, $subdirs); }

    public function getByondAge(string $ckey): string|false { return Civ13LifecycleService::getByondAge($this->ages, $this->stateStore(), $ckey); }
    public function checkByondAge(string $age): bool { return strtotime($age) <= strtotime($this->minimum_age); }
    public function listbans(Message $message, ?string $key = null): PromiseInterface { return Civ13LifecycleService::listbans($this->enabled_gameservers, $this->logger, $message, $key); }

    public function bancheckTimer(): TimerInterface|false
    {
        return $this->banCoordinator()->runBancheckTimer(
            $this->enabled_gameservers, $this->verifier ?? null, $this->role_ids, $this->channel_ids,
            $this->canWriteDiscordRoles(), $this->timers, fn () => $this->bancheckTimer(),
            fn (string $c, bool $b = false, bool $u = false): bool => $this->bancheck($c, $b, $u),
        );
    }

    public function bancheck(string $ckey, bool $bypass = false, bool $use_cache = false): bool { return $this->banCoordinator()->bancheck($ckey, $this->enabled_gameservers, $this->verifier ?? null, $this->role_ids, $this->canWriteDiscordRoles(), $bypass, $use_cache); }
    public function altbancheck(array $ckeys, ?string $exclude = null): bool { return array_reduce($ckeys, fn ($carry, $key) => $carry || ($key !== $exclude && $this->bancheck($key)), false); }
    public function permabancheck(string $ckey, bool $bypass = false): bool { return $this->banCoordinator()->permabancheck($ckey, $this->enabled_gameservers, $this->verifier ?? null, $this->role_ids, $this->canWriteDiscordRoles(), $bypass); }

    public function paroleCkey(string $ckey, string $admin, bool $state = true): array { return Civ13LifecycleService::setSavedFlag($this->paroled, $ckey, $admin, $state, fn (string $f, array $d) => $this->VarSave($f, $d), 'paroled.json'); }

    public function __panicBan(string $ckey): void { $this->banCoordinator()->panicBan($ckey, $this->enabled_gameservers, $this->panic_bans, $this->stateStore(), fn (string $c, bool $b): bool => $this->bancheck($c, $b)); }
    public function __panicUnban(string $ckey): void { $this->banCoordinator()->panicUnban($ckey, $this->enabled_gameservers, $this->panic_bans, $this->stateStore()); }

    public function ban(array $array, ?string $admin = null, string|int|null $server = null, bool $permanent = false): string
    {
        return $this->banCoordinator()->ban($array, $this->enabled_gameservers, $this->verifier ?? null, $this->role_ids, $this->canWriteDiscordRoles(), fn (string $id): ?string => $this->banAccount($id), $admin, $server, $permanent);
    }

    public function banAccount(string $discordId): ?string
    {
        if (! isset($this->verifier)) {
            return null;
        }
        $ckey = $this->verifier->get('discord', $discordId)['ss13'] ?? null;

        return is_string($ckey) && $ckey !== '' ? $ckey : (DiscordEntry::validId($discordId) ? "d:$discordId" : null);
    }

    public function discordEntry(): DiscordEntry { return $this->discordEntry ??= DiscordEntry::forBot($this); }
    public function unban(string $ckey, ?string $admin = null, string|array|null $gameserver = null): PromiseInterface { return $this->banCoordinator()->unban($ckey, $this->enabled_gameservers, $admin, $gameserver); }

    public function getIpData(string $ip): array { return Civ13LifecycleService::getIpData($this, $ip); }

    public function getIpDataAsync(string $ip): PromiseInterface { return ($this->ipLookup ??= new IpLookupService($this->browser, $this->stateStore(), self::IP_DATA_TTL))->resolveAsync($ip, $this->ip_data); }

    public function ckeyinfo(string $ckey, int $max_iterations = 10): array
    {
        $index = $this->usesCustomLogCollections()
            ? LogIndex::indexFromIterables($this->playerlogsToCollection(), $this->bansToCollection())
            : $this->logIndex()->getMergedIndex($this->enabledServerBasedirs());

        return $this->ckeyGraphResolver()->resolve($ckey, $index, $this->verifier ?? null, fn (string $c): bool => $this->bancheck($c), $max_iterations);
    }

    public static function isCkeyinfoIp(?string $ip): bool { return LogIndex::isCkeyinfoIp($ip); }

    public static function updateCkeyinfoVariables(\Traversable $logs, array &$ckeys, array &$ips, array &$cids, array &$dates, array &$found_ckeys, array &$found_ips, array &$found_cids, array &$found_dates, bool $update_found_ckeys = true, int $i = 0, bool $found = false): void
    {
        CkeyGraphResolver::updateVariables($logs, $ckeys, $ips, $cids, $dates, $found_ckeys, $found_ips, $found_cids, $found_dates, $update_found_ckeys, $i, $found);
    }

    public function ckeyinfoEmbed(string $ckey, ?array $ckeyinfo = null): Embed
    {
        return CkeyInfoFormatter::populateEmbed($this->createEmbed(), $ckey, $ckeyinfo ?? $this->ckeyinfo($ckey), $this->verifier ?? null, $this->ages, $this->permitted, fn (string $ip): array => $this->getIpData($ip));
    }

    public function permitCkey(string $ckey, bool $allow = true): array { return Civ13LifecycleService::setSavedFlag($this->permitted, $ckey, true, $allow, fn (string $f, array $d) => $this->VarSave($f, $d), 'permitted.json'); }
    public function softban(string $id, bool $ban = true): array { return Civ13LifecycleService::setSavedFlag($this->softbanned, $id, true, $ban, fn (string $f, array $d) => $this->VarSave($f, $d), 'softbanned.json'); }

    public function bansToCollection($log_collection = new Collection([], 'increment'), int $increment = 0): CollectionInterface { return $this->logIndex()->bansToCollection($this->enabledServerBasedirs(), $log_collection, $increment); }
    public function playerlogsToCollection(&$log_collection = new Collection([], 'increment'), int &$increment = 0): CollectionInterface { return $this->logIndex()->playerlogsToCollection($this->enabledServerBasedirs(), $log_collection, $increment); }

    public function banArrayToAssoc(array $item): ?array
    {
        return count($item) === 11
            ? ['type' => $item[0], 'job' => $item[1], 'uid' => $item[2], 'reason' => $item[3], 'admin' => $item[4], 'date' => $item[5], 'timestamp' => $item[6], 'expires' => $item[7], 'ckey' => $item[8], 'cid' => $item[9], 'ip' => $item[10]]
            : null;
    }

    public function banArrayToObj(array $ban): ?Ban { return count($ban) === 11 ? new Ban(implode(';', $ban)) : null; }

    public function playerlogArrayToAssoc(array $item): ?array
    {
        return count($item) === 5 ? ['ckey' => $item[0], 'ip' => $item[1], 'cid' => $item[2], 'uid' => $item[3], 'date' => $item[4]] : null;
    }

    public function getCkeyLogCollections(string $ckey): ?array
    {
        $index = $this->usesCustomLogCollections()
            ? LogIndex::indexFromIterables($this->playerlogsToCollection(), $this->bansToCollection())
            : $this->logIndex()->getMergedIndex($this->enabledServerBasedirs());

        return $this->ckeyGraphResolver()->initialCollections($ckey, $index);
    }

    public function statusChannelUpdate(string $channel, bool $status): ?PromiseInterface { return $this->messagingService()->statusChannelUpdate($this->channel_ids['webserver-status'] ?? null, $status); }

    /** @deprecated Use GameServer properties and functions instead. */
    public function serverinfoFetchAsync(): PromiseInterface { return Civ13LifecycleService::serverinfoFetchAsync($this); }
    /** @deprecated Use serverinfoFetchAsync() or GameServer properties and functions instead. */
    public function serverinfoFetch(): array { return Civ13LifecycleService::serverinfoFetch($this); }

    public function whitelistUpdate(?array $required_roles = ['Verified']): PromiseInterface { return \React\Promise\all(array_map(static fn ($gs) => $gs->whitelistUpdate($required_roles), $this->enabled_gameservers)); }
    public function factionlistUpdate(?array $required_roles = null): PromiseInterface { return \React\Promise\all(array_map(static fn ($gs) => $gs->factionlistUpdate($required_roles), $this->enabled_gameservers)); }
    public function adminlistUpdate(?array $required_roles = null): PromiseInterface { return \React\Promise\all(array_map(static fn ($gs) => $gs->adminlistUpdate($required_roles), $this->enabled_gameservers)); }

    public function __destruct()
    {
        $this->stateStore?->flushAll();
        $this->stopOptionalSyncs();
        foreach ($this->timers as $timer) {
            $this->loop->cancelTimer($timer);
        }
    }

    public function __toString(): string { return self::class; }
    private static function containerTextLength(object $component): int { return ComponentTextHelper::textLength($component); }

    /** @return list<string> */
    private function enabledServerBasedirs(): array { return Civ13LifecycleService::enabledServerBasedirs($this->enabled_gameservers); }

    private function usesCustomLogCollections(): bool
    {
        return static::class !== self::class && (
            (new \ReflectionMethod($this, 'playerlogsToCollection'))->getDeclaringClass()->getName() !== self::class
            || (new \ReflectionMethod($this, 'bansToCollection'))->getDeclaringClass()->getName() !== self::class
        );
    }

    private function ckeyGraphResolver(): CkeyGraphResolver { return $this->ckeyGraph ??= new CkeyGraphResolver($this->logIndex()); }
    private function roleService(): DiscordRoleService { return $this->roleService ??= new DiscordRoleService($this->discord ?? null, $this->logger ?? null, $this->civ13_guild_id, $this->role_ids, $this->unsetRoleKeys, self::faction_teams); }

    private function messagingService(): DiscordMessagingService
    {
        return $this->messagingService ??= new DiscordMessagingService(
            $this->discord ?? null, $this->logger ?? null, $this->then ?? new PromiseMiddleware(null, null),
            $this->onFulfilledDefault ?? static fn ($r) => $r, $this->onRejectedDefault ?? static function (): void {}, $this->embed_footer,
            fn (?bool $footer = true, int $color = 0xE1452D): Embed => $this->createEmbed($footer, $color),
        );
    }

    private function banCoordinator(): BanCoordinator
    {
        return $this->banCoordinator ??= new BanCoordinator(
            $this->discord ?? null, $this->logger ?? null, $this->loop ?? null, $this->roleService(), $this->messagingService(),
            $this->onRejectedDefault ?? static function (): void {}, $this->civ13_guild_id, $this->discord_formatted,
        );
    }

    private function stopOptionalSyncs(): void { Civ13LifecycleService::stopSyncs($this->logger ?? null, $this->adminFileSync, $this->accessFileSync, $this->calendarSync); }
}
