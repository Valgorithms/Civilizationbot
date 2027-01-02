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

namespace Civ13\Command;

use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\PartInterface;

/**
 * Direct recursive object/array traversal for Discord Components V2 builders,
 * command schemas, and gateway payloads without JSON encode/decode round-trips.
 */
final class ComponentWalker
{
    private const int MAX_DEPTH = 32;

    /**
     * Characters of Text Display (`type === 10`) content in a MessageBuilder or component tree.
     */
    public static function textLength(mixed $node, int $depth = 0): int
    {
        if ($depth > self::MAX_DEPTH) {
            return 0;
        }
        if ($node instanceof TextDisplay) {
            return mb_strlen($node->getContent());
        }
        if ($node instanceof MessageBuilder) {
            $total = 0;
            foreach ($node->getComponents() as $child) {
                $total += self::textLength($child, $depth + 1);
            }

            return $total;
        }
        if (is_object($node)) {
            if (method_exists($node, 'getComponents')) {
                $total = 0;
                foreach ($node->getComponents() as $child) {
                    $total += self::textLength($child, $depth + 1);
                }

                return $total;
            }
            if ($node instanceof \JsonSerializable) {
                $node = $node->jsonSerialize();
            } else {
                $node = (array) $node;
            }
        }
        if (! is_array($node)) {
            return 0;
        }

        $total = (($node['type'] ?? null) === 10 && is_string($node['content'] ?? null))
            ? mb_strlen($node['content'])
            : 0;
        foreach ($node['components'] ?? [] as $child) {
            $total += self::textLength($child, $depth + 1);
        }

        return $total;
    }

    /**
     * Extracts a message's components as plain recursive arrays without JSON round-trips.
     *
     * @return list<array<string, mixed>>
     */
    public static function messageComponents(mixed $message): array
    {
        if ($message instanceof PartInterface) {
            $message = $message->getRawAttributes();
        }
        $components = is_array($message)
            ? ($message['components'] ?? null)
            : (is_object($message) ? ($message->components ?? null) : null);
        if ($components === null) {
            return [];
        }
        $tree = self::toArrayTree($components);

        return is_array($tree) ? array_values($tree) : [];
    }

    /**
     * Extracts a nested array field from a raw object/array structure.
     *
     * @return array<mixed>
     */
    public static function field(mixed $raw, ?string $key): array
    {
        if (is_object($raw)) {
            $raw = self::toArrayTree($raw);
        }
        if (! is_array($raw)) {
            return [];
        }
        if ($key === null) {
            return $raw;
        }

        return is_array($raw[$key] ?? null) ? $raw[$key] : [];
    }

    /**
     * Recursively converts objects (`PartInterface`, `JsonSerializable`, `stdClass`, `Traversable`)
     * into plain PHP arrays without encoding/decoding JSON.
     */
    public static function toArrayTree(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH || is_scalar($value) || $value === null) {
            return $value;
        }
        if ($value instanceof \JsonSerializable) {
            $value = $value->jsonSerialize();
        } elseif ($value instanceof PartInterface) {
            $value = $value->getRawAttributes();
        } elseif ($value instanceof \Traversable) {
            $value = iterator_to_array($value);
        } elseif (is_object($value)) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return $value;
        }

        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = self::toArrayTree($v, $depth + 1);
        }

        return $out;
    }
}
