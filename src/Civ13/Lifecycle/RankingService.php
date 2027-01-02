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

namespace Civ13\Lifecycle;

use Civ13\Civ13;
use Civ13\Exceptions\FileNotFoundException;
use Civ13\Exceptions\MissingSystemPermissionException;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Reads and recalculates medal rankings and sports-team files for a GameServer.
 */
final class RankingService
{
    private const array MEDAL_SCORES = [
        'long service medal' => 0.5,
        'wounded badge' => 0.5,
        'tank destroyer silver badge' => 0.75,
        'wounded silver badge' => 0.75,
        'wounded gold badge' => 1,
        'assault badge' => 1.5,
        'tank destroyer gold badge' => 1.5,
        'combat medical badge' => 2,
        'iron cross 1st class' => 3,
        'iron cross 2nd class' => 5,
    ];

    public static function getRank(string $rankingPath, string $ckey, LoggerInterface $logger): string
    {
        if (! @touch($rankingPath) || ! $search = @fopen($rankingPath, 'r')) {
            $logger->warning($return = "Unable to open `{$rankingPath}`");

            return $return;
        }
        $result = '';
        $found = false;
        while (($fp = fgets($search, 4096)) !== false) {
            $sline = explode(';', trim(str_replace(PHP_EOL, '', $fp)));
            if (count($sline) !== 2 || ! is_numeric($sline[0]) || ! preg_match('/^[a-z0-9]{1,64}$/D', $sline[1])) {
                continue;
            }
            if ($sline[1] == $ckey) {
                $found = true;
                $result .= "`{$sline[1]}` has a total rank of `{$sline[0]}`";
            }
        }
        fclose($search);

        return $found ? $result : "No medals found for ckey `$ckey`.";
    }

    public static function getRanking(string $basedir): PromiseInterface
    {
        if (! @touch($path = $basedir . Civ13::ranking_path) || ! $search = @fopen($path, 'r')) {
            return reject(new MissingSystemPermissionException("Unable to open `$path`"));
        }
        $lineArray = [];
        for ($scanned = 0; $scanned < 256 && count($lineArray) < 10 && ($fp = fgets($search, 4096)) !== false; $scanned++) {
            $fields = explode(';', trim($fp));
            if (count($fields) === 2 && is_numeric($fields[0]) && preg_match('/^[a-z0-9]{1,64}$/D', $fields[1])) {
                $lineArray[] = $fp;
            }
        }
        fclose($search);
        $topsum = 0;

        return resolve(implode(PHP_EOL, array_map(static function (string $line) use (&$topsum): string {
            $sline = explode(';', trim(str_replace(PHP_EOL, '', $line)));

            return '(' . ++$topsum . "): `{$sline[1]}` with `{$sline[0]}` points.";
        }, array_slice($lineArray, 0, 10))));
    }

    public static function recalculateRanking(string $basedir): PromiseInterface
    {
        if (! @touch($awards = $basedir . Civ13::awards)) {
            return reject(new MissingSystemPermissionException("Unable to access `{$awards}`"));
        }
        if (! @touch($rankingPath = $basedir . Civ13::ranking_path)) {
            return reject(new MissingSystemPermissionException("Unable to access `{$rankingPath}`"));
        }
        if (($lines = file($awards, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) === false) {
            return reject(new MissingSystemPermissionException("Unable to read `$awards`"));
        }
        $result = [];
        foreach ($lines as $line) {
            $duser = explode(';', trim($line));
            $result[$duser[0]] ??= 0;
            if (isset($duser[2], self::MEDAL_SCORES[$duser[2]])) {
                $result[$duser[0]] += self::MEDAL_SCORES[$duser[2]];
            }
        }
        arsort($result);
        if (file_put_contents($rankingPath, implode(PHP_EOL, array_map(static fn (string $ckey, int|float $score): string => "$score;$ckey", array_keys($result), $result))) === false) {
            return reject(new MissingSystemPermissionException("Unable to write to `$rankingPath`"));
        }

        return resolve(null);
    }

    public static function sportsteam(string $tdmBasedir, LoggerInterface $logger): PromiseInterface
    {
        $fp = $tdmBasedir . Civ13::sportsteams;
        if (! file_exists($fp)) {
            $logger->warning($err = "Unable to find `$fp`");

            return reject(new FileNotFoundException($err));
        }
        if (! $content = @file_get_contents($fp)) {
            $logger->warning($err = "Unable to read `$fp`");

            return reject(new MissingSystemPermissionException($err));
        }

        return resolve($content);
    }
}
