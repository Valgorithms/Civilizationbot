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

namespace Civ13\Core;

use Civ13\Civ13;
use Civ13\GameServer;

/**
 * Navigates server log directory trees safely without path traversal.
 */
final class LogFileNavigator
{
    /**
     * @param  array<GameServer>                              $enabledGameservers
     * @return array{file?: string, text?: string, error?: string}
     */
    public static function navigate(array $enabledGameservers, string $request): array
    {
        $tokens = explode(';', $request);
        $keys = [];
        foreach ($enabledGameservers as $gameserver) {
            $keys[] = $gameserver->key;
            if (trim($tokens[0]) !== $gameserver->key) {
                continue;
            }
            if (! isset($gameserver->basedir) || ! file_exists($fp = $gameserver->basedir . Civ13::log_basedir)) {
                return ['error' => 'The log directory `' . Civ13::log_basedir . "` is not set or does not exist for `{$gameserver->key}`"];
            }
            unset($tokens[0]);
            $results = self::walk($fp, $tokens);
            if ($results[0]) {
                return ['file' => $results[1]];
            }
            $options = count($results[1]) > 7 ? array_slice(array_reverse($results[1]), 0, 7) : $results[1];
            $list = PHP_EOL . '`' . implode('`' . PHP_EOL . '`', $options) . '`';

            return ['text' => (isset($results[2]) && $results[2]) ? "{$results[2]} is not an available option! Available options: $list" : "Available options: $list"];
        }

        return ['text' => 'Please use the format `logs {server}`. Valid servers: `' . implode(', ', $keys) . '`'];
    }

    public static function walk(string $basedir, array $subdirs): array
    {
        $scandir = array_values(array_diff(@scandir($basedir) ?: [], ['.', '..']));
        if (! $subdir = array_shift($subdirs)) {
            return [false, $scandir];
        }
        if (! in_array($subdir = trim($subdir), $scandir, true)) {
            return [false, $scandir, $subdir];
        }
        if (is_file("$basedir/$subdir")) {
            return [true, "$basedir/$subdir"];
        }

        return self::walk("$basedir/$subdir", $subdirs);
    }
}
