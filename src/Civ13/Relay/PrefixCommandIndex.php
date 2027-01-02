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

namespace Civ13\Relay;

/**
 * O(1) exact + bucketed prefix command index for {@see \Civ13\MessageHandler}.
 *
 * Exact commands are resolved in O(1) via hash lookup; `str_starts_with` commands
 * are bucketed by first byte (preserving longest-first ordering) so unmatched
 * messages scan only a tiny candidate bucket instead of all registered commands.
 */
final class PrefixCommandIndex
{
    /** @var list<string> */
    private const PREFIX_MODES = ['str_starts_with', 'prefix', 'wildcard'];

    /** @var array<string, true> */
    private array $exactEndpoints = [];

    /** @var array<string, list<string>> First character => longest-first ordered endpoints */
    private array $prefixBuckets = [];

    /** @var list<string> Empty-prefix or fallback endpoints */
    private array $wildcardPrefixes = [];

    /** @var list<string> Endpoints with custom callable matchers, in registration order */
    private array $callableEndpoints = [];

    private int $indexedCount = -1;
    private string $indexedSignature = '';

    /**
     * @param array<int|string, callable>        $handlers
     * @param array<int|string, string|callable> $matchMethods
     */
    public function rebuild(array $handlers, array $matchMethods): void
    {
        $this->exactEndpoints = [];
        $this->prefixBuckets = [];
        $this->wildcardPrefixes = [];
        $this->callableEndpoints = [];

        $prefixCandidates = [];
        foreach ($handlers as $endpoint => $callback) {
            if (! isset($matchMethods[$endpoint])) {
                continue;
            }
            $endpointStr = (string) $endpoint;
            $method = $matchMethods[$endpoint];
            if ($method === 'exact') {
                $this->exactEndpoints[$endpointStr] = true;
                continue;
            }
            if (in_array($method, self::PREFIX_MODES, true) || ! is_callable($method)) {
                $prefixCandidates[] = $endpointStr;
                continue;
            }
            $this->callableEndpoints[] = $endpointStr;
        }

        // Preserve longest-first precedence inside every prefix bucket.
        usort($prefixCandidates, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($prefixCandidates as $endpointStr) {
            if ($endpointStr === '') {
                $this->wildcardPrefixes[] = $endpointStr;
            } else {
                $this->prefixBuckets[$endpointStr[0]][] = $endpointStr;
            }
        }

        $this->indexedCount = count($handlers);
        $this->indexedSignature = self::signature($handlers);
    }

    /**
     * Detects external mutations to `$handlers` (e.g. ReflectionProperty overrides in tests).
     *
     * @param array<int|string, callable> $handlers
     */
    public function needsRebuild(array $handlers): bool
    {
        if (count($handlers) !== $this->indexedCount) {
            return true;
        }

        return self::signature($handlers) !== $this->indexedSignature;
    }

    /**
     * @param array<int|string, string|callable> $matchMethods
     */
    public function match(string $contentLower, array $matchMethods): ?string
    {
        if ($contentLower !== '' && isset($this->exactEndpoints[$contentLower])) {
            return $contentLower;
        }

        if ($contentLower !== '' && isset($this->prefixBuckets[$contentLower[0]])) {
            foreach ($this->prefixBuckets[$contentLower[0]] as $endpoint) {
                if (str_starts_with($contentLower, $endpoint)) {
                    return $endpoint;
                }
            }
        }

        foreach ($this->wildcardPrefixes as $endpoint) {
            if (str_starts_with($contentLower, $endpoint)) {
                return $endpoint;
            }
        }

        foreach ($this->callableEndpoints as $endpoint) {
            $method = $matchMethods[$endpoint] ?? null;
            if (is_callable($method) && $method($contentLower, $endpoint)) {
                return $endpoint;
            }
        }

        return null;
    }

    /**
     * @param array<int|string, mixed> $handlers
     */
    private static function signature(array $handlers): string
    {
        if ($handlers === []) {
            return '';
        }
        $first = (string) array_key_first($handlers);
        $last = (string) array_key_last($handlers);

        return $first . "\0" . $last;
    }
}
