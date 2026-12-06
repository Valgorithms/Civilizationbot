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

/** A refused or failed bridge call. The message is player-safe text from the game or the bot. */
final class AgentBridgeError extends \RuntimeException
{
    public function __construct(public readonly string $code_name, string $detail)
    {
        parent::__construct($detail !== '' ? $detail : 'The game refused that request.');
    }
}
