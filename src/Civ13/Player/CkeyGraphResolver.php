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

use Civ13\Civ13;
use Civ13\Exceptions\VerifierException;
use Civ13\Verifier;
use Discord\Helpers\Collection;

/**
 * Single-pass wave BFS resolver for player/alt cluster traversal (`ckeyinfo`),
 * replacing 21x full-file re-reads and Collection scans.
 */
final class CkeyGraphResolver
{
    public function __construct(
        private readonly LogIndex $logIndex,
    ) {
    }

    /**
     * Builds initial `{playerlogs: Collection, bans: Collection}` for `$ckey` matching `Civ13::getCkeyLogCollections()`.
     *
     * @param  array<string, mixed> $index
     * @return array{playerlogs: Collection, bans: Collection}
     */
    public function initialCollections(string $ckey, array $index): array
    {
        $playerlogRows = $index['playerByCkey'][$ckey] ?? [];
        $playerIps = [];
        $playerCids = [];
        foreach ($playerlogRows as $row) {
            if (LogIndex::isCkeyinfoIp($row['ip'] ?? null)) {
                $playerIps[$row['ip']] = true;
            }
            if (isset($row['cid']) && $row['cid'] !== '') {
                $playerCids[$row['cid']] = true;
            }
        }

        $banRows = [];
        $seenBanKeys = [];
        $addBan = static function (array $row) use (&$banRows, &$seenBanKeys): void {
            $key = ($row['uid'] ?? '') . '|' . ($row['ckey'] ?? '') . '|' . ($row['cid'] ?? '') . '|' . ($row['ip'] ?? '') . '|' . ($row['date'] ?? '') . '|' . ($row['timestamp'] ?? '') . '|' . ($row['reason'] ?? '');
            if (! isset($seenBanKeys[$key])) {
                $seenBanKeys[$key] = true;
                $banRows[] = $row;
            }
        };
        if ($playerlogRows !== []) {
            foreach ($index['banByCkey'][$ckey] ?? [] as $row) {
                $addBan($row);
            }
            foreach (array_keys($playerIps) as $ip) {
                foreach ($index['banByIp'][$ip] ?? [] as $row) {
                    $addBan($row);
                }
            }
            foreach (array_keys($playerCids) as $cid) {
                foreach ($index['banByCid'][$cid] ?? [] as $row) {
                    $addBan($row);
                }
            }
        }

        return [
            'playerlogs' => new Collection($playerlogRows, null),
            'bans' => new Collection($banRows, null),
        ];
    }

    /**
     * Resolves linked ckeys, IPs, CIDs, ban flags, and Discord verification state for `$ckey`.
     *
     * @param  array<string, mixed> $index
     * @param  callable(string): bool $bancheckFn
     * @return array{
     *     ckeys: list<string>,
     *     ips: list<string>,
     *     cids: list<string>,
     *     banned: bool,
     *     altbanned: bool,
     *     discords: array<int|string, string>,
     *     verified: bool,
     *     verification_unavailable: bool,
     * }
     */
    public function resolve(
        string $ckey,
        array $index,
        ?Verifier $verifier,
        callable $bancheckFn,
        int $maxIterations = 10,
    ): array {
        $empty = [
            'ckeys' => [],
            'ips' => [],
            'cids' => [],
            'banned' => false,
            'altbanned' => false,
            'discords' => [],
            'verified' => false,
            'verification_unavailable' => false,
        ];
        if (! $ckey = Civ13::sanitizeInput($ckey)) {
            return $empty;
        }

        $verificationUnavailable = false;
        if ($verifier !== null) {
            try {
                if ($item = $verifier->getVerifiedItem($ckey)) {
                    $ckey = $item['ss13'];
                }
            } catch (VerifierException) {
                $verificationUnavailable = true;
            }
        }

        $seenCkeys = [$ckey => true];
        $seenIps = [];
        $seenCids = [];

        // Initial seed matches getCkeyLogCollections(): playerlogs matching $ckey, plus bans matching $ckey or those playerlog IPs/CIDs.
        $seedPlayerRows = $index['playerByCkey'][$ckey] ?? [];
        $frontierCkeys = [];
        $frontierIps = [];
        $frontierCids = [];

        foreach ($seedPlayerRows as $row) {
            $ip = $row['ip'] ?? null;
            if (LogIndex::isCkeyinfoIp(is_string($ip) ? $ip : null) && ! isset($seenIps[$ip])) {
                $seenIps[$ip] = true;
                $frontierIps[] = $ip;
            }
            $cid = (string) ($row['cid'] ?? '');
            if ($cid !== '' && ! isset($seenCids[$cid])) {
                $seenCids[$cid] = true;
                $frontierCids[] = $cid;
            }
        }

        if ($seedPlayerRows !== []) {
            $seedBanMatches = [];
            foreach ($index['banByCkey'][$ckey] ?? [] as $row) {
                $seedBanMatches[] = $row;
            }
            foreach (array_keys($seenIps) as $ip) {
                foreach ($index['banByIp'][$ip] ?? [] as $row) {
                    $seedBanMatches[] = $row;
                }
            }
            foreach (array_keys($seenCids) as $cid) {
                foreach ($index['banByCid'][$cid] ?? [] as $row) {
                    $seedBanMatches[] = $row;
                }
            }
            foreach ($seedBanMatches as $row) {
                $ip = $row['ip'] ?? null;
                if (LogIndex::isCkeyinfoIp(is_string($ip) ? $ip : null) && ! isset($seenIps[$ip])) {
                    $seenIps[$ip] = true;
                    $frontierIps[] = $ip;
                }
                $cid = (string) ($row['cid'] ?? '');
                if ($cid !== '' && ! isset($seenCids[$cid])) {
                    $seenCids[$cid] = true;
                    $frontierCids[] = $cid;
                }
            }
        }

        $frontierCkeys[] = $ckey;

        for ($iter = 0; $iter < $maxIterations; $iter++) {
            $nextCkeys = [];
            $nextIps = [];
            $nextCids = [];

            $visitRows = static function (array $rows) use (&$seenCkeys, &$seenIps, &$seenCids, &$nextCkeys, &$nextIps, &$nextCids): void {
                foreach ($rows as $row) {
                    $rc = (string) ($row['ckey'] ?? '');
                    if ($rc !== '' && ! isset($seenCkeys[$rc])) {
                        $seenCkeys[$rc] = true;
                        $nextCkeys[] = $rc;
                    }
                    $ri = $row['ip'] ?? null;
                    if (LogIndex::isCkeyinfoIp(is_string($ri) ? $ri : null) && ! isset($seenIps[$ri])) {
                        $seenIps[$ri] = true;
                        $nextIps[] = $ri;
                    }
                    $rd = (string) ($row['cid'] ?? '');
                    if ($rd !== '' && ! isset($seenCids[$rd])) {
                        $seenCids[$rd] = true;
                        $nextCids[] = $rd;
                    }
                }
            };

            foreach ($frontierCkeys as $c) {
                if (isset($index['playerByCkey'][$c])) {
                    $visitRows($index['playerByCkey'][$c]);
                }
                if (isset($index['banByCkey'][$c])) {
                    $visitRows($index['banByCkey'][$c]);
                }
            }
            foreach ($frontierIps as $ip) {
                if (isset($index['playerByIp'][$ip])) {
                    $visitRows($index['playerByIp'][$ip]);
                }
                if (isset($index['banByIp'][$ip])) {
                    $visitRows($index['banByIp'][$ip]);
                }
            }
            foreach ($frontierCids as $cid) {
                if (isset($index['playerByCid'][$cid])) {
                    $visitRows($index['playerByCid'][$cid]);
                }
                if (isset($index['banByCid'][$cid])) {
                    $visitRows($index['banByCid'][$cid]);
                }
            }

            if ($nextCkeys === [] && $nextIps === [] && $nextCids === []) {
                break;
            }
            $frontierCkeys = $nextCkeys;
            $frontierIps = $nextIps;
            $frontierCids = $nextCids;
        }

        $ckeys = array_keys($seenCkeys);
        $ips = array_keys($seenIps);
        $cids = array_keys($seenCids);

        $discords = [];
        if (! $verificationUnavailable && $verifier !== null) {
            try {
                foreach ($ckeys as $idx => $key) {
                    $record = $verifier->get('ss13', $key);
                    if (is_array($record) && ! empty($record['discord'])) {
                        $discords[$idx] = $record['discord'];
                    }
                }
            } catch (VerifierException) {
                $verificationUnavailable = true;
                $discords = [];
            }
        }

        $altbanned = false;
        foreach ($ckeys as $key) {
            if ($key !== $ckey && $bancheckFn($key)) {
                $altbanned = true;
                break;
            }
        }

        return [
            'ckeys' => $ckeys,
            'ips' => $ips,
            'cids' => $cids,
            'banned' => $bancheckFn($ckey),
            'altbanned' => $altbanned,
            'discords' => $discords,
            'verified' => $discords !== [],
            'verification_unavailable' => $verificationUnavailable,
        ];
    }

    /**
     * In-place recursive helper compatible with `Civ13::updateCkeyinfoVariables()`.
     */
    public static function updateVariables(
        \Traversable $logs,
        array &$ckeys,
        array &$ips,
        array &$cids,
        array &$dates,
        array &$foundCkeys,
        array &$foundIps,
        array &$foundCids,
        array &$foundDates,
        bool $updateFoundCkeys = true,
        int $i = 0,
        bool $found = false,
    ): void {
        $ips = array_filter($ips, LogIndex::isCkeyinfoIp(...));
        $foundIps = array_filter($foundIps, LogIndex::isCkeyinfoIp(...));
        $ckeyFlip = array_flip($ckeys);

        foreach ($logs as $log) {
            if ((! empty($log['ckey']) && isset($ckeyFlip[$log['ckey']]))
                || (LogIndex::isCkeyinfoIp($log['ip'] ?? null) && isset($ips[$log['ip']]))
                || (isset($log['cid']) && $log['cid'] !== '' && isset($cids[$log['cid']]))) {
                if (isset($log['ckey']) === $updateFoundCkeys) {
                    if (! empty($log['ckey']) && ! isset($ckeys[$log['ckey']], $foundCkeys[$log['ckey']])) {
                        $foundCkeys[$log['ckey']] = Civ13::sanitizeInput($log['ckey']);
                        $found = true;
                    }
                }
                if (LogIndex::isCkeyinfoIp($log['ip'] ?? null) && ! isset($ips[$log['ip']], $foundIps[$log['ip']])) {
                    $foundIps[$log['ip']] = $log['ip'];
                    $found = true;
                }
                if (isset($log['cid']) && $log['cid'] !== '' && ! isset($cids[$log['cid']], $foundCids[$log['cid']])) {
                    $foundCids[$log['cid']] = $log['cid'];
                    $found = true;
                }
                if (isset($log['date']) && ! isset($dates[$log['date']], $foundDates[$log['date']])) {
                    $foundDates[$log['date']] = $log['date'];
                }
            }
        }

        if ($ckeys !== $foundCkeys) {
            $ckeys = array_unique(array_merge($ckeys, $foundCkeys));
        }
        if ($ips !== $foundIps) {
            $ips = array_unique(array_merge($ips, $foundIps));
        }
        if ($cids !== $foundCids) {
            $cids = array_unique(array_merge($cids, $foundCids));
        }
        if ($dates !== $foundDates) {
            $dates = array_unique(array_merge($dates, $foundDates));
        }

        if (++$i > 10 || ! $found) {
            return;
        }
        self::updateVariables($logs, $ckeys, $ips, $cids, $dates, $foundCkeys, $foundIps, $foundCids, $foundDates, $updateFoundCkeys, $i, $found);
    }
}
