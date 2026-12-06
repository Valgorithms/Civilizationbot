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

/**
 * Stable `custom_id` values for hub components. They carry everything the
 * router needs, so buttons on old messages still work after a restart.
 *
 *   civ:h              hub home
 *   civ:s              category select (value = category slug)
 *   civ:c:<cat>:<page> category page
 *   civ:r:<key>        run a command, or open its form
 *   civ:f:<key>        form submit for a command
 */
final class CustomId
{
    public const PREFIX = 'civ:';
    public const MAX = 100;

    public static function home(): string
    {
        return 'civ:h';
    }

    public static function select(): string
    {
        return 'civ:s';
    }

    public static function category(string $slug, int $page = 0): string
    {
        return self::check("civ:c:$slug:".max(0, $page));
    }

    public static function run(string $key): string
    {
        return self::check("civ:r:$key");
    }

    public static function form(string $key): string
    {
        return self::check("civ:f:$key");
    }

    /**
     * @return array{kind: string, key?: string, category?: string, page?: int}|null
     */
    public static function decode(string $custom_id): ?array
    {
        if (! str_starts_with($custom_id, self::PREFIX) || strlen($custom_id) > self::MAX) {
            return null;
        }
        $parts = explode(':', $custom_id);

        return match ($parts[1] ?? '') {
            'h' => count($parts) === 2 ? ['kind' => 'home'] : null,
            's' => count($parts) === 2 ? ['kind' => 'select'] : null,
            'c' => (count($parts) === 4 && self::slug($parts[2]) && ctype_digit($parts[3])) ? ['kind' => 'category', 'category' => $parts[2], 'page' => (int) $parts[3]] : null,
            'r' => (count($parts) === 3 && self::key($parts[2])) ? ['kind' => 'run', 'key' => $parts[2]] : null,
            'f' => (count($parts) === 3 && self::key($parts[2])) ? ['kind' => 'form', 'key' => $parts[2]] : null,
            default => null,
        };
    }

    private static function slug(string $value): bool
    {
        return (bool) preg_match('/^[a-z0-9-]{1,32}$/', $value);
    }

    private static function key(string $value): bool
    {
        return (bool) preg_match('/^[a-z0-9_-]{1,32}(\.[a-z0-9_-]{1,32}){0,2}$/', $value);
    }

    private static function check(string $id): string
    {
        if (strlen($id) > self::MAX) {
            throw new \LengthException("custom_id `$id` is longer than ".self::MAX.' characters.');
        }

        return $id;
    }
}
