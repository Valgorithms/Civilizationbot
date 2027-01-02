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

use Civ13\Exceptions\InvalidConfigException;
use Civ13\Lifecycle\BanService;
use Civ13\Lifecycle\RoundTracker;
use Civ13\Lifecycle\ServerControlService;
use Civ13\Lifecycle\ServerStatusService;
use Civ13\Lifecycle\StatusCardBuilder;
use Civ13\Player\BanIndex;
use Civ13\Player\LogIndex;
use Civ13\Relay\ChatRelayService;
use Civ13\Relay\RoleListSyncService;
use Discord\Builders\Components\Container;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Helpers\CollectionInterface;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message;
use Discord\Parts\Embed\Embed;
use Discord\Parts\Guild\Role;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\Thread\Thread;
use Monolog\Logger;
use Psr\Log\NullLogger;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;

class GameServer
{
    public const ADMIN_PERMISSIONS = [
        'Owner' => ['Host', '65535'],
        'Chief Technical Officer' => ['Chief Technical Officer', '65535'],
        'Host' => ['Host', '65535'],
        'Head Admin' => ['Head Admin', '16382'],
        'Ambassador' => ['Ambassador', '16382'],
        'Admin' => ['Admin', '16254'],
    ];
    public const GOD_PERMISSION = ['God' => ['God', '0']];
    public const NOT_RUNNING = 'Not running';
    public const SERVER_FIELDS = 10;

    public static function adminPermissions(array $roleIds): array { return RoleListSyncService::adminPermissions($roleIds); }

    public Discord $discord;
    public Logger $logger;
    public LoopInterface $loop;
    public bool $ready = false;

    private ?NativeLifecycle $nativeLifecycle = null;
    public ?\Civ13\Local\LauncherManagement $launcherManagement = null;
    private bool $launcherManagementRequired = false;
    private \Civ13\Local\GaiaHostControl|\Civ13\Local\ShardRegionControl|null $gaiaHost = null;
    public ?\Civ13\Local\GroupDeployControl $deploy = null;
    public ?string $deployUnavailable = null;
    private ?string $hostUnavailable = null;
    private string $shardKillAction = 'stop';
    public string $shardOf = '';
    private ?\Civ13\Local\SystemdUnitControl $systemdUnit = null;
    private ?string $systemdUnavailable = null;

    private string $serverdata = '';
    private string $discord2unban = '';
    private string $discord2ban = '';
    private string $admins = '';
    private string $whitelist = '';
    private string $factionlist = '';
    private string $ranking_path = '';

    public readonly string $basedir;
    public readonly string $key;
    public readonly string $name;
    public readonly string $ip;
    public readonly string $port;
    public readonly string $host;

    public bool $supported = false, $enabled = false, $legacy = true, $moderate = true, $panic_bunker = false, $log_attacks = true, $legacy_relay = false;

    public string $discussion = '', $playercount = '', $ooc = '', $lobby = '', $asay = '', $ic = '', $transit = '', $adminlog = '', $debug = '', $garbage = '', $runtime = '', $attack = '';
    public string $fortress_chronicle = '';

    public ?Role $role = null;
    public string $roleName = '', $roleId = '';

    /** @var TimerInterface[] */
    public array $timers = [], $serverinfo = [], $players = [], $seen_players = [], $rounds = [];
    public string $current_round = '', $engine = 'byond', $bancheck_cache = '';
    private ?string $last_round_card_hash = null, $regionGroupStamp = null;
    private bool $logListenerRegistered = false, $keptDown = false, $frontKeptDown = false, $alternateAwake = false;
    public ?string $current_round_message_id = null;

    private ?ServerHeartbeat $heartbeat = null;
    public ?ServerPlayLink $playLink = null;
    private ?RegionRoster $roster = null;
    /** @var array<string, ServerHeartbeat> */
    private array $shardHeartbeats = [], $otherHeartbeats = [];
    private array $worlds = [], $towns = [], $shardNames = [], $groupShards = [], $shardStatus = [], $keptDownShards = [], $otherRegions = [], $servers = [], $followingDirectories = [], $alternateBanDirectories = [];
    private string $regionName = '', $regionGroupFile = '', $mainlandDirectory = '', $ownGroupFile = '', $ownRegionId = '', $alternateGroupFile = '', $alternateName = '', $following = '', $heartbeatPath = '', $game = 'civ13', $ipcGroupFile = '';

    private ?ServerStatusService $statusService = null;
    private ?StatusCardBuilder $cardBuilder = null;
    private ?ServerControlService $controlService = null;
    private ?RoundTracker $roundTracker = null;
    private ?BanService $banService = null;
    private ?ChatRelayService $chatRelay = null;
    private ?RoleListSyncService $roleListSync = null;
    private ?BanIndex $fallbackBanIndex = null;
    private ?LogIndex $fallbackLogIndex = null;

    /**
     * @param Civ13                $civ13   The bot instance (held by reference).
     * @param array<string, mixed> $options Server config (held by reference).
     */
    public function __construct(public Civ13 &$civ13, array &$options)
    {
        $this->discord = &$civ13->discord;
        $this->logger = &$civ13->logger;
        $this->loop = $civ13->loop;
        $this->resolveOptions($options);
        $this->engine = $options['engine'] ?? 'byond';
        if ($this->engine !== 'byond') {
            throw new \InvalidArgumentException('Unknown server engine');
        }

        $this->basedir = $options['basedir'];
        $this->key = $options['key'];
        $this->name = $options['name'];
        $this->roleId = is_string($options['role_id'] ?? null) ? $options['role_id'] : '';
        $this->roleName = is_string($options['role_name'] ?? null) && $options['role_name'] !== '' ? $options['role_name'] : $this->name;
        $this->ip = $options['ip'];
        $this->port = $options['port'];
        $this->host = $options['host'];
        try {
            $this->playLink = ServerPlayLink::fromConfig($options['play'] ?? null, $this->key, $this->engine);
        } catch (\InvalidArgumentException $error) {
            $this->logger->warning("GameServer {$this->key} Play link disabled: " . $error->getMessage());
        }
        $this->supported = $options['supported'] ?? false;
        if (($options['enabled'] ?? false) && $this->basedir && ! is_dir($this->basedir)) {
            $this->logger->error("GameServer {$this->key} has an invalid basedir: {$this->basedir}, disabling server.");
            $this->enabled = false;
        } else {
            $this->enabled = $options['enabled'] ?? false;
        }

        $adapters = ServerControlService::buildAdapters($options, $this->key, $civ13->gitdir ?? '', $this->loop, $this->logger);
        foreach ($adapters as $prop => $val) {
            $this->{$prop} = $val;
        }
        if (is_string($options['shard_of'] ?? null) && $options['shard_of'] !== '' && $options['shard_of'] !== $options['key']) {
            $this->shardOf = $options['shard_of'];
        }

        $this->legacy = $options['legacy'] ?? true;
        $this->moderate = $options['moderate'] ?? true;
        $this->panic_bunker = $options['panic_bunker'] ?? false;
        $this->log_attacks = $options['log_attacks'] ?? true;
        $this->legacy_relay = $options['legacy_relay'] ?? false;
        $this->discussion = $options['discussion'] ?? '';
        $this->fortress_chronicle = is_string($options['fortress_chronicle'] ?? null) ? $options['fortress_chronicle'] : '';
        foreach (['playercount', 'ooc', 'lobby', 'asay', 'ic', 'transit', 'adminlog', 'debug', 'garbage', 'runtime', 'attack'] as $ch) {
            $this->{$ch} = $options[$ch] ?? '';
        }

        if ($this->enabled) {
            $this->roundTracker()->loadInitial($this->rounds, $this->current_round);
        }
        $this->serverdata = $this->basedir . Civ13::serverdata;
        foreach (is_array($options['shards'] ?? null) ? $options['shards'] : [] as $shard) {
            if (is_string($shard) && $shard !== '') {
                $this->shardHeartbeats[rtrim($shard, '/\\')] = new ServerHeartbeat(rtrim($shard, '/\\') . Civ13::serverdata);
            }
        }
        if (is_string($options['region_group'] ?? null) && $options['region_group'] !== '') {
            $this->regionGroupFile = $options['region_group'];
        }
        $this->ownGroupFile = is_string($options['shard_group']['config'] ?? null) ? $options['shard_group']['config'] : '';
        $this->ownRegionId = is_string($options['shard_group']['region'] ?? null) ? $options['shard_group']['region'] : '';
        if (is_string($options['alternate_group']['config'] ?? null) && $options['alternate_group']['config'] !== '') {
            $this->alternateGroupFile = $options['alternate_group']['config'];
            $this->alternateName = is_string($options['alternate_group']['name'] ?? null) && $options['alternate_group']['name'] !== '' ? $options['alternate_group']['name'] : 'The other game';
        }
        if (is_string($options['game'] ?? null) && $options['game'] !== '') {
            $this->game = $options['game'];
        }
        if (is_string($options['ipc_group'] ?? null) && $options['ipc_group'] !== '') {
            $this->ipcGroupFile = $options['ipc_group'];
        }

        $this->loadRegionGroup();
        $this->discord2unban = $this->basedir . Civ13::discord2unban;
        $this->discord2ban = $this->basedir . Civ13::discord2ban;
        $this->admins = $options['admin_file'] ?? $this->basedir . Civ13::admins;
        $this->whitelist = $this->basedir . Civ13::whitelist;
        $this->factionlist = $this->basedir . Civ13::factionlist;
        $this->ranking_path = $this->basedir . Civ13::ranking_path;
        $this->afterConstruct();
    }

    protected function afterConstruct(): void
    {
        $this->setup();
        if (! $this->enabled) {
            return;
        }
        $this->civ13->deferUntilReady(
            function (): void {
                $this->logger->info("Getting player count for GameServer {$this->name}");
                $this->__updateDiscordVariables();
                $this->localServerPlayerCount();
                $this->heartbeatTimer();
                if ($this->playercount !== '') {
                    $this->playercountTimer();
                }
                $this->serverinfoTimer();
                $this->relayTimer();
                if ($this->playercount !== '') {
                    $this->registerLogButtonListener();
                    $this->currentRoundEmbedTimer();
                }
            },
            __METHOD__ . " ({$this->key})"
        );
    }

    private function setup(): void
    {
        if ($this->ready) {
            return;
        }
        if (count($this->civ13->gameservers) > 5) {
            $this->logger->warning('Configuring more than 5 gameservers are not supported and you will likely experience issues.');
        }
        $this->civ13->gameservers[$this->key] = &$this;
        if ($this->enabled) {
            $this->civ13->enabled_gameservers[$this->key] = &$this;
        }
        $this->logger->info('Added ' . ($this->enabled ? 'enabled' : 'disabled') . " game server: {$this->name} ({$this->key})");
        $this->ready = true;
    }

    private function __updateDiscordVariables(): void
    {
        if ($guild = $this->civ13->discord->guilds->get('id', $this->civ13->civ13_guild_id)) {
            if (! $this->role = (($this->roleId !== '' ? $guild->roles->get('id', $this->roleId) : null) ?? $guild->roles->get('name', $this->roleName))) {
                $this->logger->error("Role not found for GameServer {$this->key} (" . ($this->roleId !== '' ? "role id {$this->roleId} or " : '') . "role name {$this->roleName}).");
            }
        }
    }

    private function resolveOptions(array $options): void
    {
        foreach (['basedir', 'key', 'name', 'ip', 'port', 'host'] as $property) {
            if (! isset($options[$property])) {
                throw new \RuntimeException("GameServer missing required property: $property");
            }
        }
        if (array_key_exists('admin_file', $options) && ! PortableProfile::absoluteAdminFile($options['admin_file'])) {
            throw new InvalidConfigException('admin_file must be an explicit absolute filesystem path');
        }
        foreach (['discussion', 'playercount', 'ooc', 'lobby', 'asay', 'ic', 'transit', 'adminlog', 'debug', 'garbage', 'runtime', 'attack'] as $property) {
            if (! isset($options[$property])) {
                trigger_error("GameServer missing optional property: $property", E_USER_WARNING);
            }
        }
    }

    public function localServerPlayerCount(array $players = []): int
    {
        $s = $this->statusState();

        return $this->statusService()->localServerPlayerCount($s);
    }

    public function refreshLocalServerStatus(): array
    {
        $s = $this->statusState();

        return $this->statusService()->refreshLocalServerStatus($s);
    }

    private function loadRegionGroup(): void
    {
        $s = $this->statusState();
        $this->statusService()->loadRegionGroup($s);
    }

    public function heartbeatTimer(): TimerInterface { return $this->statusService()->heartbeatTimer($this->timers, fn () => $this->refreshLocalServerStatus()); }
    public function gameChatFileRelay(string $file_path, string $channel_id, ?bool $ooc = true, ?bool $moderate = null): bool { return $this->chatRelay()->gameChatFileRelay($file_path, $channel_id); }
    public function gameChatWebhookRelay(string $message, string $channel_id, ?string $ckey = null, ?bool $ooc = true, ?bool $moderate = true): PromiseInterface { return $this->chatRelay()->gameChatWebhookRelay($message, $channel_id, $ckey, $ooc, $moderate); }
    private function __gameChatRelay(Channel|Thread|string $channel, array $array, ?bool $ooc = true, ?bool $moderate = true): PromiseInterface { return $this->chatRelay()->relayWithIdentity($channel, $array, $ooc, $moderate); }
    public function relayTimer(): ?TimerInterface { return $this->chatRelay()->relayTimer($this->civ13->civ13_guild_id ?? '', $this->ooc ?? '', $this->asay ?? '', $this->timers); }
    public function serverinfoPlayers(): array { return $this->statusService()->serverinfoPlayers($this->serverinfo, $this->players, $this->rounds, $this->current_round); }
    public function currentRoundEmbedTimer(): TimerInterface { return $this->cardBuilder()->currentRoundEmbedTimer($this->timers, fn () => $this->updateCurrentRoundEmbedMessageBuilder()); }

    public function serverinfoTimer(): TimerInterface
    {
        return $this->statusService()->serverinfoTimer(
            $this->timers,
            $this->discord ?? null,
            fn (): int => $this->localServerPlayerCount(),
            fn (): array => $this->players,
            fn (string $ckey) => $this->civ13->moderator->scrutinizeCkey($ckey),
        );
    }

    public function updateCurrentRoundEmbedMessageBuilder(?MessageBuilder $builder = null): PromiseInterface
    {
        $s = $this->statusState();

        return $this->cardBuilder()->updateCurrentRoundEmbedMessageBuilder(
            $s, $this->playLink, $this->current_round, $this->rounds,
            $this->civ13->civ13_guild_id, $this->playercount, $this->shardOf,
            $this->last_round_card_hash, $this->current_round_message_id,
            fn (): ?string => $this->getRoundMessageId(), $this->getRoundMessageIdFileName(),
        );
    }

    public function createCurrentRoundEmbedMessageBuilder(?array $status = null): ?MessageBuilder
    {
        $s = $this->statusState();

        return $this->cardBuilder()->createCurrentRoundEmbedMessageBuilder($s, $this->playLink, $this->current_round, $this->rounds, $status);
    }

    public function createStatusCard(?array $status = null, ?array $round = null, ?string $display = null, bool $includeLogButton = false): Container
    {
        $s = $this->statusState();

        return $this->cardBuilder()->createStatusCard($s, $this->playLink, $this->current_round, $status, $round, $display, $includeLogButton);
    }

    public function generateServerstatusCard(): Container
    {
        $s = $this->statusState();

        return $this->cardBuilder()->generateServerstatusCard($s, $this->playLink, $this->current_round);
    }

    public function toStatusCard(): Container { return $this->cardBuilder()->toStatusCard($this->players, $this->playLink); }
    public function addPlayButton(MessageBuilder $builder): MessageBuilder { return $this->cardBuilder()->addPlayButton($builder, $this->playLink); }
    public function registerLogButtonListener(): void { $this->cardBuilder()->registerLogButtonListener($this->logListenerRegistered, $this->playercount ?? '', $this->civ13->role_ids ?? []); }
    protected function interaction_log_handler(Interaction $interaction): PromiseInterface { return $this->cardBuilder()->interactionLogHandler($interaction, $this->civ13->role_ids ?? []); }
    public function playercountTimer(): TimerInterface { return $this->statusService()->playercountTimer($this->timers, fn () => $this->playercountChannelUpdate()); }

    public function playercountChannelUpdate(): PromiseInterface
    {
        $s = $this->statusState();

        return $this->statusService()->playercountChannelUpdate($s, $this->discord ?? null, $this->playercount ?? '', $this->shardOf);
    }

    public function OOCMessage(string $message, string $sender, ?array &$seen = null): bool { return $this->chatRelay()->oocMessage($message, $sender, $seen); }
    private function ownWorldOOC(string $message, string $sender): bool
    {
        $this->loadRegionGroup();

        return $this->chatRelay()->ownWorldOOC($message, $sender, $this->following === '' && $this->ipcGroupFile === '');
    }

    public function LobbyMessage(string $message, string $sender): bool { return $this->chatRelay()->lobbyMessage($message, $sender); }
    public function TeamMessage(string $ckey, string $team, string $message): bool { return $this->chatRelay()->teamMessage($ckey, $team, $message); }
    public function TeamNotice(string $ckey, string $team, string $message): bool { return $this->chatRelay()->teamNotice($ckey, $team, $message); }
    public function AdminMessage(string $message, string $sender, ?array &$seen = null): PromiseInterface|bool { return $this->chatRelay()->adminMessage($message, $sender, $seen); }
    public function DirectMessage(string $message, string $sender, string $recipient): bool { return $this->chatRelay()->directMessage($message, $sender, $recipient); }
    public function TicketClose(string $closer, string $ckey, string $how, string $id): bool { return $this->chatRelay()->ticketClose($closer, $ckey, $how, $id); }
    public function game(): string { return $this->game; }

    /** @return list<string> */
    public function chatDirectories(): array { $s = $this->statusState(); return $this->statusService()->chatDirectories($s); }
    /** @return list<string> */
    public function extraBanDirectories(): array { $s = $this->statusState(); return $this->statusService()->extraBanDirectories($s); }

    public function Host(?Message $message = null): PromiseInterface
    {
        $this->ensureNativeLifecycleIfWindows();
        if (! $this->launcherManagementRequired && $this->launcherManagement === null && $this->hostUnavailable === null
            && $this->gaiaHost === null && PHP_OS_FAMILY !== 'Windows' && ! getenv('CIVILIZATIONBOT_PROFILE')
            && ($this->systemdUnit !== null || $this->systemdUnavailable !== null)) {
            return $this->systemdRequest('start', $message);
        }
        $localTimers = [];
        $timers = &$localTimers;
        if (isset($this->civ13)) {
            $timers = &$this->civ13->timers;
        }

        return $this->controlService()->host($this->controlState(), $timers, $message);
    }

    public function Kill(?Message $message = null, bool $notify = true): PromiseInterface
    {
        $this->ensureNativeLifecycleIfWindows();
        if (! $this->launcherManagementRequired && $this->launcherManagement === null && $this->hostUnavailable === null
            && $this->gaiaHost === null && PHP_OS_FAMILY !== 'Windows' && ! getenv('CIVILIZATIONBOT_PROFILE')
            && ($this->systemdUnit !== null || $this->systemdUnavailable !== null)) {
            if ($notify) {
                $this->ownWorldOOC("Server is shutting down. To get notified when we go live again, please join us on Discord at " . ($this->civ13->discord_formatted ?? ''), $this->discord->username ?? 'Server');
            }

            return $this->systemdRequest('stop', $message);
        }

        return $this->controlService()->kill($this->controlState(), $message, $notify);
    }

    public function Restart(?Message $message = null, bool $notify = true): PromiseInterface
    {
        $this->ensureNativeLifecycleIfWindows();
        if (! $this->launcherManagementRequired && $this->launcherManagement === null && $this->hostUnavailable === null
            && $this->gaiaHost === null && PHP_OS_FAMILY !== 'Windows' && ! getenv('CIVILIZATIONBOT_PROFILE')
            && ($this->systemdUnit !== null || $this->systemdUnavailable !== null)) {
            if ($notify) {
                $this->ownWorldOOC("Server is now restarting. To share your feedback or experiences for this round, please join us on Discord at " . ($this->civ13->discord_formatted ?? ''), $this->discord->username ?? 'Server');
            }

            return $this->systemdRequest('restart', $message);
        }
        $localTimers = [];
        $timers = &$localTimers;
        if (isset($this->civ13)) {
            $timers = &$this->civ13->timers;
        }

        return $this->controlService()->restart($this->controlState(), $timers, $message, $notify);
    }

    private function ensureNativeLifecycleIfWindows(): void
    {
        if (! $this->launcherManagementRequired && $this->launcherManagement === null && $this->hostUnavailable === null
            && $this->gaiaHost === null && (PHP_OS_FAMILY === 'Windows' || getenv('CIVILIZATIONBOT_PROFILE'))
            && $this->nativeLifecycle === null) {
            throw new \RuntimeException('Native lifecycle controls are unavailable on Windows');
        }
    }

    private function systemdRequest(string $action, ?Message $message): PromiseInterface
    {
        if ($this->systemdUnit === null) {
            return reject(new \RuntimeException('systemd control unavailable: ' . $this->systemdUnavailable));
        }

        return $this->controlService()->systemdRequest($this->systemdUnit, $this->systemdUnavailable, $action, $message);
    }

    public function Update(?Message $message = null): PromiseInterface { return $this->controlService()->update($this->controlState(), $message); }
    public function HostStatus(): PromiseInterface { return $this->controlService()->hostStatus($this->controlState()); }
    public function MapSwap(string $mapto, string $admin): PromiseInterface { return $this->controlService()->mapSwap($mapto, $admin); }

    public function regionGroupFile(): string { return $this->regionGroupFile; }
    public function shardGroupFile(): string { return $this->ownGroupFile; }
    public function ipcGroupFile(): string { return $this->ipcGroupFile; }
    public function alternateGroupFile(): string { return $this->alternateGroupFile; }
    public function hasGaiaHost(): bool { return $this->gaiaHost !== null; }
    public function hasSystemdUnit(): bool { return $this->systemdUnit !== null; }

    public function cleanupLogs(): bool { return $this->banService()->cleanupLogs(); }
    public function __cleanupLog(string $path): bool { return $this->banService()->cleanupLogFile($path); }
    public function bancheck(string $ckey, bool $bypass = false, bool $use_cache = false): bool { return $this->legacy ? $this->legacyBancheck($ckey, $use_cache) : $this->sqlBancheck($ckey); }

    public function permabancheck(string $id, bool $bypass = false): bool
    {
        if (! $id = Civ13::sanitizeInput($id)) {
            return false;
        }

        return $this->legacy ? $this->legacyPermabancheck($id) : $this->sqlPermabancheck($id);
    }

    public function legacyPermabancheck(string $ckey): bool { return $this->banService()->legacyPermabancheck($ckey); }
    public function sqlPermabancheck(string $ckey): bool { return false; }
    public function legacyBancheck(string $ckey, bool $use_cache = false): bool { return $this->banService()->legacyBancheck($ckey, $use_cache); }
    public function updateBanCache(): ?string { return $this->banService()->updateBanCache($this->bancheck_cache); }
    public function sqlBancheck(string $ckey): bool { return false; }
    public function banlog_update(int|string|null $ckey = null, ?string $playerlog = ''): PromiseInterface { return $this->banService()->banlogUpdate($ckey, $playerlog); }
    public function listbans(): string|false { return $this->banService()->listbans(); }
    public function merge_banlist(array $banlists): array { return ($banlist = $this->listbans()) ? array_merge($banlists, [$this->name => $banlist]) : $banlists; }

    public function panicCheck(string $ckey): void
    {
        $this->banService()->panicCheck(
            $ckey, $this->panic_bunker ?? false, $this->civ13->verifier ?? null, $this->players,
            $this->civ13->role_ids ?? [], $this->civ13->channel_ids['staff_bot'] ?? null, fn (array $arr): string => $this->ban($arr),
        );
    }

    private function __panicCheck(string $ckey): string|false
    {
        return $this->banService()->evaluatePanicCheck(
            $ckey, $this->panic_bunker ?? false, $this->civ13->verifier ?? null, $this->players,
            $this->civ13->role_ids ?? [], fn (array $arr): string => $this->ban($arr),
        );
    }

    public function ban(array $array, ?string $admin = null, bool $permanent = false): string
    {
        return $this->banService()->ban($this->legacy ?? true, $array, $this->civ13->verifier ?? null, $this->civ13->role_ids ?? [], $this->timers, $admin, $permanent);
    }

    public function unban(string $ckey, ?string $admin = null): PromiseInterface
    {
        return $this->banService()->unban($this->legacy ?? true, $ckey, $this->civ13->verifier ?? null, $this->civ13->role_ids ?? [], $this->bancheck_cache, $admin);
    }

    private function legacyUnban(string $ckey, ?string $admin = null): PromiseInterface { return $this->banService()->legacyUnban($ckey, $admin); }

    public function getRoundMessageId(): ?string { return $this->roundTracker()->getRoundMessageId($this->current_round_message_id); }
    public function getRoundMessageIdFileName(): string { return $this->roundTracker()->getRoundMessageIdFileName(); }
    public function getRoundsCollection(): CollectionInterface { return $this->roundTracker()->getRoundsCollection($this->rounds); }
    public function logNewRound(string $game_id, string $time): void { $this->roundTracker()->logNewRound($this->rounds, $this->current_round, $game_id, $time); }
    public function logPlayerLogin(string $ckey, string $time, string $ip = '', string $cid = ''): PromiseInterface { return $this->roundTracker()->logPlayerLogin($this->enabled ?? false, $this->players, $this->rounds, $this->current_round, $ckey, $time, $ip, $cid); }
    public function logPlayerLogout(string $ckey, string $time): PromiseInterface { return $this->roundTracker()->logPlayerLogout($this->enabled ?? false, $this->players, $this->rounds, $this->current_round, $ckey, $time); }
    public function getRounds(?array $ckeys = [], ?array $rounds = null): array { return $this->roundTracker()->getRounds($this->rounds, $ckeys, $rounds); }
    public function getRound(string $game_id): array { return $this->roundTracker()->getRound($this->rounds, $game_id); }

    public function getRank(string $ckey): string { return $this->banService()->getRank($ckey); }
    public function getRanking(): PromiseInterface { return $this->banService()->getRanking(); }
    public function recalculateRanking(): PromiseInterface { return $this->banService()->recalculateRanking(); }
    public function sportsteam(): PromiseInterface { return $this->banService()->sportsteam(); }

    public function updateFilesFromMemberRoles(callable $callback, array $file_paths, array $required_roles): PromiseInterface
    {
        return $this->roleListSync()->updateFilesFromMemberRoles($this->civ13->verifier ?? null, $callback, $file_paths, $required_roles);
    }

    public function whitelistUpdate(?array $required_roles = ['Verified']): PromiseInterface
    {
        return $this->roleListSync()->whitelistUpdate(
            $this->enabled ?? false, fn (array $r): bool => $this->civ13->hasRequiredConfigRoles($r),
            $this->civ13->verifier ?? null, $this->whitelist, $this->civ13->role_ids ?? [],
            fn (callable $cb, array $p, array $r): PromiseInterface => $this->updateFilesFromMemberRoles($cb, $p, $r), $required_roles,
        );
    }

    public function factionlistUpdate(?array $required_roles = null): PromiseInterface
    {
        return $this->roleListSync()->factionlistUpdate(
            $this->enabled ?? false, fn (array $r): bool => $this->civ13->hasRequiredConfigRoles($r),
            $this->factionlist, $this->civ13->role_ids ?? [],
            fn (callable $cb, array $p, array $r): PromiseInterface => $this->updateFilesFromMemberRoles($cb, $p, $r), $required_roles,
        );
    }

    public function adminlistUpdate(?array $required_roles = null): PromiseInterface
    {
        return $this->roleListSync()->adminlistUpdate(
            $this->enabled ?? false, fn (array $r): bool => $this->civ13->hasRequiredConfigRoles($r),
            $this->admins, $this->civ13->role_ids ?? [],
            fn (callable $cb, array $p, array $r): PromiseInterface => $this->updateFilesFromMemberRoles($cb, $p, $r), $required_roles,
        );
    }

    public function listadmins(): string|false { return $this->roleListSync()->listadmins($this->admins); }
    public function parseRoundTime(string $time) { return ServerStatusService::parseRoundTime($time); }
    public function generateServerstatusEmbed(): ?Embed { $s = $this->statusState(); return $this->cardBuilder()->generateServerstatusEmbed($s); }
    public static function statusLabel(array $status): string { return ServerStatusService::statusLabel($status); }
    public static function serversSummary(array $servers): string { return ServerStatusService::serversSummary($servers); }
    public static function serverObservation(array $server): string { return ServerStatusService::serverObservation($server); }
    public static function serverFields(array $servers): array { return ServerStatusService::serverFields($servers); }
    public static function explodeServerdata(string $data): array { return ServerStatusService::explodeServerdata($data); }
    public function toEmbed(): Embed { return $this->cardBuilder()->toEmbed($this->players); }
    public function __toString(): string { return $this->key ?? ''; }

    /** @return array<string, mixed> */
    public function __toArray(): array
    {
        $array = get_object_vars($this);
        unset(
            $array['civ13'], $array['heartbeat'], $array['heartbeatPath'], $array['keptDown'],
            $array['frontKeptDown'], $array['keptDownShards'], $array['alternateAwake'],
            $array['following'], $array['shardHeartbeats'], $array['worlds'], $array['shardNames'],
            $array['groupShards'], $array['regionGroupStamp'], $array['roster'], $array['shardStatus'],
            $array['mainlandDirectory'], $array['statusService'], $array['cardBuilder'],
            $array['controlService'], $array['roundTracker'], $array['banService'],
            $array['chatRelay'], $array['roleListSync'], $array['fallbackBanIndex'], $array['fallbackLogIndex']
        );

        return $array;
    }

    public function __serialize(): array { return $this->__toArray(); }
    public function __debugInfo(): array { return $this->__toArray(); }

    public function __destruct()
    {
        if (! isset($this->loop)) {
            return;
        }
        foreach ($this->timers as $timer) {
            if ($timer instanceof TimerInterface) {
                $this->loop->cancelTimer($timer);
            }
        }
    }

    /** @return array<string, mixed> */
    private function statusState(): array
    {
        return [
            'enabled' => $this->enabled ?? false,
            'serverdata' => $this->serverdata ?? (($this->basedir ?? '') . Civ13::serverdata),
            'heartbeat' => &$this->heartbeat, 'shardHeartbeats' => &$this->shardHeartbeats,
            'otherHeartbeats' => &$this->otherHeartbeats, 'regionGroupFile' => &$this->regionGroupFile,
            'ownGroupFile' => &$this->ownGroupFile, 'ownRegionId' => &$this->ownRegionId,
            'alternateGroupFile' => &$this->alternateGroupFile, 'alternateName' => &$this->alternateName,
            'ipcGroupFile' => &$this->ipcGroupFile, 'heartbeatPath' => &$this->heartbeatPath,
            'regionGroupStamp' => &$this->regionGroupStamp, 'keptDown' => &$this->keptDown,
            'frontKeptDown' => &$this->frontKeptDown, 'keptDownShards' => &$this->keptDownShards,
            'alternateAwake' => &$this->alternateAwake, 'otherRegions' => &$this->otherRegions,
            'following' => &$this->following, 'followingDirectories' => &$this->followingDirectories,
            'alternateBanDirectories' => &$this->alternateBanDirectories, 'groupShards' => &$this->groupShards,
            'shardNames' => &$this->shardNames, 'regionName' => &$this->regionName,
            'mainlandDirectory' => &$this->mainlandDirectory, 'shardStatus' => &$this->shardStatus,
            'worlds' => &$this->worlds, 'servers' => &$this->servers, 'towns' => &$this->towns,
            'roster' => &$this->roster, 'players' => &$this->players,
        ];
    }

    /** @return array<string, mixed> */
    private function controlState(): array
    {
        return [
            'gaiaHost' => $this->gaiaHost, 'shardKillAction' => $this->shardKillAction,
            'hostUnavailable' => $this->hostUnavailable, 'launcherManagementRequired' => $this->launcherManagementRequired,
            'launcherManagement' => $this->launcherManagement, 'systemdUnit' => $this->systemdUnit,
            'systemdUnavailable' => $this->systemdUnavailable, 'nativeLifecycle' => $this->nativeLifecycle,
        ];
    }

    private function statusService(): ServerStatusService
    {
        return $this->statusService ??= new ServerStatusService(
            $this->key ?? '', $this->name ?? '', $this->ip ?? '', $this->basedir ?? '',
            $this->logger ?? new NullLogger(), $this->loop ?? null,
            fn (): ?string => $this->civ13->httpServiceManager->httpHandler->external_ip ?? null,
        );
    }

    private function cardBuilder(): StatusCardBuilder
    {
        return $this->cardBuilder ??= new StatusCardBuilder(
            $this->key ?? '', $this->name ?? '', $this->ip ?? '', $this->port ?? '', $this->basedir ?? '',
            $this->discord ?? null, $this->logger ?? new NullLogger(), $this->loop ?? null, $this->statusService(),
            fn (): ?string => $this->civ13->httpServiceManager->httpHandler->external_ip ?? null,
            fn (): Embed => $this->civ13->createEmbed(),
            fn (PromiseInterface $p, ?callable $f = null, ?callable $r = null): PromiseInterface => $this->civ13->then($p, $f, $r),
            fn (string $file, array $data): bool => $this->civ13->VarSave($file, $data),
            fn (string $ckey) => ($this->civ13->verifier ?? null)?->get('ss13', $ckey),
            fn (string $dir, array $tokens): array => $this->civ13->FileNav($dir, $tokens),
        );
    }

    private function controlService(): ServerControlService
    {
        return $this->controlService ??= new ServerControlService(
            $this->key ?? '', $this->name ?? '', $this->port ?? '', $this->basedir ?? '',
            $this->civ13->gitdir ?? '', $this->discussion ?? '', $this->civ13->discord_formatted ?? '',
            $this->discord ?? null, $this->logger ?? new NullLogger(), $this->loop ?? null,
            fn (string $msg, string $sender): bool => $this->ownWorldOOC($msg, $sender),
            fn (mixed $id): ?string => ($this->civ13->verifier ?? null)?->getVerifiedItem($id)['ss13'] ?? null,
            fn (): ?string => $this->civ13->role_ids['mapswap'] ?? null,
        );
    }

    private function roundTracker(): RoundTracker
    {
        return $this->roundTracker ??= new RoundTracker(
            $this->key ?? '', $this->discord ?? null, $this->logger ?? new NullLogger(),
            fn (string $file): ?array => $this->civ13->VarLoad($file),
            fn (string $file, array $data): bool => $this->civ13->VarSave($file, $data),
            fn (string $ckey): bool => isset($this->civ13->permitted[$ckey]),
            fn (string $ip): array => $this->civ13->getIpData($ip),
            fn (): ?string => $this->civ13->channel_ids['staff_bot'] ?? null,
            fn (string $ckey, string $duration): string => $this->civ13->ban(['ckey' => $ckey, 'duration' => $duration, 'reason' => 'You cannot use a VPN or VPS hosting provider to play. Please disable it before reconnecting.'], null, null, true),
            fn ($ch, string $msg): PromiseInterface => $this->civ13->sendMessage($ch, $msg),
            function (string $ckey): int {
                $count = (int) ($this->civ13->vpn_bans[$ckey] ?? 0) + 1;
                $this->civ13->vpn_bans[$ckey] = $count;
                $this->civ13->VarSave('vpn_bans.json', $this->civ13->vpn_bans);

                return $count;
            },
        );
    }

    private function banService(): BanService
    {
        $basedir = $this->basedir ?? '';
        $logger = $this->logger ?? new NullLogger();
        $banIndex = isset($this->civ13) && method_exists($this->civ13, 'banIndex') ? $this->civ13->banIndex() : ($this->fallbackBanIndex ??= new BanIndex($logger));
        $logIndex = isset($this->civ13) && method_exists($this->civ13, 'logIndex') ? $this->civ13->logIndex() : ($this->fallbackLogIndex ??= new LogIndex($logger));

        return $this->banService ??= new BanService(
            $this->name ?? '', $basedir,
            fn (): string => $this->discord2ban ?? ($basedir . Civ13::discord2ban),
            fn (): string => $this->discord2unban ?? ($basedir . Civ13::discord2unban),
            $this->ranking_path ?? ($basedir . Civ13::ranking_path), $this->serverdata ?? ($basedir . Civ13::serverdata),
            $this->civ13->civ13_guild_id ?? '', $this->civ13->discord_formatted ?? '',
            fn (): ?Discord => $this->discord ?? null, $logger,
            fn (): ?LoopInterface => $this->loop ?? null,
            $banIndex, $logIndex,
            fn (): array => $this->extraBanDirectories(),
            fn (array $dirs, string $file, array $fields): bool => $this->chatRelay()->appendToWorlds($dirs, $file, $fields),
            fn (string $id): ?string => $this->civ13->banAccount($id),
            fn (): bool => $this->civ13->canWriteDiscordRoles(),
            fn ($m, $r, ?string $why = null): PromiseInterface => $this->civ13->addDiscordRole($m, $r, $why),
            fn ($m, $r, ?string $why = null): PromiseInterface => $this->civ13->removeDiscordRole($m, $r, $why),
            fn ($m, $r, ?string $why = null): PromiseInterface => $this->civ13->replaceDiscordRoles($m, $r, $why),
            fn ($ch, string $msg): PromiseInterface => $this->civ13->sendMessage($ch, $msg),
            function (string $ckey, string $playerlog): void {
                foreach ($this->civ13->enabled_gameservers ?? [] as $gs) {
                    $gs->banlog_update($ckey, $playerlog);
                }
            },
            fn (): string => $this->civ13->enabled_gameservers['tdm']->basedir ?? '',
        );
    }

    private function chatRelay(): ChatRelayService
    {
        return $this->chatRelay ??= new ChatRelayService(
            $this->key ?? '', $this->basedir ?? '', $this->civ13->filecache_path ?? '',
            $this->discord ?? null, $this->logger ?? new NullLogger(), $this->loop ?? null,
            fn (): bool => $this->enabled ?? false,
            fn (): bool => ($this->moderate ?? true) && isset($this->civ13->moderator),
            fn (): bool => $this->legacy_relay ?? false,
            fn (): bool => $this->ready && ($this->civ13->ready ?? false),
            fn (): array => $this->chatDirectories(),
            fn ($ch, string $msg, string $file = 'message.txt', bool $pm = false): PromiseInterface => $this->civ13->sendMessage($ch, $msg, $file, $pm),
            fn (bool $footer = true): Embed => $this->civ13->createEmbed($footer),
            function (string $ckey, string $msg, bool $ooc): void {
                $ooc
                    ? $this->civ13->moderator->moderate($this, $ckey, $msg, $this->civ13->ooc_badwords, $this->civ13->ooc_badwords_warnings, 'ooc_badwords_warnings.json')
                    : $this->civ13->moderator->moderate($this, $ckey, $msg, $this->civ13->ic_badwords, $this->civ13->ic_badwords_warnings, 'ic_badwords_warnings.json');
            },
            function (string $ckey): array {
                try {
                    return ['item' => $this->civ13->verifier->get('ss13', $ckey), 'unavailable' => false, 'cached' => false];
                } catch (\Civ13\Exceptions\VerifierException) {
                    $cached = $this->civ13->verifier->hasDisplayCache();

                    return ['item' => $cached ? $this->civ13->verifier->cachedDisplayItem('ss13', $ckey) : null, 'unavailable' => true, 'cached' => $cached];
                }
            },
            fn (callable $cb, string $label) => $this->civ13->deferUntilReady($cb, $label),
        );
    }

    private function roleListSync(): RoleListSyncService
    {
        return $this->roleListSync ??= new RoleListSyncService(
            $this->discord ?? null, $this->logger ?? new NullLogger(), $this->civ13->civ13_guild_id ?? '',
        );
    }
}
