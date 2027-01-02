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

use Civ13\Exceptions\FileNotFoundException;
use Discord\Discord;
use Discord\Parts\User\Activity;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Periodically rotates the bot's Discord presence from `status.txt`.
 */
final class StatusPresenceService
{
    private ?TimerInterface $timer = null;

    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly LoopInterface $loop,
        private readonly string $statusFile = 'status.txt',
    ) {
    }

    public function rotateOnce(): PromiseInterface
    {
        if ($this->statusFile === '') {
            $this->stop();
            $err = 'status is not defined';
            $this->logger->warning($err);

            return reject(new \LogicException($err));
        }

        $lines = @file($this->statusFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if (! $lines) {
            $this->stop();
            $err = 'unable to open file `' . $this->statusFile . '`';
            $this->logger->warning($err);

            return reject(new FileNotFoundException($err));
        }

        $parts = explode('; ', $lines[array_rand($lines)]);
        $status = $parts[0] ?? '';
        $type = $parts[1] ?? '0';
        $state = $parts[2] ?? 'online';

        if ($status === '') {
            return reject(new \Exception('status must not be empty'));
        }

        $activity = new Activity($this->discord, [
            'name' => $status,
            'type' => (int) $type,
        ]);
        $this->discord->updatePresence($activity, false, $state);

        return resolve(null);
    }

    public function start(int $intervalSeconds = 120): TimerInterface
    {
        if ($this->timer === null) {
            $this->timer = $this->loop->addPeriodicTimer($intervalSeconds, fn () => $this->rotateOnce());
        }

        return $this->timer;
    }

    public function stop(): void
    {
        if ($this->timer !== null) {
            $this->loop->cancelTimer($this->timer);
            $this->timer = null;
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
