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

namespace Civ13\Async;

use React\EventLoop\Loop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

/**
 * Reads small local files without holding the event loop: the file is read in
 * 64 KiB pieces, one piece per loop tick, so Discord heartbeats and other
 * events run between pieces. ReactPHP has no non-blocking local file I/O on
 * Windows without ext-uv or ext-eio, and portable profiles refuse child
 * processes, so cooperative pieces are the safe way to stay responsive.
 */
final class FileReader
{
    public const CHUNK = 65536;

    /**
     * The file's bytes, or null when it is missing, unreadable or larger than
     * `$maxBytes`. Never rejects.
     *
     * @return PromiseInterface<?string>
     */
    public static function read(string $path, int $maxBytes): PromiseInterface
    {
        $deferred = new Deferred();
        Loop::futureTick(function () use ($path, $maxBytes, $deferred) {
            $handle = is_file($path) && is_readable($path) ? @fopen($path, 'rb') : false;
            if ($handle === false) {
                $deferred->resolve(null);

                return;
            }
            $bytes = '';
            $step = function () use (&$step, $handle, &$bytes, $maxBytes, $deferred) {
                $piece = @fread($handle, self::CHUNK);
                if ($piece === false) {
                    fclose($handle);
                    $deferred->resolve(null);

                    return;
                }
                $bytes .= $piece;
                if (strlen($bytes) > $maxBytes) {
                    fclose($handle);
                    $deferred->resolve(null);

                    return;
                }
                if ($piece === '' || feof($handle)) {
                    fclose($handle);
                    $deferred->resolve($bytes);

                    return;
                }
                Loop::futureTick($step);
            };
            $step();
        });

        return $deferred->promise();
    }

    /**
     * The decoded JSON of a file, or null when it is missing, too large or not JSON.
     *
     * @return PromiseInterface<mixed>
     */
    public static function json(string $path, int $maxBytes): PromiseInterface
    {
        return self::read($path, $maxBytes)->then(function (?string $text) {
            if ($text === null) {
                return null;
            }
            try {
                return json_decode($text, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return null;
            }
        });
    }

    /**
     * Runs `$work` on a later loop tick, so a run of CPU work (drawing one
     * portrait) does not share a tick with the next.
     *
     * @template T
     * @param  callable(): T          $work
     * @return PromiseInterface<T>
     */
    public static function later(callable $work): PromiseInterface
    {
        $deferred = new Deferred();
        Loop::futureTick(function () use ($work, $deferred) {
            try {
                $deferred->resolve($work());
            } catch (\Throwable $e) {
                $deferred->reject($e);
            }
        });

        return $deferred->promise();
    }
}
