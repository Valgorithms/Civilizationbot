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

namespace Civ13\Command\Actions;

use Civ13\Command\BaseAction;
use Civ13\Command\CharacterSlots;
use Civ13\Command\Completes;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\World\AiJobs;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ ai run <slot> <job>`, or the job menu on the AI card: check,
 * reclaim, or start a job for one of the caller's other characters.
 */
final class AiRun extends BaseAction implements Completes
{
    public const KEY = 'ai.run';

    private ?\Closure $characters;

    /** @param null|callable(string): (array|PromiseInterface) $characters The caller's character sheets, for slot suggestions. */
    public function __construct(private AiJobs $jobs, ?callable $characters = null)
    {
        $this->characters = $characters === null ? null : \Closure::fromCallable($characters);
    }

    /** Slot suggestions from the caller's own characters. */
    public function complete(string $param, string $typed, string $userId): array|PromiseInterface
    {
        return $param === 'slot' ? CharacterSlots::suggest($this->characters, $userId, $typed) : [];
    }

    public function path(): array
    {
        return ['ai', 'run'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Send an AI job';
    }

    public function description(): string
    {
        return 'Check, reclaim or start an AI job for one of your other characters';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function params(): array
    {
        return [
            Param::integer('slot', 'The character slot, 1 to 4')->withAutocomplete(),
            Param::choice('job', 'What to do', array_flip(AiJobs::JOBS)),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if ($refusal = AiView::privateOnly($invocation)) {
            return resolve($refusal);
        }
        $value = $invocation->arg('value');
        if (is_string($value) && preg_match('/^([a-z_]{1,16})-([1-4])$/D', $value, $m) === 1) {
            [$job, $slot] = [$m[1], (int) $m[2]];
        } else {
            [$job, $slot] = [$invocation->arg('job'), $invocation->arg('slot')];
        }
        if (! is_string($job) || ! isset(AiJobs::JOBS[$job]) || ! is_int($slot) || $slot < 1 || $slot > 4) {
            return resolve(Reply::error('Choose a character slot from 1 to 4 and a job.'));
        }

        return $this->jobs->request($invocation->userId, $slot, $job)->then(
            fn (array $outcome) => AiView::answered($this->jobs, $invocation->userId, $outcome),
            fn (\Throwable $e) => AiView::failure($e)
        );
    }
}
