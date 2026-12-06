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
use Civ13\Command\Hub;
use Civ13\Command\Invocation;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/** Opens the command hub. */
final class Menu extends BaseAction
{
    public function __construct(private readonly Hub $hub)
    {
    }

    public function path(): array
    {
        return ['menu'];
    }

    public function category(): string
    {
        return 'General';
    }

    public function label(): string
    {
        return 'Command menu';
    }

    public function description(): string
    {
        return 'Browse every command you can use, with buttons and forms';
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        return resolve($this->hub->home($invocation->member));
    }
}
