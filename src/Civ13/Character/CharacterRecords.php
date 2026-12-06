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

namespace Civ13\Character;

use Civ13\Async\FileReader;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Reads a player's character sheets from the region group's shared records
 * (`<group root>/shared-records/players/<k>/<ckey>.json`), which the coordinator
 * publishes on the host. Read-only and offline: no land is asked or woken.
 * Files are read through FileReader, so the event loop keeps running.
 *
 * Lands write two record kinds per slot when a character sleeps in their bed
 * (Civ13 character_summary.dm, character_portraits.dm). Only the newest
 * unrevoked record of each kind per slot counts, and every field is checked
 * again here before it is shown.
 */
final class CharacterRecords
{
    public const DIR = 'shared-records';
    private const MAX_BYTES = 8388608;
    private const MAX_TEXT = 400;
    /** Flavour text characters the game keeps on a sheet (CHARACTER_SUMMARY_FLAVOR_MAX). */
    private const MAX_FLAVOR = 1200;
    /** Items and examine text characters the game keeps on an equipment record. */
    private const MAX_ITEMS = 16;
    private const MAX_ITEM_TEXT = 600;
    /** Slot names the game writes (character_equipment_slot()). */
    public const ITEM_SLOTS = ['head', 'suit', 'clothing', 'back', 'shoulder', 'left hand', 'right hand', 'belt', 'id', 'hands', 'feet', 'face', 'ear', 'worn'];
    public const MAX_SLOTS = 25;

    /** The group root from a shard group file, or null. @return PromiseInterface<?string> */
    public static function root(string $groupFile): PromiseInterface
    {
        if ($groupFile === '') {
            return resolve(null);
        }

        return FileReader::json($groupFile, 1048576)->then(
            fn ($group) => is_array($group) && is_string($group['root'] ?? null) && $group['root'] !== '' ? rtrim($group['root'], '/\\') : null
        );
    }

    /** The ckey a Discord-login account (`d:<id>`) belongs to, from the shared index, or null. @return PromiseInterface<?string> */
    public static function accountCkey(string $root, string $discordId): PromiseInterface
    {
        if (! preg_match('/^\d{17,20}$/D', $discordId)) {
            return resolve(null);
        }

        return FileReader::json($root.'/'.self::DIR.'/index.json', self::MAX_BYTES)->then(function ($index) use ($discordId) {
            $ckey = is_array($index) && is_array($index['accounts'] ?? null) ? ($index['accounts']["d:$discordId"] ?? null) : null;

            return is_string($ckey) && self::validCkey($ckey) ? $ckey : null;
        });
    }

    public static function validCkey(string $ckey): bool
    {
        return preg_match('/^[a-z0-9]{1,64}$/D', $ckey) === 1;
    }

    /**
     * Slot => array{summary: ?array, portraits: ?array}, newest saved first.
     *
     * @return PromiseInterface<array<int, array{summary: ?array, portraits: ?array}>>
     */
    public static function slots(string $root, string $ckey): PromiseInterface
    {
        if (! self::validCkey($ckey)) {
            return resolve([]);
        }

        return FileReader::json($root.'/'.self::DIR.'/players/'.$ckey[0].'/'.$ckey.'.json', self::MAX_BYTES)->then(fn ($records) => self::slotsFrom($records));
    }

    /**
     * The slots in one decoded player file.
     *
     * @return array<int, array{summary: ?array, portraits: ?array}>
     */
    public static function slotsFrom(mixed $records): array
    {
        if (is_array($records) && isset($records['records']) && is_array($records['records'])) {
            $records = $records['records'];
        }
        if (! is_array($records)) {
            return [];
        }
        $latest = [];
        foreach ($records as $record) {
            if (! is_array($record) || ! empty($record['revoked']) || ! in_array($record['kind'] ?? null, ['character_summary', 'character_portraits', 'character_equipment'], true)) {
                continue;
            }
            $body = $record['body'] ?? null;
            $slot = is_array($body) ? ($body['slot'] ?? null) : null;
            if (! is_int($slot) || $slot < 1 || $slot > 99) {
                continue;
            }
            $at = self::unix($record['at'] ?? null);
            $kind = $record['kind'];
            if (! isset($latest[$slot][$kind]) || self::after($at, $latest[$slot][$kind]['at'])) {
                $latest[$slot][$kind] = ['at' => $at, 'body' => $body];
            }
        }
        $out = [];
        foreach ($latest as $slot => $kinds) {
            $summary = isset($kinds['character_summary']) ? self::summary($kinds['character_summary']['body'], $kinds['character_summary']['at']) : null;
            $portraits = isset($kinds['character_portraits']) ? self::portraits($kinds['character_portraits']['body']) : null;
            $equipment = isset($kinds['character_equipment']) ? self::equipment($kinds['character_equipment']['body']) : null;
            if ($summary || $portraits) {
                $out[$slot] = ['summary' => $summary, 'portraits' => $portraits, 'equipment' => $equipment];
            }
        }
        uasort($out, fn (array $a, array $b) => self::after($b['summary']['at'] ?? '', $a['summary']['at'] ?? '') ? 1 : (self::after($a['summary']['at'] ?? '', $b['summary']['at'] ?? '') ? -1 : 0));

        return array_slice($out, 0, self::MAX_SLOTS, true);
    }

    /** A character sheet with every field checked; text is plain (not escaped). */
    public static function summary(array $body, string $at): array
    {
        $out = ['at' => $at];
        foreach (['name', 'land', 'faction', 'sign', 'sign_text', 'region'] as $field) {
            $value = $body[$field] ?? null;
            $out[$field] = is_string($value) && $value !== '' && mb_strlen($value) <= self::MAX_TEXT ? $value : null;
        }
        $flavor = $body['flavor'] ?? null;
        $out['flavor'] = is_string($flavor) && trim($flavor) !== '' && mb_strlen($flavor) <= self::MAX_FLAVOR ? $flavor : null;
        $age = $body['age'] ?? null;
        $out['age'] = is_int($age) && $age >= 0 && $age < 1000 ? $age : null;
        $skills = [];
        foreach ((array) ($body['skills'] ?? []) as $name => $value) {
            if (is_string($name) && preg_match('/^[a-z_ ]{1,32}$/D', $name) && (is_int($value) || is_float($value)) && $value >= 0 && $value < 10000) {
                $skills[$name] = round((float) $value, 1);
            }
        }
        arsort($skills);
        $out['skills'] = $skills;
        $out['portrait'] = Portrait::validLegacy($body['portrait'] ?? null);

        return $out;
    }

    /**
     * Visible equipment with every item checked: slot, name and the examine
     * text an onlooker gets (Civ13 character_equipment.dm), or null.
     *
     * @return list<array{slot: string, name: string, text: string}>|null
     */
    public static function equipment(array $body): ?array
    {
        if (! is_array($body['items'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($body['items'] as $item) {
            if (count($out) >= self::MAX_ITEMS) {
                break;
            }
            $slot = is_array($item) ? ($item['slot'] ?? null) : null;
            $name = is_array($item) ? ($item['name'] ?? null) : null;
            $text = is_array($item) ? ($item['text'] ?? '') : null;
            if (! in_array($slot, self::ITEM_SLOTS, true) || ! is_string($name) || trim($name) === '' || mb_strlen($name) > 100 || ! is_string($text) || mb_strlen($text) > self::MAX_ITEM_TEXT) {
                continue;
            }
            $out[] = ['slot' => $slot, 'name' => $name, 'text' => $text];
        }

        return $out;
    }

    /** Four-facing portraits with every facing checked, or null. @return array<string, array{0: string, 1: string}>|null */
    public static function portraits(array $body): ?array
    {
        if (($body['size'] ?? null) !== Portrait::SIZE || ! is_array($body['facings'] ?? null)) {
            return null;
        }
        $out = [];
        foreach (Portrait::FACINGS as $facing) {
            $valid = Portrait::valid($body['facings'][$facing] ?? null);
            if ($valid) {
                $out[$facing] = $valid;
            }
        }

        return $out ?: null;
    }

    /** "1795953600" digit strings, as the game stores unix times. */
    private static function unix(mixed $value): string
    {
        $value = is_int($value) ? (string) $value : $value;

        return is_string($value) && preg_match('/^\d{1,12}$/D', $value) ? ltrim($value, '0') : '';
    }

    private static function after(string $a, string $b): bool
    {
        return strlen($a) !== strlen($b) ? strlen($a) > strlen($b) : strcmp($a, $b) > 0;
    }
}
