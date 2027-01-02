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

use Discord\Builders\Components\TextDisplay;
use Discord\Parts\Embed\Embed;

/**
 * Direct object/array traversal for Discord CV2 components and Embeds
 * without `json_decode(json_encode(...))` round-trips.
 */
final class ComponentTextHelper
{
    public static function textLength(mixed $node): int
    {
        if ($node instanceof TextDisplay) {
            return mb_strlen($node->getContent());
        }

        if (is_object($node)) {
            if (method_exists($node, 'getComponents')) {
                $total = 0;
                foreach ($node->getComponents() as $child) {
                    $total += self::textLength($child);
                }

                return $total;
            }
            if (method_exists($node, 'jsonSerialize')) {
                $node = $node->jsonSerialize();
            } else {
                return 0;
            }
        }

        if (! is_array($node)) {
            return 0;
        }

        $total = (($node['type'] ?? 0) === 10 && is_string($node['content'] ?? null))
            ? mb_strlen($node['content'])
            : 0;
        foreach ($node['components'] ?? [] as $child) {
            $total += self::textLength($child);
        }

        return $total;
    }

    /**
     * @return array{title: ?string, fields: list<array{name: string, value: string}>}
     */
    public static function extractEmbedSummary(object $embed): array
    {
        if ($embed instanceof Embed) {
            $fields = [];
            foreach ($embed->fields ?? [] as $field) {
                $fields[] = [
                    'name' => (string) ($field->name ?? $field['name'] ?? ''),
                    'value' => (string) ($field->value ?? $field['value'] ?? ''),
                ];
            }

            return [
                'title' => isset($embed->title) ? (string) $embed->title : null,
                'fields' => $fields,
            ];
        }

        if (method_exists($embed, 'jsonSerialize')) {
            $data = $embed->jsonSerialize();
            if (is_array($data)) {
                $fields = [];
                foreach ($data['fields'] ?? [] as $field) {
                    $f = is_object($field) && method_exists($field, 'jsonSerialize') ? $field->jsonSerialize() : (array) $field;
                    $fields[] = [
                        'name' => (string) ($f['name'] ?? ''),
                        'value' => (string) ($f['value'] ?? ''),
                    ];
                }

                return [
                    'title' => isset($data['title']) ? (string) $data['title'] : null,
                    'fields' => $fields,
                ];
            }
        }

        return ['title' => null, 'fields' => []];
    }
}
