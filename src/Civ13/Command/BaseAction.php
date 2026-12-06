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
 * Shared defaults for {@see Action}s: no parameters, open to everyone,
 * private replies. Commands override what differs.
 */
abstract class BaseAction implements Action
{
    public function params(): array
    {
        return [];
    }

    public function tier(): Tier
    {
        return Tier::Everyone;
    }

    public function ephemeral(): bool
    {
        return true;
    }
}
