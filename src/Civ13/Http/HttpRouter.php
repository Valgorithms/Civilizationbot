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
 * Fast HTTP route table using an O(1) hash map for exact routes and length-sorted prefix matching.
 */
final class HttpRouter
{
    /** @var list<string> */
    private const PREFIX_MODES = ['str_starts_with', 'prefix', 'wildcard'];

    /** @var array<string, array{callback: callable, whitelisted: bool, description: string}> */
    private array $exact = [];

    /** @var array<string, array{endpoint: string, callback: callable, whitelisted: bool, description: string}> */
    private array $prefixes = [];

    /** @var list<array{endpoint: string, callback: callable, matcher: callable, whitelisted: bool, description: string}> */
    private array $custom = [];

    private bool $prefixesSorted = true;

    public function add(string $endpoint, callable $callback, bool $whitelisted = false, string|callable|null $method = 'exact', string $description = ''): void
    {
        if ($method === 'exact') {
            unset($this->prefixes[$endpoint]);
            $this->removeCustom($endpoint);
            $this->exact[$endpoint] = [
                'callback' => $callback,
                'whitelisted' => $whitelisted,
                'description' => $description,
            ];

            return;
        }

        unset($this->exact[$endpoint]);
        if ($method === null || in_array($method, self::PREFIX_MODES, true) || ! is_callable($method)) {
            $this->removeCustom($endpoint);
            $this->prefixes[$endpoint] = [
                'endpoint' => $endpoint,
                'callback' => $callback,
                'whitelisted' => $whitelisted,
                'description' => $description,
            ];
            $this->prefixesSorted = false;

            return;
        }

        unset($this->prefixes[$endpoint]);
        $this->removeCustom($endpoint);
        $this->custom[] = [
            'endpoint' => $endpoint,
            'callback' => $callback,
            'matcher' => $method,
            'whitelisted' => $whitelisted,
            'description' => $description,
        ];
    }

    /**
     * @return array{callback: callable, endpoint: string, whitelisted: bool}|null
     */
    public function match(string $path): ?array
    {
        if (isset($this->exact[$path])) {
            $route = $this->exact[$path];

            return [
                'callback' => $route['callback'],
                'endpoint' => $path,
                'whitelisted' => $route['whitelisted'],
            ];
        }

        if ($this->prefixes !== []) {
            if (! $this->prefixesSorted) {
                uasort(
                    $this->prefixes,
                    static fn (array $a, array $b): int => strlen($b['endpoint']) <=> strlen($a['endpoint'])
                );
                $this->prefixesSorted = true;
            }

            foreach ($this->prefixes as $endpoint => $route) {
                if (str_starts_with($path, $endpoint)) {
                    return [
                        'callback' => $route['callback'],
                        'endpoint' => $endpoint,
                        'whitelisted' => $route['whitelisted'],
                    ];
                }
            }
        }

        foreach ($this->custom as $entry) {
            if (($entry['matcher'])($path, $entry['endpoint'])) {
                return [
                    'callback' => $entry['callback'],
                    'endpoint' => $entry['endpoint'],
                    'whitelisted' => $entry['whitelisted'],
                ];
            }
        }

        return null;
    }

    public function clear(): void
    {
        $this->exact = [];
        $this->prefixes = [];
        $this->custom = [];
        $this->prefixesSorted = true;
    }

    private function removeCustom(string $endpoint): void
    {
        if ($this->custom === []) {
            return;
        }
        $removed = false;
        foreach ($this->custom as $i => $entry) {
            if ($entry['endpoint'] === $endpoint) {
                unset($this->custom[$i]);
                $removed = true;
            }
        }
        if ($removed) {
            $this->custom = array_values($this->custom);
        }
    }
}
