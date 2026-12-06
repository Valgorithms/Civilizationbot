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

use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Autocomplete suggestions for a character slot field, from the caller's own
 * character sheets (the shared records the character card reads). Slots the
 * records don't know yet are still offered by number, so a character who
 * hasn't slept in a bed yet can be picked.
 */
final class CharacterSlots
{
    public const FIRST = 1;
    public const LAST = 4;
    private const NAME = 100;

    /**
     * @param  null|callable(string): (array|PromiseInterface) $load Characters for a Discord user ID, as for the character card.
     * @return PromiseInterface<list<array{name: string, value: int}>>
     */
    public static function suggest(?callable $load, string $userId, string $typed): PromiseInterface
    {
        if ($load === null) {
            return resolve(self::choices([], $typed));
        }
        try {
            $found = resolve($load($userId));
        } catch (\Throwable) {
            $found = resolve([]);
        }

        return $found->then(
            fn ($found) => self::choices(is_array($found['slots'] ?? null) ? $found['slots'] : [], $typed),
            fn () => self::choices([], $typed) // not linked or no records: still offer the numbers
        );
    }

    /**
     * Slots 1 to 4, named from the sheets where known, filtered by what was typed
     * (a slot number or part of a name, land or faction).
     *
     * @param  array<int, array{summary: ?array}> $slots
     * @return list<array{name: string, value: int}>
     */
    public static function choices(array $slots, string $typed): array
    {
        $typed = mb_strtolower(trim($typed));
        $known = [];
        $unknown = [];
        for ($slot = self::FIRST; $slot <= self::LAST; ++$slot) {
            $summary = is_array($slots[$slot]['summary'] ?? null) ? $slots[$slot]['summary'] : null;
            $name = self::text($summary['name'] ?? null);
            $where = array_filter([self::text($summary['land'] ?? null), self::text($summary['faction'] ?? null)]);
            $label = $name !== null
                ? "Slot $slot: $name".($where ? ' ('.implode(', ', $where).')' : '')
                : "Slot $slot";
            if ($typed !== '' && (string) $slot !== $typed && ! str_contains(mb_strtolower($label), $typed)) {
                continue;
            }
            $choice = ['name' => mb_substr($label, 0, self::NAME), 'value' => $slot];
            $name !== null ? $known[] = $choice : $unknown[] = $choice;
        }

        return [...$known, ...$unknown];
    }

    /**
     * Suggestions Discord accepts: at most 25, names 1-100 characters, values
     * a string of at most 100 characters or a whole number.
     *
     * @return list<array{name: string, value: string|int}>
     */
    public static function clean(array $choices): array
    {
        $out = [];
        foreach ($choices as $choice) {
            $name = is_array($choice) ? trim((string) ($choice['name'] ?? '')) : '';
            $value = is_array($choice) ? ($choice['value'] ?? null) : null;
            if ($name === '' || ! (is_int($value) || (is_string($value) && $value !== '' && mb_strlen($value) <= 100))) {
                continue;
            }
            $out[] = ['name' => mb_substr($name, 0, self::NAME), 'value' => $value];
            if (count($out) === Completes::MAX) {
                break;
            }
        }

        return $out;
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value) ?? '');

        return $value === '' ? null : $value;
    }
}
