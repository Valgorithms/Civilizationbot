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

namespace Civ13\Player;

use Discord\Helpers\Collection;
use Psr\Log\LoggerInterface;

/**
 * Single-pass, mtime/size-cached index over server `playerlogs.txt` and `bans.txt` files.
 * Provides O(1) ckey/IP/CID adjacency lookups, seen-ckey checks, and Collection exports.
 */
final class LogIndex
{
    public const PLAYERLOGS_REL = '/SQL/playerlogs.txt';
    public const BANS_REL = '/SQL/bans.txt';

    /**
     * @var array<string, array{
     *     mtime: int,
     *     size: int,
     *     rows: list<array<string, string>>,
     *     byCkey: array<string, list<array<string, string>>>,
     *     byIp: array<string, list<array<string, string>>>,
     *     byCid: array<string, list<array<string, string>>>,
     *     seenCkeys: array<string, true>,
     *     playerMap?: array<string, array{cid: string, ip: string}>,
     *     bannedCkeys?: array<string, true>,
     *     permabannedCkeys?: array<string, true>,
     * }>
     */
    private array $fileCache = [];

    private string $lastMergedSignature = '';

    /** @var array<string, mixed>|null */
    private ?array $mergedCache = null;

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public static function isCkeyinfoIp(?string $ip): bool
    {
        if ($ip === null || $ip === '' || ($packed = @inet_pton($ip)) === false) {
            return false;
        }
        if (strlen($packed) === 16) {
            if ($packed === str_repeat("\0", 15) . "\1") {
                return false;
            }
            if (substr($packed, 0, 12) !== str_repeat("\0", 10) . "\xff\xff") {
                return true;
            }
            $packed = substr($packed, 12);
        }

        return ord($packed[0]) !== 127;
    }

    public function invalidate(?string $filePath = null): void
    {
        if ($filePath === null) {
            $this->fileCache = [];
        } else {
            unset($this->fileCache[$filePath]);
        }
        $this->lastMergedSignature = '';
        $this->mergedCache = null;
    }

    /**
     * @param list<string> $basedirs
     */
    public function hasCkey(array $basedirs, string $ckey): bool
    {
        if ($ckey === '') {
            return false;
        }
        $merged = $this->getMergedIndex($basedirs);

        return isset($merged['seenCkeys'][$ckey]);
    }

    /**
     * @param  list<string> $basedirs
     * @return array{
     *     playerRows: list<array<string, string>>,
     *     banRows: list<array<string, string>>,
     *     playerByCkey: array<string, list<array<string, string>>>,
     *     playerByIp: array<string, list<array<string, string>>>,
     *     playerByCid: array<string, list<array<string, string>>>,
     *     banByCkey: array<string, list<array<string, string>>>,
     *     banByIp: array<string, list<array<string, string>>>,
     *     banByCid: array<string, list<array<string, string>>>,
     *     seenCkeys: array<string, true>,
     *     bannedCkeys: array<string, true>,
     *     permabannedCkeys: array<string, true>,
     * }
     */
    public function getMergedIndex(array $basedirs): array
    {
        $signatureParts = [];
        $playerEntries = [];
        $banEntries = [];

        foreach ($basedirs as $basedir) {
            $pPath = $basedir . self::PLAYERLOGS_REL;
            $pEntry = $this->loadPlayerlogFile($pPath);
            if ($pEntry !== null) {
                $playerEntries[] = $pEntry;
                $signatureParts[] = "P:{$pPath}:{$pEntry['mtime']}:{$pEntry['size']}";
            } else {
                $signatureParts[] = "P:{$pPath}:missing";
            }

            $bPath = $basedir . self::BANS_REL;
            $bEntry = $this->loadBanFile($bPath);
            if ($bEntry !== null) {
                $banEntries[] = $bEntry;
                $signatureParts[] = "B:{$bPath}:{$bEntry['mtime']}:{$bEntry['size']}";
            } else {
                $signatureParts[] = "B:{$bPath}:missing";
            }
        }

        $signature = implode('|', $signatureParts);
        if ($this->mergedCache !== null && $this->lastMergedSignature === $signature) {
            return $this->mergedCache;
        }

        // Fast path: a single server directory requires zero re-indexing.
        if (count($basedirs) === 1 && count($playerEntries) <= 1 && count($banEntries) <= 1) {
            $p = $playerEntries[0] ?? null;
            $b = $banEntries[0] ?? null;
            $merged = [
                'playerRows' => $p['rows'] ?? [],
                'banRows' => $b['rows'] ?? [],
                'playerByCkey' => $p['byCkey'] ?? [],
                'playerByIp' => $p['byIp'] ?? [],
                'playerByCid' => $p['byCid'] ?? [],
                'banByCkey' => $b['byCkey'] ?? [],
                'banByIp' => $b['byIp'] ?? [],
                'banByCid' => $b['byCid'] ?? [],
                'seenCkeys' => $p['seenCkeys'] ?? [],
                'bannedCkeys' => $b['bannedCkeys'] ?? [],
                'permabannedCkeys' => $b['permabannedCkeys'] ?? [],
            ];
            $this->lastMergedSignature = $signature;
            $this->mergedCache = $merged;

            return $merged;
        }

        $merged = [
            'playerRows' => [],
            'banRows' => [],
            'playerByCkey' => [],
            'playerByIp' => [],
            'playerByCid' => [],
            'banByCkey' => [],
            'banByIp' => [],
            'banByCid' => [],
            'seenCkeys' => [],
            'bannedCkeys' => [],
            'permabannedCkeys' => [],
        ];

        foreach ($playerEntries as $entry) {
            foreach ($entry['rows'] as $row) {
                $merged['playerRows'][] = $row;
            }
            foreach ($entry['byCkey'] as $k => $rows) {
                $merged['playerByCkey'][$k] = isset($merged['playerByCkey'][$k])
                    ? array_merge($merged['playerByCkey'][$k], $rows)
                    : $rows;
            }
            foreach ($entry['byIp'] as $k => $rows) {
                $merged['playerByIp'][$k] = isset($merged['playerByIp'][$k])
                    ? array_merge($merged['playerByIp'][$k], $rows)
                    : $rows;
            }
            foreach ($entry['byCid'] as $k => $rows) {
                $merged['playerByCid'][$k] = isset($merged['playerByCid'][$k])
                    ? array_merge($merged['playerByCid'][$k], $rows)
                    : $rows;
            }
            $merged['seenCkeys'] += $entry['seenCkeys'];
        }

        foreach ($banEntries as $entry) {
            foreach ($entry['rows'] as $row) {
                $merged['banRows'][] = $row;
            }
            foreach ($entry['byCkey'] as $k => $rows) {
                $merged['banByCkey'][$k] = isset($merged['banByCkey'][$k])
                    ? array_merge($merged['banByCkey'][$k], $rows)
                    : $rows;
            }
            foreach ($entry['byIp'] as $k => $rows) {
                $merged['banByIp'][$k] = isset($merged['banByIp'][$k])
                    ? array_merge($merged['banByIp'][$k], $rows)
                    : $rows;
            }
            foreach ($entry['byCid'] as $k => $rows) {
                $merged['banByCid'][$k] = isset($merged['banByCid'][$k])
                    ? array_merge($merged['banByCid'][$k], $rows)
                    : $rows;
            }
            $merged['bannedCkeys'] += $entry['bannedCkeys'];
            $merged['permabannedCkeys'] += $entry['permabannedCkeys'];
        }

        $this->lastMergedSignature = $signature;
        $this->mergedCache = $merged;

        return $merged;
    }

    /**
     * Builds the same adjacency structure from arbitrary iterables (for test doubles).
     */
    public static function indexFromIterables(iterable $playerlogs, iterable $bans): array
    {
        $playerRows = [];
        $banRows = [];
        $playerByCkey = [];
        $playerByIp = [];
        $playerByCid = [];
        $banByCkey = [];
        $banByIp = [];
        $banByCid = [];
        $seenCkeys = [];
        $bannedCkeys = [];
        $permabannedCkeys = [];

        foreach ($playerlogs as $row) {
            if (! is_array($row)) {
                continue;
            }
            $playerRows[] = $row;
            $ckey = (string) ($row['ckey'] ?? '');
            $ip = $row['ip'] ?? null;
            $cid = (string) ($row['cid'] ?? '');
            if ($ckey !== '') {
                $playerByCkey[$ckey][] = $row;
                $seenCkeys[$ckey] = true;
            }
            if (self::isCkeyinfoIp(is_string($ip) ? $ip : null)) {
                $playerByIp[$ip][] = $row;
            }
            if ($cid !== '') {
                $playerByCid[$cid][] = $row;
            }
        }

        foreach ($bans as $row) {
            if (! is_array($row)) {
                continue;
            }
            $banRows[] = $row;
            $ckey = (string) ($row['ckey'] ?? '');
            $ip = $row['ip'] ?? null;
            $cid = (string) ($row['cid'] ?? '');
            if ($ckey !== '') {
                $banByCkey[$ckey][] = $row;
                $bannedCkeys[$ckey] = true;
                if (($row['type'] ?? '') === 'Server' && str_ends_with((string) ($row['expires'] ?? ''), '999 years')) {
                    $permabannedCkeys[$ckey] = true;
                }
            }
            if (self::isCkeyinfoIp(is_string($ip) ? $ip : null)) {
                $banByIp[$ip][] = $row;
            }
            if ($cid !== '') {
                $banByCid[$cid][] = $row;
            }
        }

        return [
            'playerRows' => $playerRows,
            'banRows' => $banRows,
            'playerByCkey' => $playerByCkey,
            'playerByIp' => $playerByIp,
            'playerByCid' => $playerByCid,
            'banByCkey' => $banByCkey,
            'banByIp' => $banByIp,
            'banByCid' => $banByCid,
            'seenCkeys' => $seenCkeys,
            'bannedCkeys' => $bannedCkeys,
            'permabannedCkeys' => $permabannedCkeys,
        ];
    }

    /**
     * @param list<string> $basedirs
     */
    public function playerlogsToCollection(array $basedirs, Collection $collection, int &$increment = 0): Collection
    {
        $merged = $this->getMergedIndex($basedirs);
        foreach ($merged['playerRows'] as $row) {
            $row['increment'] = ++$increment;
            $collection->pushItem($row);
        }

        return $collection;
    }

    /**
     * @param list<string> $basedirs
     */
    public function bansToCollection(array $basedirs, Collection $collection, int $increment = 0): Collection
    {
        $merged = $this->getMergedIndex($basedirs);
        foreach ($merged['banRows'] as $row) {
            $row['increment'] = ++$increment;
            $collection->pushItem($row);
        }

        return $collection;
    }

    /**
     * O(P) lookup map `ckey => ['cid' => string, 'ip' => string]` for ban backfill.
     *
     * @return array<string, array{cid: string, ip: string}>
     */
    public function playerlogMapByCkey(string $playerlogsPath): array
    {
        $entry = $this->loadPlayerlogFile($playerlogsPath);

        return $entry['playerMap'] ?? [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadPlayerlogFile(string $path): ?array
    {
        clearstatcache(true, $path);
        if (! @file_exists($path)) {
            $this->logger?->warning("Unable to open '{$path}'");
            unset($this->fileCache[$path]);

            return null;
        }
        $mtime = @filemtime($path);
        $size = @filesize($path);
        if ($mtime === false || $size === false) {
            return null;
        }
        if (isset($this->fileCache[$path]) && $this->fileCache[$path]['mtime'] === $mtime && $this->fileCache[$path]['size'] === $size) {
            return $this->fileCache[$path];
        }

        $contents = @file_get_contents($path);
        if ($contents === false || $contents === '') {
            if ($contents === false) {
                $this->logger?->warning("Unable to open '{$path}'");

                return null;
            }
            $empty = [
                'mtime' => $mtime,
                'size' => $size,
                'rows' => [],
                'byCkey' => [],
                'byIp' => [],
                'byCid' => [],
                'seenCkeys' => [],
                'playerMap' => [],
            ];

            return $this->fileCache[$path] = $empty;
        }

        $rows = [];
        $byCkey = [];
        $byIp = [];
        $byCid = [];
        $seenCkeys = [];
        $playerMap = [];

        $cleaned = str_replace(["\r", "\n"], '', $contents);
        foreach (explode('|', $cleaned) as $item) {
            if ($item === '') {
                continue;
            }
            $parts = explode(';', $item);
            if (count($parts) !== 5) {
                continue;
            }
            $row = [
                'ckey' => $parts[0],
                'ip' => $parts[1],
                'cid' => $parts[2],
                'uid' => $parts[3],
                'date' => $parts[4],
            ];
            $rows[] = $row;
            if ($parts[0] !== '') {
                $byCkey[$parts[0]][] = $row;
                $seenCkeys[$parts[0]] = true;
                $playerMap[$parts[0]] = ['cid' => $parts[2], 'ip' => $parts[1]];
            }
            if (self::isCkeyinfoIp($parts[1])) {
                $byIp[$parts[1]][] = $row;
            }
            if ($parts[2] !== '') {
                $byCid[$parts[2]][] = $row;
            }
        }

        return $this->fileCache[$path] = [
            'mtime' => $mtime,
            'size' => $size,
            'rows' => $rows,
            'byCkey' => $byCkey,
            'byIp' => $byIp,
            'byCid' => $byCid,
            'seenCkeys' => $seenCkeys,
            'playerMap' => $playerMap,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function loadBanFile(string $path): ?array
    {
        clearstatcache(true, $path);
        if (! @file_exists($path)) {
            $this->logger?->warning("Unable to open '{$path}'");
            unset($this->fileCache[$path]);

            return null;
        }
        $mtime = @filemtime($path);
        $size = @filesize($path);
        if ($mtime === false || $size === false) {
            return null;
        }
        if (isset($this->fileCache[$path]) && $this->fileCache[$path]['mtime'] === $mtime && $this->fileCache[$path]['size'] === $size) {
            return $this->fileCache[$path];
        }

        $contents = @file_get_contents($path);
        if ($contents === false || $contents === '') {
            if ($contents === false) {
                $this->logger?->warning("Unable to open '{$path}'");

                return null;
            }
            $empty = [
                'mtime' => $mtime,
                'size' => $size,
                'rows' => [],
                'byCkey' => [],
                'byIp' => [],
                'byCid' => [],
                'seenCkeys' => [],
                'bannedCkeys' => [],
                'permabannedCkeys' => [],
            ];

            return $this->fileCache[$path] = $empty;
        }

        $rows = [];
        $byCkey = [];
        $byIp = [];
        $byCid = [];
        $bannedCkeys = [];
        $permabannedCkeys = [];

        $cleaned = str_replace(["\r", "\n"], '', $contents);
        foreach (explode('|||', $cleaned) as $item) {
            if ($item === '') {
                continue;
            }
            $parts = explode(';', $item);
            if (count($parts) !== 11) {
                continue;
            }
            $row = [
                'type' => $parts[0],
                'job' => $parts[1],
                'uid' => $parts[2],
                'reason' => $parts[3],
                'admin' => $parts[4],
                'date' => $parts[5],
                'timestamp' => $parts[6],
                'expires' => $parts[7],
                'ckey' => $parts[8],
                'cid' => $parts[9],
                'ip' => $parts[10],
            ];
            $rows[] = $row;
            if ($parts[8] !== '') {
                $byCkey[$parts[8]][] = $row;
                $bannedCkeys[$parts[8]] = true;
                if ($parts[0] === 'Server' && str_ends_with($parts[7], '999 years')) {
                    $permabannedCkeys[$parts[8]] = true;
                }
            }
            if (self::isCkeyinfoIp($parts[10])) {
                $byIp[$parts[10]][] = $row;
            }
            if ($parts[9] !== '') {
                $byCid[$parts[9]][] = $row;
            }
        }

        return $this->fileCache[$path] = [
            'mtime' => $mtime,
            'size' => $size,
            'rows' => $rows,
            'byCkey' => $byCkey,
            'byIp' => $byIp,
            'byCid' => $byCid,
            'seenCkeys' => [],
            'bannedCkeys' => $bannedCkeys,
            'permabannedCkeys' => $permabannedCkeys,
        ];
    }
}
