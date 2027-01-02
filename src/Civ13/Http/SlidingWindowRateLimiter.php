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

/**
 * O(1) amortized per-endpoint, per-IP sliding-window rate limiter with bounded IP cardinality.
 *
 * Replaces flat-array `array_filter()` scans across all tracked IPs with per-IP monotonic
 * timestamp queues pruned incrementally on access plus bounded oldest-IP eviction.
 */
final class SlidingWindowRateLimiter
{
    public const int DEFAULT_MAX_IPS_PER_ENDPOINT = 8192;
    private const int SWEEP_BATCH_SIZE = 32;

    /** @var array<string, array{limit: int, window: int}> */
    private array $limits = [];

    /** @var array<string, array<string, array{0: int, 1: list<int>}>> [$endpoint][$ip] = [headIndex, timestamps] */
    private array $buckets = [];

    public function __construct(
        private readonly int $maxIpsPerEndpoint = self::DEFAULT_MAX_IPS_PER_ENDPOINT,
    ) {
    }

    public function setLimit(string $endpoint, int $limit, int $window): void
    {
        $this->limits[$endpoint] = [
            'limit' => $limit,
            'window' => $window,
        ];
        $this->buckets[$endpoint] = [];
    }

    public function hasLimit(string $endpoint): bool
    {
        return isset($this->limits[$endpoint]);
    }

    public function reset(): void
    {
        $this->limits = [];
        $this->buckets = [];
    }

    public function record(string $endpoint, string $ip, ?int $now = null): void
    {
        if (! isset($this->limits[$endpoint])) {
            return;
        }

        $now ??= time();
        $window = $this->limits[$endpoint]['window'];
        $this->pruneIp($endpoint, $ip, $now, $window);

        if (! isset($this->buckets[$endpoint][$ip])) {
            $this->buckets[$endpoint][$ip] = [0, [$now]];
        } else {
            $this->buckets[$endpoint][$ip][1][] = $now;
        }

        if (count($this->buckets[$endpoint]) > $this->maxIpsPerEndpoint) {
            $this->sweepExpiredIps($endpoint, $now, $window);
        }
    }

    /**
     * Returns seconds remaining until `$ip`'s limit on `$endpoint` expires, or null if not limited.
     */
    public function getExpiration(string $endpoint, string $ip, ?int $now = null): ?int
    {
        if (! isset($this->limits[$endpoint])) {
            return null;
        }

        $now ??= time();
        $limit = $this->limits[$endpoint]['limit'];
        $window = $this->limits[$endpoint]['window'];
        $activeCount = $this->pruneIp($endpoint, $ip, $now, $window);

        if ($activeCount <= $limit) {
            return null;
        }

        $bucket = $this->buckets[$endpoint][$ip];
        $earliest = $bucket[1][$bucket[0]];

        return ($earliest + $window) - $now;
    }

    public function checkAndRecord(string $endpoint, string $ip, ?int $now = null): ?int
    {
        if (! isset($this->limits[$endpoint])) {
            return null;
        }

        $now ??= time();
        $this->record($endpoint, $ip, $now);

        return $this->getExpiration($endpoint, $ip, $now);
    }

    /**
     * Returns active (unexpired) tracked request count for `$endpoint` (or a specific `$ip`).
     */
    public function activeCount(string $endpoint, ?string $ip = null, ?int $now = null): int
    {
        if (! isset($this->limits[$endpoint])) {
            return 0;
        }

        $now ??= time();
        $window = $this->limits[$endpoint]['window'];

        if ($ip !== null) {
            return $this->pruneIp($endpoint, $ip, $now, $window);
        }

        $total = 0;
        foreach (array_keys($this->buckets[$endpoint] ?? []) as $trackedIp) {
            $total += $this->pruneIp($endpoint, (string) $trackedIp, $now, $window);
        }

        return $total;
    }

    /**
     * Seeds historical timestamps for testing/diagnostics without bypassing window ordering.
     *
     * @param list<int> $timestamps
     */
    public function seedTimestamps(string $endpoint, string $ip, array $timestamps): void
    {
        if (! isset($this->limits[$endpoint]) || $timestamps === []) {
            return;
        }

        sort($timestamps);
        $this->buckets[$endpoint][$ip] = [0, array_values($timestamps)];
    }

    private function pruneIp(string $endpoint, string $ip, int $now, int $window): int
    {
        if (! isset($this->buckets[$endpoint][$ip])) {
            return 0;
        }

        $head = $this->buckets[$endpoint][$ip][0];
        $list = &$this->buckets[$endpoint][$ip][1];
        $count = count($list);
        $cutoff = $now - $window;

        while ($head < $count && $list[$head] < $cutoff) {
            $head++;
        }

        if ($head >= $count) {
            unset($this->buckets[$endpoint][$ip]);

            return 0;
        }

        if ($head > 32 && ($head * 2) >= $count) {
            $list = array_slice($list, $head);
            $this->buckets[$endpoint][$ip][0] = 0;
        } else {
            $this->buckets[$endpoint][$ip][0] = $head;
        }

        return $count - $head;
    }

    private function sweepExpiredIps(string $endpoint, int $now, int $window): void
    {
        $cutoff = $now - $window;
        $checked = 0;

        foreach ($this->buckets[$endpoint] as $trackedIp => $bucket) {
            $list = $bucket[1];
            $latest = $list[count($list) - 1] ?? 0;
            if ($latest < $cutoff) {
                unset($this->buckets[$endpoint][$trackedIp]);
            }
            if (++$checked >= self::SWEEP_BATCH_SIZE) {
                break;
            }
        }

        while (count($this->buckets[$endpoint]) > $this->maxIpsPerEndpoint) {
            $oldestIp = array_key_first($this->buckets[$endpoint]);
            if ($oldestIp === null) {
                break;
            }
            unset($this->buckets[$endpoint][$oldestIp]);
        }
    }
}
