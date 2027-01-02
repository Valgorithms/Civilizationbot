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

use Civ13\Civ13;
use Civ13\HostedVerificationSnapshot;
use Civ13\HostedVerificationSource;
use Civ13\PortableProfile;
use Civ13\Verifier;
use Discord\Helpers\Collection;
use Discord\Helpers\CollectionInterface;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;

/**
 * Manages hosted read-only verification snapshots, authenticated fetchers,
 * display-only fallback caching, and bounded retry scheduling.
 */
final class HostedVerifierHelper
{
    public const DISPLAY_CACHE_FILE = 'hosted_verified_cache.json';
    public const HOSTED_RETRY_SECONDS = [30, 60, 120, 300];

    private ?\Closure $transportFetch = null;
    private ?LoopInterface $transportLoop = null;
    private ?CollectionInterface $displayCache = null;
    private ?string $displayCacheHash = null;
    private int $retryAttempt = 0;

    public function __construct(
        private HostedVerificationSnapshot $snapshot,
        private readonly string $verifyUrl,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function setSnapshot(HostedVerificationSnapshot $snapshot): void
    {
        $this->snapshot = $snapshot;
    }

    public function status(): array
    {
        return $this->snapshot->status();
    }

    public function records(): array
    {
        return $this->snapshot->records();
    }

    public function accessAuthority(array $records): bool
    {
        return $this->snapshot->accessAuthority($records, $this->verifyUrl);
    }

    public function hasDisplayCache(): bool
    {
        return $this->displayCache !== null;
    }

    public function getDisplayCache(): ?CollectionInterface
    {
        return $this->displayCache;
    }

    public function cachedDisplayItem(string $discrim, mixed $key): ?array
    {
        $item = $this->displayCache?->get($discrim, $key);

        return is_array($item) ? $item : null;
    }

    public function setDisplayCache(?CollectionInterface $cache): void
    {
        $this->displayCache = $cache;
    }

    public function loadDisplayCache(Civ13 $civ13): void
    {
        try {
            $path = $civ13->filecache_path ?? null;
            if (! is_string($path) || ! is_file($path . self::DISPLAY_CACHE_FILE)) {
                return;
            }
            $saved = $civ13->VarLoad(self::DISPLAY_CACHE_FILE);
            if (! is_array($saved)) {
                return;
            }
            $records = HostedVerificationSource::validate(json_encode(array_values($saved), JSON_THROW_ON_ERROR));
            $this->displayCache = new Collection($records, 'discord');
            $this->displayCacheHash = hash('sha256', json_encode($records, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            $this->displayCache = null;
            try {
                $this->logger->warning('Cached hosted verification list could not be loaded; waiting for the hosted list');
            } catch (\Throwable) {
            }
        }
    }

    public function saveDisplayCache(Civ13 $civ13, array $records): void
    {
        try {
            $this->displayCache = new Collection($records, 'discord');
            $hash = hash('sha256', json_encode($records, JSON_THROW_ON_ERROR));
            if ($hash === $this->displayCacheHash) {
                return;
            }
            if ($civ13->VarSave(self::DISPLAY_CACHE_FILE, $records)) {
                $this->displayCacheHash = $hash;
            }
        } catch (\Throwable) {
            try {
                $this->logger->warning('Hosted verification cache could not be saved');
            } catch (\Throwable) {
            }
        }
    }

    public function refresh(LoopInterface $loop, Browser $browser): PromiseInterface
    {
        return $this->snapshot->refresh(fn (): PromiseInterface => PortableProfile::hostedVerificationUrl($this->verifyUrl, true)
            ? $this->refreshAuthenticated($loop)
            : HostedVerificationSource::fetch($browser));
    }

    /**
     * @param array<string, TimerInterface> &$timers
     */
    public function refreshAndApply(
        Verifier $verifier,
        Civ13 $civ13,
        CollectionInterface &$verified,
        ?CollectionInterface &$displayCache,
        ?VerifierIndex $index,
        array &$timers,
        callable $onRetry,
        ?LoggerInterface $logger = null,
    ): PromiseInterface {
        $log = $logger ?? $this->logger;

        return $this->refresh($civ13->loop, $civ13->browser)->then(function (array $status) use ($verifier, $civ13, &$verified, &$displayCache, $index, &$timers, $onRetry, $log): array {
            $verified = new Collection($this->snapshot->records(), 'discord');
            $index?->invalidate();
            $civ13->verifier_online = $status['available'];
            if ($status['available'] === true) {
                $this->saveDisplayCache($civ13, $this->snapshot->records());
                $displayCache = $this->displayCache;
            }
            if ($status['available'] === true && ($status['coalesced'] ?? true) === false) {
                try {
                    $civ13->hostedVerificationRefreshed($verifier);
                } catch (\Throwable) {
                    try {
                        $log->warning('Admin file synchronization notification failed');
                    } catch (\Throwable) {
                    }
                }
            }
            $log->info('Hosted verification refresh', $status);
            if (($status['coalesced'] ?? true) === false) {
                try {
                    $status['available'] === true
                        ? $this->resetRetry($civ13->loop, $timers)
                        : $this->scheduleRetry($civ13->loop, $timers, $onRetry);
                } catch (\Throwable) {
                    try {
                        $log->warning('Hosted verification retry could not be scheduled');
                    } catch (\Throwable) {
                    }
                }
            }

            return $status;
        });
    }

    /**
     * @param array<string, TimerInterface> &$timers
     */
    public function scheduleRetry(LoopInterface $loop, array &$timers, callable $onRetry): void
    {
        if (isset($timers['hosted_retry'])) {
            return;
        }
        $delays = self::HOSTED_RETRY_SECONDS;
        $delay = $delays[min($this->retryAttempt, count($delays) - 1)];
        $this->retryAttempt++;
        $timers['hosted_retry'] = $loop->addTimer($delay, function () use (&$timers, $onRetry): void {
            unset($timers['hosted_retry']);
            try {
                $onRetry();
            } catch (\Throwable) {
                try {
                    $this->logger->warning('Hosted verification retry failed to start');
                } catch (\Throwable) {
                }
            }
        });
    }

    /**
     * @param array<string, TimerInterface> &$timers
     */
    public function resetRetry(LoopInterface $loop, array &$timers): void
    {
        $this->retryAttempt = 0;
        if (isset($timers['hosted_retry'])) {
            $loop->cancelTimer($timers['hosted_retry']);
            unset($timers['hosted_retry']);
        }
    }

    public function clearTransport(): void
    {
        $this->transportFetch = null;
        $this->transportLoop = null;
    }

    private function refreshAuthenticated(LoopInterface $loop): PromiseInterface
    {
        if ($this->transportFetch === null) {
            $this->transportLoop = $loop;
            $this->transportFetch = HostedVerificationSource::authenticatedFetcher($loop, $this->verifyUrl);
        }
        if ($this->transportLoop !== $loop) {
            throw new \LogicException('Recreate the verifier after event-loop replacement');
        }

        return ($this->transportFetch)();
    }
}
