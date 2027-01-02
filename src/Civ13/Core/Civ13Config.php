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

namespace Civ13\Core;

use Civ13\Command\Registry;
use Civ13\PromiseMiddleware;
use Civ13\Safehouse\AsyncGateway;
use Civ13\ServerDirectory\SystemDns;
use Discord\Discord;
use Discord\Stats;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use React\ChildProcess\Process;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Filesystem\AdapterInterface;
use React\Filesystem\Factory as FilesystemFactory;
use React\Http\Browser;
use React\Http\HttpServer;
use React\Promise\PromiseInterface;
use React\Socket\SocketServer;
use ReflectionFunction;
use Symfony\Component\OptionsResolver\OptionsResolver;

use function React\Promise\resolve;

/**
 * Options validation, logger initialization, and non-blocking host CPU inspection.
 */
final class Civ13Config
{
    private static ?float $cachedWindowsCpu = null;
    private static int $cachedWindowsCpuAt = 0;
    private static bool $windowsCpuSampling = false;
    private static ?int $cachedLinuxCores = null;

    public static function initialLogger(array $options, string $fallbackName = \Civ13\Civ13::class): LoggerInterface
    {
        if (($options['logger'] ?? null) instanceof LoggerInterface) {
            return $options['logger'];
        }
        if (($options['discord'] ?? null) instanceof Discord && ($logger = $options['discord']->getLogger()) instanceof LoggerInterface) {
            return $logger;
        }

        return new Logger($fallbackName, [new StreamHandler('php://stdout', Level::Info)]);
    }

    /**
     * Resolves and validates the Civ13 configuration array.
     *
     * @param  array<string, mixed> $options
     * @param  list<string>         &$unsetRoleKeys
     * @return array{options: array<string, mixed>, onFulfilledDefault: \Closure, onRejectedDefault: \Closure, then: PromiseMiddleware}
     */
    public static function resolve(array $options, LoggerInterface $logger, array &$unsetRoleKeys = []): array
    {
        $resolver = new OptionsResolver();
        $resolver
            ->setDefined([
                'safehouse_enabled', 'safehouse_gateway', 'welcome_message', 'logger',
                'onFulfilledDefault', 'onRejectedDefault', 'folders', 'files',
                'channel_ids', 'role_ids', 'functions', 'loop', 'browser', 'filesystem',
                'filecache_path', 'discover_external_ip', 'civ13_guild_id', 'civ_token',
                'command_symbol', 'command_root', 'legacy_slash_enabled', 'passive_guild_events',
                'allow_mention_prefix', 'discord', 'discord_formatted', 'discord_invite',
                'gitdir', 'github', 'http_key', 'ingame_verify_key', 'http_port',
                'http_whitelist', 'launcher_directory', 'calendar_sync', 'game_ready_events',
                'launcher_directory_status_targets', 'status_channels', 'social_lobbies',
                'ic_badwords', 'minimum_age', 'blacklisted_regions', 'legacy', 'moderate',
                'ooc_badwords', 'owner_id', 'portable_state_dir', 'rules', 'restart_mode',
                'civ13_server_settings', 'socket', 'stats', 'technician_id', 'verify_url',
                'web_address', 'webapi', 'webserver_url',
            ])
            ->setDefaults([
                'safehouse_enabled' => false,
                'safehouse_gateway' => null,
                'discover_external_ip' => true,
                'welcome_message' => '',
                'logger' => $logger,
                'onFulfilledDefault' => null,
                'onRejectedDefault' => null,
                'folders' => [],
                'files' => [],
                'channel_ids' => [],
                'role_ids' => [],
                'functions' => [],
                'loop' => Loop::get(),
                'browser' => null,
                'filesystem' => null,
                'civ13_guild_id' => '',
                'civ_token' => '',
                'command_symbol' => '@Civilizationbot',
                'command_root' => Registry::ROOT,
                'legacy_slash_enabled' => true,
                'passive_guild_events' => true,
                'allow_mention_prefix' => null,
                'discord' => null,
                'discord_formatted' => 'civ13.com slash discord',
                'discord_invite' => 'https://civ13.com/discord',
                'gitdir' => '',
                'github' => 'https://github.com/VZGCoders/Civilizationbot',
                'http_key' => '',
                'ingame_verify_key' => '',
                'http_port' => 0,
                'http_whitelist' => [],
                'launcher_directory' => [],
                'calendar_sync' => ['enabled' => false],
                'game_ready_events' => ['enabled' => false],
                'launcher_directory_status_targets' => [],
                'status_channels' => [],
                'social_lobbies' => [],
                'ic_badwords' => [],
                'legacy' => true,
                'moderate' => true,
                'ooc_badwords' => [],
                'owner_id' => '196253985072611328',
                'portable_state_dir' => '',
                'rules' => 'civ13.com slash rules',
                'restart_mode' => 'legacy',
                'civ13_server_settings' => [],
                'socket' => null,
                'stats' => null,
                'technician_id' => '116927250145869826',
                'verify_url' => 'http://valzargaming.com:8080/verified/',
                'verification_read_only' => false,
                'admin_file_sync' => ['enabled' => false],
                'access_file_sync' => ['enabled' => true],
                'web_address' => '',
                'webapi' => null,
                'webserver_url' => 'www.valzargaming.com',
            ])
            ->setAllowedTypes('welcome_message', 'string')
            ->setAllowedTypes('safehouse_enabled', 'bool')
            ->setAllowedTypes('safehouse_gateway', ['null', AsyncGateway::class])
            ->setAllowedTypes('portable_state_dir', 'string')
            ->setAllowedTypes('restart_mode', 'string')
            ->setAllowedValues('restart_mode', ['legacy', 'supervised'])
            ->setAllowedTypes('logger', ['null', Logger::class])
            ->setAllowedTypes('onFulfilledDefault', ['null', 'callable'])
            ->setAllowedTypes('onRejectedDefault', ['null', 'callable'])
            ->setAllowedTypes('folders', 'array')
            ->setAllowedTypes('files', 'array')
            ->setAllowedTypes('channel_ids', 'array')
            ->setAllowedTypes('role_ids', 'array')
            ->setAllowedTypes('functions', 'array')
            ->setAllowedTypes('loop', LoopInterface::class)
            ->setAllowedTypes('browser', ['null', Browser::class])
            ->setAllowedTypes('filecache_path', 'string')
            ->setAllowedTypes('discover_external_ip', 'bool')
            ->setAllowedTypes('filesystem', ['null', AdapterInterface::class])
            ->setAllowedTypes('civ13_guild_id', 'string')
            ->setAllowedTypes('civ_token', 'string')
            ->setAllowedTypes('command_symbol', 'string')
            ->setAllowedTypes('command_root', 'string')
            ->setAllowedValues('command_root', static fn (string $value): bool => preg_match('/^[a-z0-9_-]{1,16}$/D', $value) === 1)
            ->setAllowedTypes('legacy_slash_enabled', 'bool')
            ->setAllowedTypes('passive_guild_events', 'bool')
            ->setAllowedTypes('allow_mention_prefix', ['null', 'bool'])
            ->setAllowedTypes('discord', ['null', Discord::class])
            ->setAllowedTypes('discord_formatted', 'string')
            ->setAllowedTypes('discord_invite', 'string')
            ->setAllowedTypes('gitdir', 'string')
            ->setAllowedTypes('github', 'string')
            ->setAllowedTypes('http_key', 'string')
            ->setAllowedTypes('ingame_verify_key', 'string')
            ->setAllowedTypes('game_ready_events', 'array')
            ->setAllowedTypes('http_port', 'int')
            ->setAllowedTypes('http_whitelist', 'array')
            ->setAllowedTypes('launcher_directory', 'array')
            ->setAllowedTypes('calendar_sync', 'array')
            ->setAllowedTypes('launcher_directory_status_targets', 'array')
            ->setAllowedTypes('status_channels', 'array')
            ->setAllowedTypes('ic_badwords', 'array')
            ->setAllowedTypes('legacy', 'bool')
            ->setAllowedTypes('moderate', 'bool')
            ->setAllowedTypes('ooc_badwords', 'array')
            ->setAllowedTypes('owner_id', 'string')
            ->setAllowedTypes('rules', 'string')
            ->setAllowedTypes('civ13_server_settings', 'array')
            ->setAllowedTypes('socket', ['null', 'resource', SocketServer::class])
            ->setAllowedTypes('stats', ['null', Stats::class])
            ->setAllowedTypes('technician_id', 'string')
            ->setAllowedTypes('verify_url', 'string')
            ->setAllowedTypes('verification_read_only', 'bool')
            ->setAllowedTypes('admin_file_sync', 'array')
            ->setAllowedTypes('social_lobbies', 'array')
            ->setAllowedTypes('access_file_sync', 'array')
            ->setAllowedTypes('web_address', 'string')
            ->setAllowedTypes('webapi', ['null', 'resource', HttpServer::class])
            ->setAllowedTypes('webserver_url', 'string');

        $options = $resolver->resolve($options);
        if (! $options['logger']) {
            $streamHandler = new StreamHandler('php://stdout', Level::Info);
            $streamHandler->setFormatter(new LineFormatter(null, null, true, true));
            $options['logger'] = new Logger(\Civ13\Civ13::class, [$streamHandler]);
        }
        $activeLogger = $options['logger'];

        $onFulfilledDefault = static fn ($result) => $result;
        if ($options['onFulfilledDefault']) {
            $reflection = new ReflectionFunction($options['onFulfilledDefault']);
            $returnType = $reflection->getReturnType();
            if ($returnType !== null && $returnType->getName() !== 'void') {
                $onFulfilledDefault = $options['onFulfilledDefault'];
            }
        }

        $onRejectedDefault = static function (\Throwable $reason) use ($activeLogger): void {
            $activeLogger->error("Promise rejected with reason: `$reason`");
        };
        if ($options['onRejectedDefault']) {
            $reflection = new ReflectionFunction($options['onRejectedDefault']);
            $returnType = $reflection->getReturnType();
            if ($returnType !== null && $returnType->getName() === 'void') {
                $onRejectedDefault = $options['onRejectedDefault'];
            }
        }

        $then = new PromiseMiddleware($onFulfilledDefault, $onRejectedDefault);

        foreach ($options['folders'] as $key => $value) {
            if (! is_string($value) || (! is_dir($value) && ! @mkdir($value, 0755, true))) {
                $activeLogger->warning("`$value` is not a valid folder path!");
                unset($options['folders'][$key]);
            }
        }
        foreach ($options['files'] as $key => $value) {
            if (! is_string($value) || ! @touch($value)) {
                $activeLogger->warning("`$value` is not a valid file path!");
                unset($options['files'][$key]);
            }
        }
        foreach ($options['channel_ids'] as $key => $value) {
            if (! is_numeric($value)) {
                $activeLogger->warning("`$value` is not a valid channel id!");
                unset($options['channel_ids'][$key]);
            }
        }
        foreach ($options['role_ids'] as $key => $value) {
            if ($value === '') {
                $unsetRoleKeys[] = (string) $key;
                unset($options['role_ids'][$key]);
                continue;
            }
            if (! is_numeric($value)) {
                $activeLogger->warning("`$value` is not a valid role id!");
                unset($options['role_ids'][$key]);
            }
        }
        foreach ($options['functions'] as $key => $array) {
            if (! is_array($array)) {
                $activeLogger->warning("`$key` is not a valid function array!");
                unset($options['functions'][$key]);
                continue;
            }
            foreach ($array as $func) {
                if (! is_callable($func)) {
                    $activeLogger->warning("`$func` is not a valid function!");
                    unset($options['functions'][$key]);
                }
            }
        }

        $options['loop'] = $options['loop'] ?? Loop::get();
        $options['browser'] = $options['browser'] ?? SystemDns::browser($options['loop']);
        $options['filesystem'] = $options['filesystem'] ?? FilesystemFactory::create();

        return [
            'options' => $options,
            'onFulfilledDefault' => $onFulfilledDefault,
            'onRejectedDefault' => $onRejectedDefault,
            'then' => $then,
        ];
    }

    /**
     * Non-blocking host CPU usage string using native PHP metrics or cached async probe.
     */
    public static function cpuUsage(?LoopInterface $loop = null): string
    {
        if (PHP_OS_FAMILY === 'Linux') {
            $cores = self::linuxCoreCount();
            $load = function_exists('sys_getloadavg') ? (sys_getloadavg()[0] ?? 0.0) : 0.0;

            return 'CPU Usage: ' . round(($load * 100.0) / max(1, $cores), 2) . '%';
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $now = time();
            if (self::$cachedWindowsCpu !== null && ($now - self::$cachedWindowsCpuAt) <= 15) {
                return 'CPU Usage: ' . round(self::$cachedWindowsCpu, 2) . '%';
            }
            if (class_exists(\COM::class, false)) {
                try {
                    $wmi = new \COM('winmgmts://./root/cimv2');
                    $cpus = $wmi->ExecQuery('SELECT LoadPercentage FROM Win32_Processor');
                    $sum = 0.0;
                    $count = 0;
                    foreach ($cpus as $cpu) {
                        $sum += (float) $cpu->LoadPercentage;
                        $count++;
                    }
                    if ($count > 0) {
                        self::$cachedWindowsCpu = $sum / $count;
                        self::$cachedWindowsCpuAt = $now;

                        return 'CPU Usage: ' . round(self::$cachedWindowsCpu, 2) . '%';
                    }
                } catch (\Throwable) {
                }
            }
            if ($loop !== null && ! self::$windowsCpuSampling) {
                self::refreshWindowsCpuAsync($loop);
            }

            return 'CPU Usage: ' . round(self::$cachedWindowsCpu ?? 0.0, 2) . '%';
        }

        return 'Unrecognized operating system!';
    }

    public static function cpuUsageAsync(?LoopInterface $loop = null): PromiseInterface
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return resolve(self::cpuUsage($loop));
        }

        return self::refreshWindowsCpuAsync($loop ?? Loop::get())->then(
            static fn (float $pct): string => 'CPU Usage: ' . round($pct, 2) . '%',
            static fn (): string => 'CPU Usage: ' . round(self::$cachedWindowsCpu ?? 0.0, 2) . '%',
        );
    }

    private static function linuxCoreCount(): int
    {
        if (self::$cachedLinuxCores !== null) {
            return self::$cachedLinuxCores;
        }
        $cores = 0;
        $cpuinfo = @file_get_contents('/proc/cpuinfo');
        if (is_string($cpuinfo) && $cpuinfo !== '') {
            $cores = preg_match_all('/^processor\s*:/m', $cpuinfo);
        }
        if ($cores < 1 && ($env = getenv('NUMBER_OF_PROCESSORS')) !== false && is_numeric($env)) {
            $cores = (int) $env;
        }

        return self::$cachedLinuxCores = max(1, $cores);
    }

    private static function refreshWindowsCpuAsync(LoopInterface $loop): PromiseInterface
    {
        self::$windowsCpuSampling = true;
        $deferred = new \React\Promise\Deferred();
        try {
            $process = new Process(
                'powershell -NoProfile -NonInteractive -Command "(Get-Counter -Counter \'\\Processor(_Total)\\% Processor Time\' | Select-Object -ExpandProperty CounterSamples | Select-Object -ExpandProperty CookedValue)"'
            );
            $output = '';
            $process->start($loop);
            $process->stdout?->on('data', static function ($chunk) use (&$output): void {
                $output .= (string) $chunk;
            });
            $process->on('exit', static function () use (&$output, $deferred): void {
                self::$windowsCpuSampling = false;
                $value = (float) trim($output);
                self::$cachedWindowsCpu = $value;
                self::$cachedWindowsCpuAt = time();
                $deferred->resolve($value);
            });
        } catch (\Throwable $e) {
            self::$windowsCpuSampling = false;
            $deferred->reject($e);
        }

        return $deferred->promise();
    }
}
