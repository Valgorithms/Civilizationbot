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

namespace Civ13\Lifecycle;

use Civ13\Civ13;
use Civ13\Exceptions\FileNotFoundException;
use Civ13\Exceptions\UserInputException;
use Civ13\Local\AsyncProcess;
use Civ13\Local\GaiaHostControl;
use Civ13\Local\GroupDeployControl;
use Civ13\Local\LauncherManagement;
use Civ13\Local\ShardRegionControl;
use Civ13\Local\SystemdScope;
use Civ13\Local\SystemdUnitControl;
use Civ13\NativeLifecycle;
use Civ13\OSFunctions;
use Discord\Discord;
use Discord\Parts\Channel\Message;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Encapsulates host adapters (GaiaHost, ShardRegion, LauncherManagement, GroupDeploy, SystemdUnit, NativeLifecycle)
 * and OS lifecycle operations (Host, Kill, Restart, Update, HostStatus, MapSwap) with fail-closed guards.
 */
final class ServerControlService
{
    public function __construct(
        private readonly string $key,
        private readonly string $name,
        private readonly string $port,
        private readonly string $basedir,
        private readonly string $gitdir,
        private readonly string $discussionChannelId,
        private readonly string $discordFormatted,
        private readonly ?Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly ?LoopInterface $loop,
        private readonly \Closure $ownWorldOocFn,
        private readonly \Closure $verifyCkeyFn,
        private readonly \Closure $mapswapRoleIdFn,
    ) {
    }

    /**
     * Builds configured host adapters from `$options` using fail-closed validation.
     *
     * @return array{
     *     gaiaHost: GaiaHostControl|ShardRegionControl|null,
     *     shardKillAction: string,
     *     hostUnavailable: ?string,
     *     launcherManagementRequired: bool,
     *     launcherManagement: ?LauncherManagement,
     *     deploy: ?GroupDeployControl,
     *     deployUnavailable: ?string,
     *     systemdUnit: ?SystemdUnitControl,
     *     systemdUnavailable: ?string,
     *     nativeLifecycle: ?NativeLifecycle,
     * }
     */
    public static function buildAdapters(array $options, string $key, string $gitdir, LoopInterface $loop, LoggerInterface $logger): array
    {
        $gaiaHost = null;
        $shardKillAction = 'stop';
        $hostUnavailable = null;
        $launcherManagement = null;
        $deploy = null;
        $deployUnavailable = null;
        $systemdUnit = null;
        $systemdUnavailable = null;
        $nativeLifecycle = null;

        if (($options['gaia_host']['enabled'] ?? false) === true) {
            $gaia = $options['gaia_host'];
            $gaiaHost = new GaiaHostControl(
                $gaia['python'] ?? '',
                $gaia['script'] ?? '',
                $gaia['config'] ?? '',
                new AsyncProcess($loop, $gaia['temporary_directory'] ?? sys_get_temp_dir())
            );
        }

        if (($options['shard_group']['enabled'] ?? false) === true) {
            $shard = $options['shard_group'];
            try {
                if ($gaiaHost !== null) {
                    throw new \InvalidArgumentException('enable either gaia_host or shard_group, not both');
                }
                if (! in_array($shard['kill'] ?? 'stop', ['stop', 'kill'], true)) {
                    throw new \InvalidArgumentException('shard_group kill must be stop or kill');
                }
                $shardKillAction = $shard['kill'] ?? 'stop';
                $gaiaHost = new ShardRegionControl(
                    $shard['python'] ?? '',
                    $shard['script'] ?? '',
                    $shard['config'] ?? '',
                    (string) ($shard['region'] ?? ''),
                    self::hostExecutor($shard, $key, $loop, $logger)
                );
            } catch (\InvalidArgumentException $error) {
                $logger->error("GameServer {$options['key']} shard_group control unavailable: {$error->getMessage()}");
                $hostUnavailable = $error->getMessage();
            }
        }

        $launcherManagementRequired = ($options['shard_group']['management']['enabled'] ?? false) === true;
        if ($launcherManagementRequired && $hostUnavailable === null && $gaiaHost instanceof ShardRegionControl) {
            $shard = $options['shard_group'];
            try {
                $launcherManagement = new LauncherManagement(
                    (array) $shard['management'],
                    (string) ($shard['python'] ?? ''),
                    (string) ($shard['script'] ?? ''),
                    (string) ($shard['config'] ?? ''),
                    (string) ($shard['region'] ?? ''),
                    self::hostExecutor($shard, $key, $loop, $logger),
                    null,
                    "{$key}manage"
                );
            } catch (\InvalidArgumentException|\TypeError) {
                $logger->error("GameServer {$key}: launcher management configuration invalid; new controls remain disabled.");
            }
        }

        if (($options['deploy']['enabled'] ?? false) === true) {
            $deployCfg = $options['deploy'];
            try {
                $deploy = new GroupDeployControl(
                    (string) ($deployCfg['python'] ?? ''),
                    (string) ($deployCfg['script'] ?? ''),
                    (string) ($deployCfg['config'] ?? ''),
                    isset($deployCfg['host_unit']) ? (string) $deployCfg['host_unit'] : null,
                    self::hostExecutor($deployCfg, $key, $loop, $logger)
                );
            } catch (\InvalidArgumentException $error) {
                $logger->error("GameServer {$key} deploy unavailable: {$error->getMessage()}");
                $deployUnavailable = $error->getMessage();
            }
        }

        if (($options['systemd']['enabled'] ?? false) === true) {
            $systemd = $options['systemd'];
            try {
                $systemdUnit = new SystemdUnitControl(
                    $systemd['unit'] ?? '',
                    new AsyncProcess($loop, $systemd['temporary_directory'] ?? sys_get_temp_dir()),
                    $systemd['scope'] ?? 'system',
                    $systemd['runtime_dir'] ?? null,
                    $systemd['sudo'] ?? null
                );
            } catch (\InvalidArgumentException $error) {
                $logger->error("GameServer {$key} systemd control unavailable: {$error->getMessage()}");
                $systemdUnavailable = $error->getMessage();
            }
        }

        if (($options['native_lifecycle']['enabled'] ?? false) === true) {
            if (PHP_OS_FAMILY !== 'Windows' && ! getenv('CIVILIZATIONBOT_PROFILE')) {
                throw new \RuntimeException('Native supervisor adapter requires an explicit portable profile');
            }
            $nativeLifecycle = new NativeLifecycle($options['native_lifecycle'], $options, $gitdir, $loop);
        }

        return [
            'gaiaHost' => $gaiaHost,
            'shardKillAction' => $shardKillAction,
            'hostUnavailable' => $hostUnavailable,
            'launcherManagementRequired' => $launcherManagementRequired,
            'launcherManagement' => $launcherManagement,
            'deploy' => $deploy,
            'deployUnavailable' => $deployUnavailable,
            'systemdUnit' => $systemdUnit,
            'systemdUnavailable' => $systemdUnavailable,
            'nativeLifecycle' => $nativeLifecycle,
        ];
    }

    public function host(array $c, array &$botTimers, ?Message $message = null): PromiseInterface
    {
        if ($guard = $this->launcherGuard($c)) {
            return $guard;
        }
        if ($c['gaiaHost'] !== null) {
            return $this->gaiaHostRequest($c['gaiaHost'], 'start', $message);
        }
        if (PHP_OS_FAMILY === 'Windows' || getenv('CIVILIZATIONBOT_PROFILE')) {
            return $this->nativeRequest($c['nativeLifecycle'], 'start', $message);
        }
        if ($c['systemdUnit'] !== null || $c['systemdUnavailable'] !== null) {
            return $this->systemdRequest($c['systemdUnit'], $c['systemdUnavailable'], 'start', $message);
        }

        OSFunctions::execInBackground("python3 {$this->basedir}" . Civ13::updateserverabspaths);
        if (file_exists($this->basedir . Civ13::serverdata)) {
            OSFunctions::execInBackground("rm -f {$this->basedir}" . Civ13::serverdata);
        }
        OSFunctions::execInBackground("python3 {$this->basedir}" . Civ13::killsudos);

        if (! isset($botTimers["{$this->key}host"])) {
            $loop = $this->discord?->getLoop() ?? $this->loop;
            $botTimers["{$this->key}host"] = $loop->addTimer(30, function () use (&$botTimers, $message): void {
                unset($botTimers["{$this->key}host"]);
                OSFunctions::execInBackground("nohup DreamDaemon {$this->basedir}" . Civ13::dmb . " {$this->port} -trusted -webclient -logself > /dev/null 2>&1 & disown");
                $message?->react('👍');
            });
        } else {
            $this->logger->info("Server host timer already exists for {$this->key}.");
        }

        return resolve(['accepted' => true, 'engine' => 'byond', 'state' => 'legacy operation scheduled']);
    }

    public function kill(array $c, ?Message $message = null, bool $notify = true): PromiseInterface
    {
        if ($guard = $this->launcherGuard($c)) {
            return $guard;
        }
        $botName = $this->discord->username ?? 'Server';
        if ($c['gaiaHost'] instanceof ShardRegionControl) {
            if ($notify) {
                ($this->ownWorldOocFn)("Server is shutting down. To get notified when we go live again, please join us on Discord at {$this->discordFormatted}", $botName);
            }

            return $this->gaiaHostRequest($c['gaiaHost'], $c['shardKillAction'], $message);
        }
        if ($c['gaiaHost'] !== null) {
            if ($notify) {
                ($this->ownWorldOocFn)('The server is saving and shutting down. Your character will be here when it comes back.', $botName);
            }

            return $this->gaiaHostRequest($c['gaiaHost'], 'stop', $message);
        }
        if (PHP_OS_FAMILY === 'Windows' || getenv('CIVILIZATIONBOT_PROFILE')) {
            return $this->nativeRequest($c['nativeLifecycle'], 'save-stop', $message);
        }
        if ($c['systemdUnit'] !== null || $c['systemdUnavailable'] !== null) {
            if ($notify) {
                ($this->ownWorldOocFn)("Server is shutting down. To get notified when we go live again, please join us on Discord at {$this->discordFormatted}", $botName);
            }

            return $this->systemdRequest($c['systemdUnit'], $c['systemdUnavailable'], 'stop', $message);
        }
        if ($notify) {
            $sender = (string) (($message && $message->user_id ? ($this->verifyCkeyFn)($message->user_id) : null) ?? $botName);
            ($this->ownWorldOocFn)("Server is shutting down. To get notified when we go live again, please join us on Discord at {$this->discordFormatted}", $sender);
        }
        $this->loop->addTimer(10, function () use ($message): void {
            OSFunctions::execInBackground("python3 {$this->basedir}" . Civ13::killciv13);
            $message?->react('👍');
        });

        return resolve(['accepted' => true, 'engine' => 'byond', 'state' => 'legacy operation scheduled']);
    }

    public function restart(array $c, array &$botTimers, ?Message $message = null, bool $notify = true): PromiseInterface
    {
        if ($guard = $this->launcherGuard($c)) {
            return $guard;
        }
        $botName = $this->discord->username ?? 'Server';
        if ($c['gaiaHost'] instanceof ShardRegionControl) {
            if ($notify) {
                ($this->ownWorldOocFn)("Server is now restarting. To share your feedback or experiences for this round, please join us on Discord at {$this->discordFormatted}", $botName);
            }

            return $this->gaiaHostRequest($c['gaiaHost'], 'restart', $message);
        }
        if ($c['gaiaHost'] !== null) {
            if ($notify) {
                ($this->ownWorldOocFn)('The server is saving and restarting. Your character will be here when it comes back.', $botName);
            }

            return $this->gaiaHostRequest($c['gaiaHost'], 'restart', $message);
        }
        if (PHP_OS_FAMILY === 'Windows' || getenv('CIVILIZATIONBOT_PROFILE')) {
            return $this->nativeRequest($c['nativeLifecycle'], 'restart', $message);
        }
        if ($c['systemdUnit'] !== null || $c['systemdUnavailable'] !== null) {
            if ($notify) {
                ($this->ownWorldOocFn)("Server is now restarting. To share your feedback or experiences for this round, please join us on Discord at {$this->discordFormatted}", $botName);
            }

            return $this->systemdRequest($c['systemdUnit'], $c['systemdUnavailable'], 'restart', $message);
        }

        $this->kill($c, null, false);
        $this->loop->addTimer(20, function () use ($c, &$botTimers, $message): void {
            $this->host($c, $botTimers, $message);
        });
        if ($notify) {
            $sender = (string) (($message ? ($this->verifyCkeyFn)($message->author) : null) ?? $botName);
            ($this->ownWorldOocFn)("Server is now restarting. To share your feedback or experiences for this round, please join us on Discord at {$this->discordFormatted}", $sender);
        }

        return resolve(['accepted' => true, 'engine' => 'byond', 'state' => 'legacy operation scheduled']);
    }

    public function update(array $c, ?Message $message = null): PromiseInterface
    {
        if ($guard = $this->launcherGuard($c)) {
            return $guard;
        }
        if ($c['gaiaHost'] === null) {
            return reject(new \RuntimeException('Updating is only available for a gaia_host or shard_group server'));
        }

        return $this->gaiaHostRequest($c['gaiaHost'], 'update', $message);
    }

    public function hostStatus(array $c): PromiseInterface
    {
        if ($c['systemdUnit'] !== null) {
            return $c['systemdUnit']->request('status')->then(static fn (array $status): string => SystemdUnitControl::describe($status));
        }
        if ($c['hostUnavailable'] !== null) {
            return reject(new \RuntimeException('shard_group control unavailable: ' . $c['hostUnavailable']));
        }
        if ($c['gaiaHost'] === null) {
            return reject(new \RuntimeException('Host status is only available for a gaia_host or shard_group server'));
        }
        $control = $c['gaiaHost'];

        return $control->request('status')->then(static fn (array $status): string => $control::describe($status));
    }

    public function mapSwap(string $mapto, string $admin): PromiseInterface
    {
        if (PHP_OS_FAMILY === 'Windows' || getenv('CIVILIZATIONBOT_PROFILE')) {
            return reject(new \RuntimeException('Native map control is unavailable on Windows'));
        }
        $mapto = strtoupper($mapto);
        if (! file_exists($fp = $this->gitdir . Civ13::maps) || ! $file = @fopen($fp, 'r')) {
            $this->logger->error($err = "Unable to open `$fp` for reading.");

            return reject(new FileNotFoundException($err));
        }
        $maps = [];
        while (($line = fgets($file, 4096)) !== false) {
            $linesplit = explode(' ', trim(str_replace('"', '', $line)));
            if (isset($linesplit[2]) && $map = trim($linesplit[2])) {
                $maps[] = $map;
            }
        }
        fclose($file);
        if (! in_array($mapto, $maps, true)) {
            return reject(new UserInputException("`$mapto` was not found in the map definitions."));
        }

        ($this->ownWorldOocFn)($msg = "Server is now changing map to `$mapto`.", (string) (($this->verifyCkeyFn)($admin) ?? ($this->discord->username ?? 'Server')));
        if ($channel = $this->discord?->getChannel($this->discussionChannelId)) {
            $roleId = ($this->mapswapRoleIdFn)();
            $msg = ($roleId !== null ? "<@&{$roleId}>, " : '') . "{$this->name} $msg";
            $channel->sendMessage($msg);
        }
        $this->loop->addTimer(10, fn () => OSFunctions::execInBackground("python3 {$this->basedir}" . Civ13::mapswap . " $mapto"));

        return resolve($msg);
    }

    private function launcherGuard(array $c): ?PromiseInterface
    {
        if ($c['launcherManagementRequired'] || $c['launcherManagement'] !== null) {
            return reject(new \RuntimeException("Use `{$this->key}manage` for this region (direct start/stop/restart commands are disabled)."));
        }
        if ($c['hostUnavailable'] !== null) {
            return reject(new \RuntimeException('shard_group control unavailable: ' . $c['hostUnavailable']));
        }

        return null;
    }

    public function systemdRequest(?SystemdUnitControl $unit, ?string $unavailable, string $action, ?Message $message): PromiseInterface
    {
        if ($unit === null) {
            return reject(new \RuntimeException('systemd control unavailable: ' . $unavailable));
        }

        return $unit->request($action)->then(static function (array $result) use ($message): array {
            $message?->react('👍')->then(null, static fn (): null => null);

            return $result;
        });
    }

    private function gaiaHostRequest(GaiaHostControl|ShardRegionControl $control, string $action, ?Message $message): PromiseInterface
    {
        return $control->request($action)->then(static function (array $result) use ($message): mixed {
            $result['outcome'] = 'accepted';
            $message?->react('👍')->then(null, static fn (): null => null);

            return $result;
        });
    }

    private function nativeRequest(?NativeLifecycle $native, string $action, ?Message $message): PromiseInterface
    {
        if ($native === null) {
            throw new \RuntimeException('Native lifecycle controls are unavailable on Windows');
        }

        return $native->request($action)->then(static function (array $result) use ($message): mixed {
            $message?->react('👍')->then(null, static fn (): null => null);

            return $result;
        });
    }

    private static function hostExecutor(array $settings, string $key, LoopInterface $loop, LoggerInterface $logger): callable
    {
        $scope = SystemdScope::create((string) ($settings['systemd_scope'] ?? ''), $settings['runtime_dir'] ?? null);
        if ($scope === null && in_array($settings['systemd_scope'] ?? '', ['auto', 'system', 'user'], true)) {
            $why = SystemdScope::unavailableReason((string) $settings['systemd_scope'], $settings['runtime_dir'] ?? null);
            $logger->warning("GameServer {$key}: no systemd scope is available, so host script workers stay in the bot's cgroup and a bot restart can end them" . ($why === null ? '.' : ": {$why}."));
        }

        return SystemdScope::executor(
            new AsyncProcess($loop, $settings['temporary_directory'] ?? sys_get_temp_dir(), null, $scope === null ? 8 : 16),
            $scope
        );
    }
}
