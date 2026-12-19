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

namespace Civ13;

/**
 * Pocket Stronghold 13's Fortress Mode fortresses, read from the lobby world's fortress store
 * (Pocket-Stronghold-13 dwarfs/code/modules/lobby/fortress_store.dm): one folder per fortress,
 * data/fortresses/<id>/fortress.json, and data/fortresses/hosting.json with the host's choices.
 * Read only; whitelists, join requests and bans are never shown.
 */
final class FortressDirectory
{
    /** The most fortresses read; a store this large is listed in part. */
    public const MAX_FORTRESSES = 200;
    private const MAX_BYTES = 262144;
    private const STATES = ['running', 'loading', 'queued', 'parked'];

    /**
     * The lobby's fortresses, running first, then starting, waiting in line (first come first served)
     * and asleep, or null when the lobby has no fortress store.
     *
     * @return array{fortresses: list<array{id: string, name: string, owner: string, state: string, public: bool, members: int, created: ?string, queue_number: int}>, max_running: ?int, allow_private: ?bool}|null
     */
    public static function read(string $lobbyDirectory): ?array
    {
        $root = rtrim($lobbyDirectory, '/\\').'/data/fortresses';
        if (! @is_dir($root)) {
            return null;
        }
        $fortresses = [];
        foreach (@scandir($root) ?: [] as $id) {
            if (count($fortresses) >= self::MAX_FORTRESSES) {
                break;
            }
            if (preg_match('/^[0-9a-f]{8}$/D', $id) !== 1) {
                continue;
            }
            $record = self::json("$root/$id/fortress.json");
            if ($record === null || ($record['id'] ?? null) !== $id || ! is_string($record['name'] ?? null) || trim($record['name']) === ''
                || ! is_string($record['owner'] ?? null) || ! in_array($record['state'] ?? null, self::STATES, true)) {
                continue;
            }
            $fortresses[] = [
                'id' => $id,
                'name' => trim($record['name']),
                'owner' => $record['owner'],
                'state' => $record['state'],
                'public' => ($record['public'] ?? true) !== false,
                'members' => is_array($record['members'] ?? null) ? count($record['members']) : 0,
                'created' => is_string($record['created'] ?? null) ? $record['created'] : null,
                'queue_number' => is_int($record['queue_number'] ?? null) ? $record['queue_number'] : 0,
            ];
        }
        usort($fortresses, static function (array $a, array $b): int {
            $order = array_search($a['state'], self::STATES, true) <=> array_search($b['state'], self::STATES, true);
            if ($order !== 0) {
                return $order;
            }

            return $a['state'] === 'queued' ? $a['queue_number'] <=> $b['queue_number'] : strcasecmp($a['name'], $b['name']);
        });
        $hosting = self::json("$root/hosting.json") ?? [];

        return [
            'fortresses' => $fortresses,
            'max_running' => is_int($hosting['max_running'] ?? null) ? $hosting['max_running'] : null,
            'allow_private' => is_bool($hosting['allow_private'] ?? null) ? $hosting['allow_private'] : null,
        ];
    }

    /** The list as Discord text, at most $limit characters. */
    public static function describe(array $directory, int $limit = 1900): string
    {
        $fortresses = $directory['fortresses'];
        if ($fortresses === []) {
            return 'No fortresses yet. Found one from the Fortress lobby: press Ready and choose Embark.';
        }
        $running = count(array_filter($fortresses, static fn (array $f): bool => $f['state'] === 'running'));
        $lines = [count($fortresses).' '.(count($fortresses) === 1 ? 'fortress' : 'fortresses').", {$running} running"
            .($directory['max_running'] !== null ? " (the host runs up to {$directory['max_running']} at once)" : '').':'];
        $place = 0;
        foreach ($fortresses as $index => $fortress) {
            $state = match ($fortress['state']) {
                'running' => 'running',
                'loading' => 'starting up',
                'queued' => 'waiting for a slot ('.self::ordinal(++$place).' in line)',
                default => 'asleep',
            };
            $line = '- **'.HttpServiceManager::plainGameText($fortress['name'], 80).'**: '.$state
                .', led by '.HttpServiceManager::plainGameText($fortress['owner'], 64)
                .', '.$fortress['members'].' '.($fortress['members'] === 1 ? 'member' : 'members')
                .($fortress['public'] ? '' : ', private');
            $rest = count($fortresses) - $index;
            if (mb_strlen(implode("\n", $lines)) + mb_strlen($line) + 40 > $limit) {
                $lines[] = "…and {$rest} more.";
                break;
            }
            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    private static function ordinal(int $n): string
    {
        $suffix = in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');

        return $n.$suffix;
    }

    private static function json(string $path): ?array
    {
        if (is_link($path) || ! @is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (! is_string($bytes) || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }
        $data = json_decode(str_starts_with($bytes, "\xEF\xBB\xBF") ? substr($bytes, 3) : $bytes, true, 32);

        return is_array($data) ? $data : null;
    }
}
