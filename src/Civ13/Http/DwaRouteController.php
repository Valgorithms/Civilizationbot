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

namespace Civ13\Http;

use Civ13\Civ13;
use Civ13\HttpHandler;
use Civ13\ServerDirectory\SystemDns;
use Discord\Discord;
use Discord\DiscordWebAuth;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Dns\Resolver\Factory as DnsFactory;
use React\Dns\Resolver\ResolverInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Http\Message\Response as HttpResponse;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Handles `/dwa` Discord OAuth2 sessions and non-blocking public hostname resolution.
 */
final class DwaRouteController
{
    private const int DNS_CACHE_TTL = 300;

    /** @var array<string, array<string, mixed>> */
    private array $dwaSessions = [];
    /** @var array<string, TimerInterface> */
    private array $dwaTimers = [];
    /** @var array<string, string> */
    private array $dwaDiscordIds = [];

    private ?ResolverInterface $dnsResolver = null;
    private ?string $cachedResolvedIp = null;
    private int $cachedResolvedAt = 0;

    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly HttpHandler $httpHandler,
        private readonly string $webAddress,
        private readonly int $httpPort,
        private readonly \Closure $civ13Provider,
        private readonly \Closure $channelId,
        private readonly \Closure $technicianId,
        private readonly \Closure $sendMessage,
        private readonly \Closure $verifierGet,
        private readonly ?LoopInterface $loop = null,
    ) {
    }

    public function registerRoute(): void
    {
        if (($clientId = getenv('dwa_client_id')) && ($clientSecret = getenv('dwa_client_secret'))) {
            $this->httpHandler->offsetSet(
                '/dwa',
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): PromiseInterface => $this->handleDwaAsync($request, (string) $clientId, (string) $clientSecret)
            );
        }
    }

    public function discordIdForIp(string $ip): ?string
    {
        return $this->dwaDiscordIds[$ip] ?? null;
    }

    /**
     * @return PromiseInterface<ResponseInterface>
     */
    private function handleDwaAsync(ServerRequestInterface $request, string $clientId, string $clientSecret): PromiseInterface
    {
        $techId = ($this->technicianId)();
        if ($techId === null || $techId === '') {
            return resolve(new HttpResponse(HttpResponse::STATUS_INTERNAL_SERVER_ERROR, [], 'Technician ID not set in configuration.'));
        }

        $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $this->startSession($ip);
        if (isset($this->dwaSessions[$ip]['oauth_steam_url'])) {
            $this->logger->info("[DWA] Steam URL for `$ip`: {$this->dwaSessions[$ip]['oauth_steam_url']}");
        }

        return $this->resolvePublicIpAsync()->then(function (string $resolvedIp) use ($request, $clientId, $clientSecret, $ip, $techId): PromiseInterface|ResponseInterface {
            /** @var Civ13 $civ13 */
            $civ13 = ($this->civ13Provider)();
            $dwa = new DiscordWebAuth($civ13, $this->dwaSessions, $clientId, $clientSecret, $this->webAddress, $this->httpPort, $resolvedIp, $request);
            $params = $request->getQueryParams();

            if (isset($params['code'], $params['state'])) {
                $this->logger->info('[DWA] OAuth callback received; exchanging code.');

                return $dwa->getTokenAsync((string) $params['state']);
            }
            if (isset($params['login'])) {
                $this->logger->info('[DWA] Login requested');

                return resolve($dwa->login());
            }
            if (isset($params['logout'])) {
                $this->logger->info('[DWA] Logout requested');

                return resolve($dwa->logout());
            }

            return $dwa->hydrateSessionAsync()->then(function () use ($dwa, $params, $ip, $techId): PromiseInterface|ResponseInterface {
                if (isset($params['remove']) && $dwa->isAuthed()) {
                    $this->logger->info('[DWA] Remove token requested');

                    return $dwa->removeTokenAsync();
                }

                $techPing = "<@{$techId}>, ";
                if (isset($dwa->user, $dwa->user->id) && $dwa->user->id == $techId) {
                    $this->dwaDiscordIds[$ip] = (string) $dwa->user->id;
                    $staffBot = ($this->channelId)('staff_bot');
                    if (! ($this->verifierGet)('discord', $dwa->user->id)) {
                        $this->logger->info("[DWA] Unauthorized Discord ID: {$dwa->user->id}");
                        if ($staffBot !== null && $channel = $this->discord->getChannel($staffBot)) {
                            ($this->sendMessage)($channel, $techPing."<@{$dwa->user->id}> tried to log in with Discord but does not have permission to! Please check the logs.");
                        }

                        return new HttpResponse(HttpResponse::STATUS_UNAUTHORIZED);
                    }
                    if ($this->httpHandler->whitelist($ip) && $staffBot !== null && $channel = $this->discord->getChannel($staffBot)) {
                        $this->logger->info("[DWA] Authorized Discord ID: {$dwa->user->id}");
                        ($this->sendMessage)($channel, $techPing."<@{$dwa->user->id}> has logged in with Discord.");
                    }
                }

                return new HttpResponse(HttpResponse::STATUS_FOUND, ['Location' => "http://{$this->httpHandler->external_ip}:{$this->httpPort}/botlog"]);
            });
        });
    }

    /**
     * Resolves `webAddress` asynchronously via React\Dns with an in-memory TTL cache.
     *
     * @return PromiseInterface<string>
     */
    private function resolvePublicIpAsync(): PromiseInterface
    {
        if (filter_var($this->webAddress, FILTER_VALIDATE_IP) !== false) {
            return resolve($this->webAddress);
        }
        $now = time();
        if ($this->cachedResolvedIp !== null && ($now - $this->cachedResolvedAt) < self::DNS_CACHE_TTL) {
            return resolve($this->cachedResolvedIp);
        }
        $loop = $this->loop ?? $this->discord->getLoop();
        $this->dnsResolver ??= (new DnsFactory())->createCached(SystemDns::connectorConfig(), $loop);

        return $this->dnsResolver->resolve($this->webAddress)->then(
            function (string $ip): string {
                $this->cachedResolvedIp = $ip;
                $this->cachedResolvedAt = time();

                return $ip;
            },
            fn (): string => $this->cachedResolvedIp ?? '127.0.0.1'
        );
    }

    private function startSession(string $ip): void
    {
        if (isset($this->dwaSessions[$ip])) {
            return;
        }
        $this->logger->info("Starting session for $ip");
        $this->dwaSessions[$ip] = [];
        if (isset($this->dwaTimers[$ip]) && $this->dwaTimers[$ip] instanceof TimerInterface) {
            $this->discord->getLoop()->cancelTimer($this->dwaTimers[$ip]);
            unset($this->dwaTimers[$ip]);
        }
        $this->dwaTimers[$ip] = $this->discord->getLoop()->addTimer(30 * 60, fn () => $this->timeoutSession($ip));
    }

    private function endSession(string $ip): void
    {
        $this->logger->info("Ending session for $ip");
        if (isset($this->dwaTimers[$ip]) && $this->dwaTimers[$ip] instanceof TimerInterface) {
            $this->discord->getLoop()->cancelTimer($this->dwaTimers[$ip]);
            unset($this->dwaTimers[$ip]);
        }
        unset($this->dwaSessions[$ip]);
    }

    private function timeoutSession(string $ip): void
    {
        $this->logger->info("Timeout session for $ip");
        $this->endSession($ip);
    }
}
