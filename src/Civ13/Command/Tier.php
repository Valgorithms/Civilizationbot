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
 * Who may run a command. Each tier lists the configured rank names that pass,
 * matching the role lists the prefix commands already use.
 */
enum Tier: string
{
    case Everyone = 'everyone';
    case Verified = 'verified';
    case Admin = 'admin';
    case Ambassador = 'ambassador';
    case Technical = 'technical';

    /** @return list<string> Rank names (Civ13::$role_ids keys); empty means anyone. */
    public function ranks(): array
    {
        return match ($this) {
            self::Everyone => [],
            self::Verified => ['Owner', 'Chief Technical Officer', 'Ambassador', 'Admin', 'Verified'],
            self::Admin => ['Owner', 'Chief Technical Officer', 'Ambassador', 'Admin'],
            self::Ambassador => ['Owner', 'Chief Technical Officer', 'Ambassador'],
            self::Technical => ['Owner', 'Chief Technical Officer'],
        };
    }
}
