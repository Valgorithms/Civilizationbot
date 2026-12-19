<?php

declare(strict_types=1);

namespace Civ13;

/**
 * One host that runs one game at a time (Civ13 scripts/shard-group README, "One game at a time
 * (switch-game)"): civ13.com serves TDM or Fortress Mode. switch-game sets `keep_down` on every
 * region of the game it stops, so that game's worlds leave their last serverdata.txt behind,
 * frozen. These helpers read the group files so the bot can say a world is off on purpose and
 * watch the game that runs instead.
 */
final class GameGroupSwitch
{
    public const KEPT_DOWN = 'Kept down on purpose';

    /** The group file decoded, or null when missing, too large or malformed. A byte order mark is allowed. */
    public static function read(string $file): ?array
    {
        if ($file === '') {
            return null;
        }
        clearstatcache(true, $file);
        $bytes = @is_file($file) ? @file_get_contents($file, false, null, 0, 1048577) : false;
        $group = is_string($bytes) && strlen($bytes) <= 1048576 ? json_decode(str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes, true, 32) : null;

        return is_array($group) && is_string($group['root'] ?? null) && $group['root'] !== '' && is_array($group['regions'] ?? null) ? $group : null;
    }

    /** Change stamp of a group file, to re-read it only when it changes. */
    public static function stamp(string $file): string
    {
        if ($file === '') {
            return '';
        }
        clearstatcache(true, $file);

        return @filemtime($file).':'.@filesize($file);
    }

    /** @return list<array<string, mixed>> Regions with a plain id (the folder name under `root`). */
    public static function regions(array $group): array
    {
        $regions = [];
        foreach ($group['regions'] as $region) {
            if (is_array($region) && is_string($region['id'] ?? null) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $region['id']) === 1) {
                $regions[] = $region;
            }
        }

        return $regions;
    }

    public static function keptDown(array $region): bool
    {
        return ($region['keep_down'] ?? false) === true;
    }

    /** Every region is kept down: the host serves none of the group's worlds. */
    public static function dormant(array $group): bool
    {
        $regions = self::regions($group);
        foreach ($regions as $region) {
            if (! self::keptDown($region)) {
                return false;
            }
        }

        return $regions !== [];
    }

    /** The region with this id, or null. */
    public static function region(array $group, string $id): ?array
    {
        foreach (self::regions($group) as $region) {
            if ($region['id'] === $id) {
                return $region;
            }
        }

        return null;
    }

    /**
     * The world players enter a group through: its Fortress Mode lobby, else its gateway, else its
     * mainland (the `mainland` key, or the first region as shard_group.py defaults it).
     */
    public static function frontDoor(array $group): ?array
    {
        $regions = self::regions($group);
        foreach (['PS13_LOBBY', 'GATEWAY'] as $kind) {
            foreach ($regions as $region) {
                if (strtoupper((string) ($region['kind'] ?? '')) === $kind) {
                    return $region;
                }
            }
        }
        if (is_string($group['mainland'] ?? null) && ($mainland = self::region($group, $group['mainland'])) !== null) {
            return $mainland;
        }

        return $regions[0] ?? null;
    }

    /**
     * The folders of a group's regions (<root>/<id>): every region, or only those not kept down.
     *
     * @return list<string>
     */
    public static function directories(array $group, bool $awakeOnly = false): array
    {
        $root = rtrim($group['root'], '/\\');
        $directories = [];
        foreach (self::regions($group) as $region) {
            if (! $awakeOnly || ! self::keptDown($region)) {
                $directories[] = $root.'/'.$region['id'];
            }
        }

        return $directories;
    }

    /** The game a group runs: its `game` ("ps13" for Pocket Stronghold 13), else "civ13". */
    public static function game(array $group): string
    {
        return is_string($group['game'] ?? null) && $group['game'] !== '' ? $group['game'] : 'civ13';
    }

    /** Display name of a region: its `name`, else its id with a capital. */
    public static function name(array $region): string
    {
        return is_string($region['name'] ?? null) && trim($region['name']) !== '' ? trim($region['name']) : ucfirst($region['id']);
    }
}
