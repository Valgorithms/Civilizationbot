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
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/** Checks that the bot is answering. */
final class Ping extends BaseAction
{
    public function path(): array
    {
        return ['ping'];
    }

    public function category(): string
    {
        return 'General';
    }

    public function label(): string
    {
        return 'Ping';
    }

    public function description(): string
    {
        return 'Check that the bot is answering';
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        return resolve(Reply::text('Pong!'));
    }
}
