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

use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * AI jobs for a Discord user's inactive characters (Civ13 `ai_slots`,
 * `ai_request`, `ai_result`). Any awake land with the transfer agent can send
 * a request; the character's home land does every check and is never woken.
 * Gaia is asked first because it never sleeps.
 */
final class AiJobs
{
    /** Discord job name => what the player sees. Flint is a staff test and never offered. */
    public const JOBS = [
        'status' => 'Check the AI job',
        'reclaim' => 'Reclaim AI control',
        'study' => 'Study Basic Toolmaking',
        'faction_work' => 'Complete faction work orders',
        'resume' => 'Resume the saved workshop',
    ];
    /** Jobs that take a quantity => [label, minimum, step]. */
    public const ORDERS = [
        'wood' => ['Keep logs stocked in the work chest', 1, 1],
        'planks' => ['Queue planks', 1, 1],
        'bricks' => ['Queue stone bricks', 2, 2],
    ];
    /** Bridge errors where the game answered and accepted nothing. */
    public const ANSWERED = ['refused', 'not_found', 'invalid_args', 'unauthorized', 'forbidden', 'unconfigured'];
    public const POLL_SECONDS = 1.0;
    public const WAIT_SECONDS = 20.0;

    public function __construct(private AgentBridge $bridge, private float $poll = self::POLL_SECONDS, private float $wait = self::WAIT_SECONDS)
    {
    }

    /**
     * The account's slots from the first awake land that can send jobs.
     *
     * @return PromiseInterface<array{slots: list<array>, jobs: bool, starts: bool, port: int}>
     */
    public function slots(string $discordId): PromiseInterface
    {
        return $this->bridge->regions()->then(function (array $regions) use ($discordId) {
            $ports = array_column(self::ordered($regions), 'port');

            return $this->firstAnswer($ports, $discordId, null);
        });
    }

    /**
     * Sends one job and waits for the home land's answer.
     *
     * @return PromiseInterface<array{state: string, message: string}>
     */
    public function request(string $discordId, int $slot, string $job, ?int $quantity = null): PromiseInterface
    {
        if (! isset(self::JOBS[$job]) && ! isset(self::ORDERS[$job])) {
            return reject(new \InvalidArgumentException('Unknown AI job'));
        }
        $start = ! in_array($job, ['status', 'reclaim'], true);

        return $this->slots($discordId)->then(function (array $found) use ($discordId, $slot, $job, $quantity, $start) {
            if (! ($start ? $found['starts'] : $found['jobs'])) {
                throw new AgentBridgeError('refused', $start ? 'No land that is awake can start AI jobs right now.' : 'No land that is awake can reach the AI job service right now.');
            }
            $args = ['discord' => $discordId, 'slot' => $slot, 'job' => $job] + ($quantity !== null ? ['quantity' => $quantity] : []);

            return $this->bridge->call($found['port'], 'ai_request', $args)->then(
                fn ($job) => $this->await($found['port'], $job),
                // A lost reply may follow an accepted request: never invite a blind retry.
                fn (\Throwable $e) => $e instanceof AgentBridgeError && in_array($e->code_name, self::ANSWERED, true) ? reject($e) : resolve(self::unconfirmed())
            );
        });
    }

    /** Gaia first, then the rest in status-file order. */
    public static function ordered(array $regions): array
    {
        uksort($regions, fn ($a, $b) => ($b === 'gaia') <=> ($a === 'gaia'));

        return $regions;
    }

    /** Asks each port in turn; a land without the transfer agent passes to the next. */
    private function firstAnswer(array $ports, string $discordId, ?\Throwable $last): PromiseInterface
    {
        $port = array_shift($ports);
        if ($port === null) {
            return reject($last ?? new AgentBridgeError('offline', 'No land is awake to ask right now.'));
        }

        return $this->bridge->call($port, 'ai_slots', ['discord' => $discordId])->then(
            function ($result) use ($port, $ports, $discordId) {
                if (! is_array($result) || ! is_array($result['slots'] ?? null)) {
                    throw new AgentBridgeError('no_reply', "That land didn't answer.");
                }
                $found = ['slots' => self::rows($result['slots']), 'jobs' => ($result['jobs'] ?? false) === true, 'starts' => ($result['starts'] ?? false) === true, 'port' => $port];

                // A later land wins only if it can start jobs, or reach jobs when this one can't.
                // Its errors never hide this land's good answer.
                return $found['starts'] || ! $ports ? $found : $this->firstAnswer($ports, $discordId, null)->then(
                    fn (array $later) => $later['starts'] || (! $found['jobs'] && $later['jobs']) ? $later : $found,
                    fn () => $found
                );
            },
            // An account problem is the same in every land; only transport failures move on.
            fn (\Throwable $e) => $e instanceof AgentBridgeError && in_array($e->code_name, ['not_found', 'refused'], true) ? reject($e) : $this->firstAnswer($ports, $discordId, $e)
        );
    }

    /** @return list<array{slot: int, name: ?string, active: bool, return_wait: int}> */
    public static function rows(array $slots): array
    {
        $rows = [];
        foreach ($slots as $row) {
            if (is_array($row) && is_int($row['slot'] ?? null) && $row['slot'] >= 1 && $row['slot'] <= 4) {
                $rows[] = ['slot' => $row['slot'], 'name' => is_string($row['name'] ?? null) && $row['name'] !== '' ? $row['name'] : null, 'active' => ($row['active'] ?? false) === true, 'return_wait' => is_int($row['return_wait'] ?? null) ? max(0, $row['return_wait']) : 0];
            }
        }

        return $rows;
    }

    /** Polls `ai_result` until the job is done or the wait runs out. */
    private function await(int $port, mixed $job): PromiseInterface
    {
        $id = is_array($job) ? ($job['job'] ?? null) : null;
        if (! is_string($id) && ! is_int($id)) {
            return reject(new AgentBridgeError('no_reply', "That land didn't answer."));
        }
        if (($job['done'] ?? false) === true) {
            return resolve(self::outcome($job));
        }
        $deferred = new Deferred();
        $settled = false;
        $loop = $this->bridge->loop();
        $timer = null;
        $finish = function (array $outcome) use (&$settled, &$timer, $deferred, $loop) {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $loop->cancelTimer($timer);
            }
            $deferred->resolve($outcome);
        };
        // The wait is bounded by its own timer, whatever the polls are doing.
        $deadline = $loop->addTimer($this->wait, fn () => $finish(self::unconfirmed()));
        $tick = function () use (&$tick, &$settled, &$timer, $port, $id, $finish, $loop, $deadline) {
            $timer = null;
            if ($settled) {
                return;
            }
            $this->bridge->call($port, 'ai_result', ['job' => (string) $id])->then(function ($report) use (&$tick, &$settled, &$timer, $finish, $loop, $deadline) {
                if (is_array($report) && ($report['done'] ?? false) === true) {
                    $loop->cancelTimer($deadline);
                    $finish(self::outcome($report));
                } elseif (! $settled) {
                    $timer = $loop->addTimer($this->poll, $tick);
                }
            }, function () use ($finish, $loop, $deadline) {
                // The job was accepted; only watching it failed.
                $loop->cancelTimer($deadline);
                $finish(self::unconfirmed());
            });
        };
        $timer = $loop->addTimer($this->poll, $tick);

        return $deferred->promise();
    }

    /** @return array{state: string, message: string} */
    public static function unconfirmed(): array
    {
        return ['state' => 'UNCONFIRMED', 'message' => 'The request was sent, but no answer came back in time. Check the AI job before trying again.'];
    }

    /** @return array{state: string, message: string} */
    public static function outcome(array $report): array
    {
        $result = $report['result'] ?? null;
        $state = is_array($result) && is_string($result['state'] ?? null) ? $result['state'] : 'UNCONFIRMED';
        $message = is_array($result) && is_string($result['message'] ?? null) && $result['message'] !== '' ? $result['message'] : 'The answer could not be confirmed. Check the AI job before trying again.';

        return ['state' => $state, 'message' => mb_substr($message, 0, 1000)];
    }
}
