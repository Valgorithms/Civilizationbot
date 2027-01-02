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

use Civ13\OSFunctions;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;

/**
 * Atomic JSON state persistence with immediate writes for critical state
 * and optional coalesced/debounced flushing for high-frequency caches.
 */
final class JsonStateStore
{
    /** @var array<string, array> */
    private array $dirty = [];

    private ?TimerInterface $flushTimer = null;

    public function __construct(
        private string $filecachePath,
        private ?LoopInterface $loop = null,
        private ?LoggerInterface $logger = null,
        private float $coalesceDelaySeconds = 2.0,
    ) {
        if ($this->filecachePath !== '' && ! str_ends_with($this->filecachePath, '/') && ! str_ends_with($this->filecachePath, '\\')) {
            $this->filecachePath .= '/';
        }
    }

    public function setFilecachePath(string $path): void
    {
        if ($path !== '' && ! str_ends_with($path, '/') && ! str_ends_with($path, '\\')) {
            $path .= '/';
        }
        $this->filecachePath = $path;
    }

    public function getFilecachePath(): string
    {
        return $this->filecachePath;
    }

    public function setLoop(?LoopInterface $loop): void
    {
        $this->loop = $loop;
    }

    public function load(string $filename): ?array
    {
        if (isset($this->dirty[$filename])) {
            return $this->dirty[$filename];
        }

        return OSFunctions::VarLoad($this->filecachePath, $filename, $this->logger);
    }

    /**
     * Loads every state file in `$stateFiles` (`property => filename`), initializing missing files
     * to `[]` while leaving unreadable/corrupt files untouched on disk for inspection.
     *
     * @param  array<string, string> $stateFiles
     * @return array<string, array>
     */
    public function loadAll(array $stateFiles): array
    {
        $loaded = [];
        foreach ($stateFiles as $property => $filename) {
            if (($data = $this->load($filename)) === null) {
                $data = [];
                if (! file_exists($this->filecachePath . $filename)) {
                    $this->save($filename, $data, true);
                }
            }
            $loaded[$property] = $data;
        }

        return $loaded;
    }

    public function save(string $filename, array $data, bool $flushImmediately = true): bool
    {
        if ($filename === '') {
            return OSFunctions::VarSave($this->filecachePath, $filename, $data, $this->logger);
        }
        if ($flushImmediately || $this->loop === null) {
            unset($this->dirty[$filename]);

            return OSFunctions::VarSave($this->filecachePath, $filename, $data, $this->logger);
        }

        $this->dirty[$filename] = $data;
        if ($this->flushTimer === null) {
            $this->flushTimer = $this->loop->addTimer($this->coalesceDelaySeconds, function (): void {
                $this->flushTimer = null;
                $this->flushAll();
            });
        }

        return true;
    }

    public function flush(string $filename): bool
    {
        if (! isset($this->dirty[$filename])) {
            return true;
        }
        $data = $this->dirty[$filename];
        unset($this->dirty[$filename]);

        return OSFunctions::VarSave($this->filecachePath, $filename, $data, $this->logger);
    }

    public function flushAll(): void
    {
        if ($this->flushTimer !== null && $this->loop !== null) {
            $this->loop->cancelTimer($this->flushTimer);
        }
        $this->flushTimer = null;

        foreach ($this->dirty as $filename => $data) {
            unset($this->dirty[$filename]);
            OSFunctions::VarSave($this->filecachePath, $filename, $data, $this->logger);
        }
    }

    public function pendingCount(): int
    {
        return count($this->dirty);
    }

    public function __destruct()
    {
        $this->flushAll();
    }
}
