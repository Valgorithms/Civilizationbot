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
 *   civ:f:<key>:<v>    form submit for a command, run with value v
 *   civ:o:<key>:<v>    open a command's form; its submit runs with value v (a follow-up)
 *   civ:x:<key>        repost the private card this button is on in the channel, as it is
 *   civ:a:<key>:<v>    run a command privately with value v (buttons on a card)
 *   civ:v:<key>        run a command privately with the picked option as its value (selects)
 *   civ:p:<key>:<v>    run a command with value v and post the result in the channel (Share)
 */
final class CustomId
{
    public const PREFIX = 'civ:';
    public const MAX = 100;

    private static string $activePrefix = self::PREFIX;

    /** Normalize a command root name (e.g. `civ`, `cloud`) into its `custom_id` prefix (`civ:`, `cloud:`). */
    public static function prefixForRoot(string $root = Registry::ROOT): string
    {
        if (! preg_match('/^[a-z0-9_-]{1,16}$/D', $root)) {
            throw new \InvalidArgumentException("`$root` is not a valid CustomId command root.");
        }

        return $root.':';
    }

    /** Runs `$callback` with `CustomId` static builders scoped to `$prefix` (e.g. `cloud:`), restoring afterwards. */
    public static function withPrefix(string $prefix, callable $callback): mixed
    {
        if (! preg_match('/^[a-z0-9_-]{1,16}:$/D', $prefix)) {
            throw new \InvalidArgumentException("`$prefix` is not a valid CustomId prefix.");
        }
        $previous = self::$activePrefix;
        self::$activePrefix = $prefix;
        try {
            return $callback();
        } finally {
            self::$activePrefix = $previous;
        }
    }

    /** Currently active prefix during generation (`civ:` unless scoped via {@see withPrefix()}). */
    public static function activePrefix(): string
    {
        return self::$activePrefix;
    }

    public static function home(?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix).'h');
    }

    public static function select(?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix).'s');
    }

    public static function category(string $slug, int $page = 0, ?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix)."c:$slug:".max(0, $page));
    }

    public static function run(string $key, ?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix)."r:$key");
    }

    public static function form(string $key, ?string $value = null, ?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix)."f:$key".($value === null ? '' : ':'.self::value($value)));
    }

    /** A button that opens `$key`'s form; the submit runs the command with value `$value`. */
    public static function open(string $key, string $value, ?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix)."o:$key:".self::value($value));
    }

    /**
     * A button that posts the private card it sits on in the channel, without
     * running `$key` again. Buttons and `-# ` notes are left out of the copy.
     */
    public static function repost(string $key, ?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix)."x:$key");
    }

    public static function act(string $key, string $value, ?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix)."a:$key:".self::value($value));
    }

    /**
     * A select menu for `$key`. `$tag` tells two selects for the same command
     * apart, since ids must differ within one message; the command reads only
     * the picked value.
     */
    public static function pick(string $key, ?string $tag = null, ?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix)."v:$key".($tag === null ? '' : ':'.self::value($tag)));
    }

    public static function share(string $key, string $value, ?string $prefix = null): string
    {
        return self::check(($prefix ?? self::$activePrefix)."p:$key:".self::value($value));
    }

    /** Values in ids are short words: a slot number, a facing, a page. */
    public static function validValue(string $value): bool
    {
        return (bool) preg_match('/^[a-z0-9_-]{1,24}$/', $value);
    }

    /** A select option's value: never part of a custom id, so it may be longer. */
    public static function validPick(string $value): bool
    {
        return (bool) preg_match('/^[a-z0-9_-]{1,64}$/D', $value);
    }

    private static function value(string $value): string
    {
        if (! self::validValue($value)) {
            throw new \InvalidArgumentException("`$value` is not a valid custom_id value.");
        }

        return $value;
    }

    /**
     * @return array{kind: string, key?: string, category?: string, page?: int, value?: string}|null
     */
    public static function decode(string $custom_id, string $prefix = self::PREFIX): ?array
    {
        if (! preg_match('/^[a-z0-9_-]{1,16}:$/D', $prefix) || ! str_starts_with($custom_id, $prefix) || strlen($custom_id) > self::MAX) {
            return null;
        }
        $parts = explode(':', $custom_id);

        return match ($parts[1] ?? '') {
            'h' => count($parts) === 2 ? ['kind' => 'home'] : null,
            's' => count($parts) === 2 ? ['kind' => 'select'] : null,
            'c' => (count($parts) === 4 && self::slug($parts[2]) && ctype_digit($parts[3])) ? ['kind' => 'category', 'category' => $parts[2], 'page' => (int) $parts[3]] : null,
            'r' => (count($parts) === 3 && self::key($parts[2])) ? ['kind' => 'run', 'key' => $parts[2]] : null,
            'f' => (count($parts) === 3 && self::key($parts[2])) ? ['kind' => 'form', 'key' => $parts[2]]
                : ((count($parts) === 4 && self::key($parts[2]) && self::validValue($parts[3])) ? ['kind' => 'form', 'key' => $parts[2], 'value' => $parts[3]] : null),
            'o' => (count($parts) === 4 && self::key($parts[2]) && self::validValue($parts[3])) ? ['kind' => 'open', 'key' => $parts[2], 'value' => $parts[3]] : null,
            'x' => (count($parts) === 3 && self::key($parts[2])) ? ['kind' => 'repost', 'key' => $parts[2]] : null,
            'a' => (count($parts) === 4 && self::key($parts[2]) && self::validValue($parts[3])) ? ['kind' => 'act', 'key' => $parts[2], 'value' => $parts[3]] : null,
            'v' => ((count($parts) === 3 || (count($parts) === 4 && self::validValue($parts[3]))) && self::key($parts[2])) ? ['kind' => 'pick', 'key' => $parts[2]] : null,
            'p' => (count($parts) === 4 && self::key($parts[2]) && self::validValue($parts[3])) ? ['kind' => 'share', 'key' => $parts[2], 'value' => $parts[3]] : null,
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
