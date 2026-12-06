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
use Civ13\Command\Invocation;
use Civ13\Command\Reply;
use Discord\Builders\MessageBuilder;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/** Shows the game servers' status, using the same data as the status embeds. */
final class ServerStatus extends BaseAction
{
    /** @var \Closure(): MessageBuilder */
    private \Closure $status;

    /** @param callable(): MessageBuilder $status Usually {@see \Civ13\Civ13::createServerstatusEmbed()}. */
    public function __construct(callable $status)
    {
        $this->status = \Closure::fromCallable($status);
    }

    public function path(): array
    {
        return ['server', 'status'];
    }

    public function category(): string
    {
        return 'Server';
    }

    public function label(): string
    {
        return 'Server status';
    }

    public function description(): string
    {
        return 'Show who is playing on each server and how to join';
    }

    public function ephemeral(): bool
    {
        return false;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        return resolve(Reply::fromLegacy(($this->status)()));
    }
}
