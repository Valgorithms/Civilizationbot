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

namespace Civ13\Command;

use React\Promise\PromiseInterface;

/**
 * A command defined once and reached three ways: the `/civ` slash command, a
 * prefix command and the Components V2 hub.
 */
interface Action
{
    /**
     * Slash path below `/civ`: `['ping']` for a subcommand or
     * `['server', 'status']` for a subcommand inside a group.
     *
     * @return list<string>
     */
    public function path(): array;

    /** Hub category this command is listed under, such as `General` or `Server`. */
    public function category(): string;

    /** Short label for hub buttons, at most 80 characters. */
    public function label(): string;

    /** One line, at most 100 characters. */
    public function description(): string;

    /** @return list<Param> */
    public function params(): array;

    public function tier(): Tier;

    /** Whether replies outside the hub are private to the caller. */
    public function ephemeral(): bool;

    /**
     * Runs the command. The promise resolves to a {@see Reply}.
     */
    public function run(Invocation $invocation): PromiseInterface;
}
