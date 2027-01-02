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

use Psr\Log\LoggerInterface;

/**
 * O(1) per-server ban and permaban lookup index cached by `(path, mtime, size)`.
 */
final class BanIndex
{
    /**
     * @var array<string, array{
     *     mtime: int,
     *     size: int,
     *     banned: array<string, true>,
     *     permabanned: array<string, true>,
     * }>
     */
    private array $cache = [];

    public function __construct(
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    public function isBanned(string $bansFilePath, string $ckey, bool $useCache = false): bool
    {
        if ($ckey === '') {
            return false;
        }
        $entry = $this->load($bansFilePath, $useCache);

        return isset($entry['banned'][$ckey]);
    }

    public function isPermabanned(string $bansFilePath, string $ckey, bool $useCache = false): bool
    {
        if ($ckey === '') {
            return false;
        }
        $entry = $this->load($bansFilePath, $useCache);

        return isset($entry['permabanned'][$ckey]);
    }

    public function invalidate(?string $bansFilePath = null): void
    {
        if ($bansFilePath === null) {
            $this->cache = [];
        } else {
            unset($this->cache[$bansFilePath]);
        }
    }

    public function removeCkey(string $bansFilePath, string $ckey): void
    {
        if (isset($this->cache[$bansFilePath])) {
            unset($this->cache[$bansFilePath]['banned'][$ckey], $this->cache[$bansFilePath]['permabanned'][$ckey]);
        }
    }

    /**
     * @return array{mtime: int, size: int, banned: array<string, true>, permabanned: array<string, true>}
     */
    private function load(string $bansFilePath, bool $useCache): array
    {
        if ($useCache && isset($this->cache[$bansFilePath])) {
            return $this->cache[$bansFilePath];
        }
        clearstatcache(true, $bansFilePath);
        if (! @file_exists($bansFilePath)) {
            $this->logger?->debug("Unable to open `{$bansFilePath}`");
            unset($this->cache[$bansFilePath]);

            return ['mtime' => 0, 'size' => 0, 'banned' => [], 'permabanned' => []];
        }
        $mtime = @filemtime($bansFilePath);
        $size = @filesize($bansFilePath);
        if ($mtime === false || $size === false) {
            return ['mtime' => 0, 'size' => 0, 'banned' => [], 'permabanned' => []];
        }
        if (isset($this->cache[$bansFilePath]) && $this->cache[$bansFilePath]['mtime'] === $mtime && $this->cache[$bansFilePath]['size'] === $size) {
            return $this->cache[$bansFilePath];
        }

        $handle = @fopen($bansFilePath, 'r');
        if ($handle === false) {
            $this->logger?->debug("Unable to read `{$bansFilePath}`");

            return ['mtime' => 0, 'size' => 0, 'banned' => [], 'permabanned' => []];
        }

        $banned = [];
        $permabanned = [];
        while (($line = fgets($handle, 8192)) !== false) {
            $trimmed = trim(str_replace('|||', '', $line));
            if ($trimmed === '') {
                continue;
            }
            $parts = explode(';', $trimmed);
            if (! isset($parts[8]) || $parts[8] === '') {
                continue;
            }
            $ckey = $parts[8];
            $banned[$ckey] = true;
            if (($parts[0] ?? '') === 'Server' && isset($parts[7]) && str_ends_with($parts[7], '999 years')) {
                $permabanned[$ckey] = true;
            }
        }
        fclose($handle);

        return $this->cache[$bansFilePath] = [
            'mtime' => $mtime,
            'size' => $size,
            'banned' => $banned,
            'permabanned' => $permabanned,
        ];
    }
}
