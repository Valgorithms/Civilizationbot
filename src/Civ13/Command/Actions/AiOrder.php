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
 * `/civ ai order <slot> <job> <quantity>`: wood stock, planks or stone bricks
 * for a character with a designated work chest.
 */
final class AiOrder extends BaseAction implements Completes
{
    public const KEY = 'ai.order';
    public const MAX = 40;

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
        return ['ai', 'order'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Workshop order';
    }

    public function description(): string
    {
        return 'Wood stock, planks or stone bricks for a character with a work chest';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function params(): array
    {
        $choices = [];
        foreach (AiJobs::ORDERS as $job => [$label]) {
            $choices[$label] = $job;
        }

        return [
            Param::integer('slot', 'The character slot, 1 to 4')->withAutocomplete(),
            Param::choice('job', 'What the workshop does', $choices),
            Param::integer('quantity', 'Logs to keep (1-40), planks (1-40) or bricks (even, 2-40)'),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if ($refusal = AiView::privateOnly($invocation)) {
            return resolve($refusal);
        }
        $slot = $invocation->arg('slot');
        $job = $invocation->arg('job');
        $quantity = $invocation->arg('quantity');
        if (! is_int($slot) || $slot < 1 || $slot > 4 || ! is_string($job) || ! isset(AiJobs::ORDERS[$job])) {
            return resolve(Reply::error('Choose a character slot from 1 to 4 and a workshop job.'));
        }
        [, $min, $step] = AiJobs::ORDERS[$job];
        if (! is_int($quantity) || $quantity < $min || $quantity > self::MAX || $quantity % $step !== 0) {
            return resolve(Reply::error($step === 2 ? 'Choose an even number of bricks from 2 to 40.' : 'Choose a whole number from 1 to 40.'));
        }

        return $this->jobs->request($invocation->userId, $slot, $job, $quantity)->then(
            fn (array $outcome) => AiView::answered($this->jobs, $invocation->userId, $outcome),
            fn (\Throwable $e) => AiView::failure($e)
        );
    }
}
