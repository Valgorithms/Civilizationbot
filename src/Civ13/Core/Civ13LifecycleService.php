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

use Byond\Byond;
use Civ13\AccessFileSync;
use Civ13\Civ13;
use Civ13\Command\Registry;
use Civ13\IPToCountryResolver;
use Civ13\Panels;
use Civ13\Slash;
use Civ13\StatusChannelWatcher;
use Discord\Parts\Channel\Message;
use Discord\Parts\Guild\Guild;
use Discord\Parts\Guild\GuildJoinRequest;
use Discord\Parts\User\Member;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Async\await;

/**
 * Handles Civ13 property hydration, sub-service wiring, and Discord gateway listener registration.
 */
final class Civ13LifecycleService
{
    public static function hydrateOptions(Civ13 $civ13, array $options): void
    {
        if (isset($options['command_symbol']) && $options['command_symbol']) {
            $civ13->command_symbol = $options['command_symbol'];
        }
        $civ13->command_root = $options['command_root'];
        $civ13->legacy_slash_enabled = $options['legacy_slash_enabled'];
        $civ13->passive_guild_events = $options['passive_guild_events'];
        $civ13->allow_mention_prefix = $options['allow_mention_prefix'] ?? ($civ13->command_root === Registry::ROOT);

        foreach (['owner_id', 'technician_id', 'verify_url', 'discord_formatted', 'rules', 'github', 'discord_invite', 'civ13_guild_id', 'civ_token', 'serverinfo_url', 'webserver_url', 'minimum_age'] as $key) {
            if (isset($options[$key])) {
                $civ13->{$key} = $options[$key];
            }
        }
        foreach (['legacy', 'moderate'] as $key) {
            if (isset($options[$key]) && is_bool($options[$key])) {
                $civ13->{$key} = $options[$key];
            }
        }
        foreach (['ooc_badwords', 'ic_badwords', 'blacklisted_regions'] as $key) {
            if (isset($options[$key]) && is_array($options[$key])) {
                $civ13->{$key} = $options[$key];
            }
        }
        if (isset($options['functions'])) {
            foreach (array_keys($options['functions']) as $key1) {
                foreach ($options['functions'][$key1] as $key2 => $func) {
                    $civ13->functions[$key1][$key2] = $func;
                }
            }
        } else {
            $civ13->logger->warning('No functions passed in options!');
        }
        foreach (['folders', 'files', 'channel_ids', 'role_ids'] as $mapKey) {
            if (isset($options[$mapKey])) {
                foreach ($options[$mapKey] as $key => $value) {
                    $civ13->{$mapKey}[$key] = $value;
                }
            } else {
                $civ13->logger->warning("No {$mapKey} passed in options!");
            }
        }
    }

    public static function initializeAccessFileSync(Civ13 $civ13, array $settings, ?AccessFileSync &$accessFileSync): void
    {
        try {
            if (AccessFileSync::enabled($settings)) {
                $accessFileSync = AccessFileSync::attach($civ13, $settings);
            }
        } catch (\Throwable) {
            $accessFileSync = null;
            try {
                $civ13->logger->warning('Access file synchronization unavailable: configuration or readiness prerequisites missing');
            } catch (\Throwable) {
            }
        }
    }

    public static function registerInitHandler(
        Civ13 $civ13,
        array $options,
        callable $onAdminSync,
        callable $onAccessSync,
        callable $onReadyCallback,
    ): void {
        $statusChannels = $options['status_channels'];

        $civ13->discord->on('init', static function () use ($civ13, $statusChannels, $onAdminSync, $onAccessSync, $onReadyCallback): void {
            $civ13->ready = true;
            $civ13->resolveRoleIds();
            $onAdminSync();
            $onAccessSync();
            StatusChannelWatcher::attach($civ13, $statusChannels);
            $civ13->logger->info("Logged in as {$civ13->discord->username} {$civ13->discord->user}");
            $civ13->logger->info('------');
            $onReadyCallback();
            $civ13->loop->addTimer(5, static function () use ($civ13): void {
                $civ13->slash = new Slash($civ13);
                if ($civ13->legacy_slash_enabled) {
                    $civ13->panels = new Panels($civ13);
                }
            });
            self::declareListeners($civ13);
            if ($civ13->passive_guild_events) {
                $civ13->bancheckTimer();
                foreach ($civ13->functions['init'] as $func) {
                    $func($civ13);
                }
            }
        });
    }

    public static function declareListeners(Civ13 $civ13): void
    {
        if (! $civ13->passive_guild_events) {
            return;
        }
        $civ13->discord->on('GUILD_MEMBER_ADD', static fn (Member $member) => ! empty($civ13->functions['GUILD_MEMBER_ADD']) && array_walk($civ13->functions['GUILD_MEMBER_ADD'], static fn ($func) => $func($civ13, $member)));
        $civ13->discord->on('GUILD_MEMBER_REMOVE', static fn (Member $member) => ! empty($civ13->functions['GUILD_MEMBER_REMOVE']) && array_walk($civ13->functions['GUILD_MEMBER_REMOVE'], static fn ($func) => $func($civ13, $member)));
        $civ13->discord->on('GUILD_MEMBER_UPDATE', static fn (Member $member) => ! empty($civ13->functions['GUILD_MEMBER_UPDATE']) && array_walk($civ13->functions['GUILD_MEMBER_UPDATE'], static fn ($func) => $func($civ13, $member)));
        $civ13->discord->on('GUILD_CREATE', static fn (Guild $guild) => ! empty($civ13->functions['GUILD_CREATE']) && array_walk($civ13->functions['GUILD_CREATE'], static fn ($func) => $func($civ13, $guild)));
        $approve = static function (GuildJoinRequest $request) use ($civ13): void {
            if (! $civ13->verifier->readOnly && $civ13->verifier->getVerifiedMemberItems()->get('discord', $request->user_id)) {
                $request->approve();
            }
        };
        $civ13->discord->on('GUILD_JOIN_REQUEST_CREATE', $approve);
        $civ13->discord->on('GUILD_JOIN_REQUEST_UPDATE', $approve);
    }

    public static function dispatchServerMessage(
        array $enabledServers,
        string $method,
        array $args,
        string|int|null $serverKey = null,
    ): bool {
        if ($serverKey !== null) {
            return isset($enabledServers[$serverKey]) && $enabledServers[$serverKey]->{$method}(...$args);
        }
        $seen = [];
        $sent = false;
        foreach ($enabledServers as $server) {
            $sent = ($method === 'DirectMessage'
                ? $server->DirectMessage(...$args)
                : $server->{$method}($args[0], $args[1], $seen)) || $sent;
        }

        return $sent;
    }

    public static function getByondAge(array &$ages, JsonStateStore $store, string $ckey): string|false
    {
        if (isset($ages[$ckey])) {
            return $ages[$ckey];
        }
        if ($age = Byond::getJoined($ckey)) {
            $ages[$ckey] = $age;
            $store->save('ages.json', $ages, false);

            return $age;
        }

        return false;
    }

    public static function listbans(array $enabledServers, LoggerInterface $logger, Message $message, ?string $key = null): PromiseInterface
    {
        $servers = $key ? [$enabledServers[$key] ?? null] : $enabledServers;

        return ($banlists = array_reduce(array_filter($servers), static fn ($carry, $gs) => $gs->merge_banlist($carry), []))
            ? $message->reply(array_reduce(array_keys($banlists), static fn ($b, $k) => $b->addFileFromContent("{$k}_bans.txt", $banlists[$k]), Civ13::createBuilder())->setContent('Ban lists for: ' . implode(', ', array_keys($banlists))))
            : $message->react('🔥')->then(static fn () => $logger->warning('Unable to list bans for servers: ' . implode(', ', array_keys($banlists))));
    }

    public static function setSavedFlag(array &$map, string $key, mixed $value, bool $enable, callable $save, string $file): array
    {
        if ($enable) {
            $map[$key] = $value;
        } else {
            unset($map[$key]);
        }
        $save($file, $map);

        return $map;
    }

    public static function getIpData(Civ13 $civ13, string $ip): array
    {
        if (! IPToCountryResolver::validateIp($ip)) {
            return [];
        }
        $now = time();
        if (isset($civ13->ip_data[$ip]['timestamp']) && ($now - (int) $civ13->ip_data[$ip]['timestamp']) <= Civ13::IP_DATA_TTL) {
            return $civ13->ip_data[$ip];
        }
        $isReadyLoop = isset($civ13->loop) && str_contains($civ13->loop::class, 'ReadyLoop');
        if (isset($civ13->browser) && \Fiber::getCurrent() !== null && ! $isReadyLoop) {
            return await($civ13->getIpDataAsync($ip));
        }
        if (isset($civ13->loop) || isset($civ13->browser)) {
            if (isset($civ13->browser) && ! $isReadyLoop) {
                $civ13->getIpDataAsync($ip)->then(null, static fn (): null => null);
            }
            $country = IPToCountryResolver::Offline($ip);

            return $country !== 'unknown' ? ['countryCode' => $country] : [];
        }

        $ipData = IPToCountryResolver::Online($ip);
        $ipData['timestamp'] = $now;
        $civ13->ip_data[$ip] = $ipData;
        $civ13->stateStore()->save('ip_data.json', $civ13->ip_data, false);

        return $ipData;
    }

    public static function serverinfoFetchAsync(Civ13 $civ13): PromiseInterface
    {
        return $civ13->browser->withTimeout(5.0)->withRejectErrorResponse(false)->get($civ13->serverinfo_url)->then(
            static function (ResponseInterface $response) use ($civ13): array {
                $data = $response->getStatusCode() === 200 ? json_decode((string) $response->getBody(), true) : null;
                if (! is_array($data) || $data === []) {
                    $civ13->statusChannelUpdate($civ13->channel_ids['webserver-status'] ?? '', $civ13->webserver_online = false);

                    return [];
                }
                $civ13->statusChannelUpdate($civ13->channel_ids['webserver-status'] ?? '', $civ13->webserver_online = true);

                return $civ13->serverinfo = $data;
            },
            static function () use ($civ13): array {
                $civ13->statusChannelUpdate($civ13->channel_ids['webserver-status'] ?? '', $civ13->webserver_online = false);

                return [];
            }
        );
    }

    public static function serverinfoFetch(Civ13 $civ13): array
    {
        if (isset($civ13->browser, $civ13->loop) && \Fiber::getCurrent() !== null && ! str_contains($civ13->loop::class, 'ReadyLoop')) {
            return await(self::serverinfoFetchAsync($civ13));
        }
        if (isset($civ13->browser)) {
            self::serverinfoFetchAsync($civ13);
        }

        return $civ13->serverinfo;
    }

    public static function publishRegionSync(?RegionSyncHelper $helper, array $enabledServers, array $accessSettings, array $records, ?LoggerInterface $logger): RegionSyncHelper
    {
        $helper ??= new RegionSyncHelper();
        $helper->publish($enabledServers, $accessSettings, $records, $logger ?? new Logger('civ13', [new NullHandler()]));

        return $helper;
    }

    public static function accessFileSyncPreview(array $settings, ?object $accessFileSync): array
    {
        try {
            $enabled = AccessFileSync::enabled($settings);
        } catch (\Throwable) {
            return ['state' => 'unavailable', 'reason' => 'invalid-configuration'];
        }
        if (! $enabled) {
            return ['state' => 'disabled', 'enabled' => false];
        }

        return ($accessFileSync?->lastPreview() ?? ['state' => 'unavailable', 'reason' => 'not-configured-or-not-ready']) + ['enabled' => true];
    }

    /** @return list<string> */
    public static function enabledServerBasedirs(array $enabledServers): array
    {
        $dirs = [];
        foreach ($enabledServers as $gameserver) {
            if (isset($gameserver->basedir) && is_string($gameserver->basedir)) {
                $dirs[] = $gameserver->basedir;
            }
        }

        return $dirs;
    }

    public static function stopSyncs(?LoggerInterface $logger, mixed ...$syncs): void
    {
        foreach ($syncs as $sync) {
            if ($sync === null) {
                continue;
            }
            try {
                $sync->stop();
            } catch (\Throwable) {
                try {
                    $logger?->warning('Synchronization cleanup failed');
                } catch (\Throwable) {
                }
            }
        }
    }
}
