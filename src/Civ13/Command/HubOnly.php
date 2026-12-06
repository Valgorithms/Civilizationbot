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

/**
 * A command the menu can run that has no slash form, such as one of the
 * older `!` commands. It brings its own usage text and rank list.
 */
interface HubOnly extends Action
{
    /** How to type it as a message, such as `!ckey <id>`. */
    public function usage(): string;

    /** @return list<string> Rank names that may run it; empty means anyone. */
    public function ranks(): array;
}
