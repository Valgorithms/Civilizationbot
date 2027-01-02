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

namespace Civ13\Player;

use Civ13\Core\JsonStateStore;
use Civ13\IPToCountryResolver;
use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Non-blocking IP geolocation lookup with TTL cache and bounded in-flight deduplication.
 */
final class IpLookupService
{
    public const MAX_IN_FLIGHT = 256;

    /** @var array<string, PromiseInterface<array>> */
    private array $inFlight = [];

    public function __construct(
        private readonly Browser $browser,
        private readonly ?JsonStateStore $stateStore = null,
        private readonly int $ttlSeconds = 604800,
    ) {
    }

    /**
     * Async lookup via React\Http\Browser, updating `$cache` and persisting lazily.
     *
     * @param  array<string, array> $cache
     * @return PromiseInterface<array>
     */
    public function resolveAsync(string $ip, array &$cache): PromiseInterface
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return resolve([]);
        }

        $now = time();
        if (isset($cache[$ip]['timestamp']) && ($now - (int) $cache[$ip]['timestamp']) <= $this->ttlSeconds) {
            return resolve($cache[$ip]);
        }

        if (isset($this->inFlight[$ip])) {
            return $this->inFlight[$ip];
        }

        if (count($this->inFlight) >= self::MAX_IN_FLIGHT) {
            return resolve([]);
        }

        $url = 'http://ip-api.com/json/' . rawurlencode($ip) . '?fields=21757750';
        $promise = $this->browser
            ->withTimeout(5.0)
            ->withRejectErrorResponse(false)
            ->get($url)
            ->then(
                function (ResponseInterface $response) use ($ip, &$cache): array {
                    unset($this->inFlight[$ip]);
                    $parsed = $response->getStatusCode() === 200
                        ? IPToCountryResolver::parseResponse((string) $response->getBody())
                        : [];
                    $parsed['timestamp'] = time();
                    $cache[$ip] = $parsed;
                    $this->stateStore?->save('ip_data.json', $cache, false);

                    return $parsed;
                },
                function () use ($ip, &$cache): array {
                    unset($this->inFlight[$ip]);
                    $entry = ['timestamp' => time()];
                    $cache[$ip] = $entry;

                    return $entry;
                }
            );

        return $this->inFlight[$ip] = $promise;
    }

    public function inFlightCount(): int
    {
        return count($this->inFlight);
    }
}
