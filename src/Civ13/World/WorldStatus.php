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

namespace Civ13\World;

use Civ13\Async\FileReader;
use React\Promise\PromiseInterface;

/**
 * The public state of a region group's lands and oceans, read from the status
 * snapshot the host service writes every few seconds
 * (`<group root>/launcher-host-status.json`, Civ13 gaia_host.py). Reading it
 * never contacts or wakes a world, and the file is read through FileReader so
 * the event loop keeps running.
 *
 * Only what the game's own public World Overview shows is kept (Civ13
 * region_gateway_overview.dm): lands and oceans, whether each is online,
 * player counts and epoch while online, the season and local time, and each
 * land's settlement stage. Ports, errors, operations, admin names and other
 * world kinds are dropped here, before anything reaches a card.
 */
final class WorldStatus
{
    public const FILE = 'launcher-host-status.json';
    /** Older snapshots read as Unknown, like the game's public overview. */
    public const MAX_AGE = 120;
    private const MAX_BYTES = 8388608;
    /** Two select-menu pages on the overview; every kept region can also be named in /civ world region. */
    public const MAX_REGIONS = 50;
    private const KINDS = ['SURFACE' => 'Land', 'OCEANIC' => 'Ocean'];
    private const STATES = ['awake' => 'Online', 'asleep' => 'Asleep', 'cold' => 'Asleep', 'stopped' => 'Offline'];
    private const STAGES = ['MAINLAND' => 'Mainland', 'CLOSED' => 'Unexplored', 'FRONTIER' => 'Frontier', 'COLONY' => 'Colonised', 'OPEN' => 'Settled'];
    private const SEASONS = ['SPRING' => 'Spring', 'SUMMER' => 'Summer', 'FALL' => 'Autumn', 'WINTER' => 'Winter', 'Wet Season' => 'Wet season', 'Dry Season' => 'Dry season'];
    private const PHASES = ['Early Morning', 'Morning', 'Midday', 'Afternoon', 'Evening', 'Night'];
    private const EPOCHS = ['5000 B.C.', '313 B.C.', '1013', '1713', '1873', '1903', '1943', '1969', '2013', '2026'];

    /**
     * The lands and oceans, in the group's order, or null when there is no
     * readable snapshot.
     *
     * @return PromiseInterface<?array{sampled_at: int, fresh: bool, mainland: ?string, regions: array<string, array{id: string, name: string, kind: string, state: string, players: ?int, epoch: ?string, season: ?string, clock: ?string, phase: ?string, stage: ?string, paused: bool}>}>
     */
    public static function read(string $root, ?int $now = null): PromiseInterface
    {
        return FileReader::json(rtrim($root, '/\\').'/'.self::FILE, self::MAX_BYTES)
            ->then(fn ($snapshot) => self::parse($snapshot, $now ?? time()));
    }

    /** The same, from an already decoded snapshot. */
    public static function parse(mixed $snapshot, int $now): ?array
    {
        $status = is_array($snapshot) ? ($snapshot['status'] ?? null) : null;
        $sampled = is_array($snapshot) ? ($snapshot['sampled_at'] ?? null) : null;
        if (! is_array($snapshot) || ($snapshot['schema'] ?? null) !== 1 || ! is_int($sampled) || ! is_array($status) || ! is_array($status['regions'] ?? null)) {
            return null;
        }
        $fresh = $sampled <= $now + 60 && $now - $sampled <= self::MAX_AGE;
        $regions = [];
        foreach ($status['regions'] as $id => $entry) {
            if (! is_string($id) || ! self::validId($id) || ! is_array($entry) || ! is_string($entry['kind'] ?? null) || ! isset(self::KINDS[$entry['kind']])) {
                continue;
            }
            $name = self::text($entry['name'] ?? null);
            if ($name === null) {
                continue;
            }
            $regions[$id] = self::region($id, $name, $entry, $fresh);
            if (count($regions) >= self::MAX_REGIONS) {
                break;
            }
        }
        $mainland = is_string($status['mainland'] ?? null) && isset($regions[$status['mainland']]) ? $status['mainland'] : null;

        return ['sampled_at' => $sampled, 'fresh' => $fresh, 'mainland' => $mainland, 'regions' => $regions];
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[a-z0-9_-]{1,24}$/D', $id) === 1;
    }

    /**
     * The region a player typed: its id or its name, ignoring case.
     *
     * @param array<string, array{name: string}> $regions
     */
    public static function find(array $regions, string $wanted): ?string
    {
        $wanted = mb_strtolower(trim($wanted));
        if (isset($regions[$wanted])) {
            return $wanted;
        }
        foreach ($regions as $id => $region) {
            if (mb_strtolower($region['name']) === $wanted) {
                return $id;
            }
        }

        return null;
    }

    private static function region(string $id, string $name, array $entry, bool $fresh): array
    {
        $kind = self::KINDS[$entry['kind']];
        $state = ! $fresh ? 'Unknown' : (empty($entry['keep_down']) ? (is_string($entry['state'] ?? null) ? (self::STATES[$entry['state']] ?? 'Unknown') : 'Unknown') : 'Offline');
        $view = $state === 'Online' && is_array($entry['region_view'] ?? null) && ! isset($entry['region_view']['error']) ? $entry['region_view'] : [];
        $players = $view['players'] ?? null;
        $epoch = $view['epoch']['ordinal'] ?? null;
        $calendar = is_array($view['calendar'] ?? null) ? $view['calendar'] : [];
        $season = is_string($calendar['season'] ?? null) ? (self::SEASONS[$calendar['season']] ?? null) : null; // string keys only
        $clock = is_string($calendar['clock'] ?? null) && preg_match('/^\d\d:\d\d [AP]M$/D', $calendar['clock']) ? ltrim($calendar['clock'], '0') : null;
        $phase = in_array($calendar['phase'] ?? null, self::PHASES, true) ? $calendar['phase'] : null;
        $land = $kind === 'Land' && is_array($entry['land'] ?? null) ? $entry['land'] : [];

        return [
            'id' => $id,
            'name' => $name,
            'kind' => $kind,
            'state' => $state,
            'players' => is_int($players) && $players >= 0 && $players <= 10000 ? $players : null,
            'epoch' => $kind === 'Land' && is_int($epoch) && isset(self::EPOCHS[$epoch]) ? self::EPOCHS[$epoch] : null,
            'season' => $season,
            'clock' => $clock,
            'phase' => $phase,
            'stage' => is_string($land['stage'] ?? null) ? (self::STAGES[$land['stage']] ?? null) : null,
            'paused' => ($land['paused'] ?? false) === true,
        ];
    }

    private static function text(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $value = trim(preg_replace('/\s+/u', ' ', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');

        return $value !== '' && mb_strlen($value) <= 64 ? $value : null;
    }
}
