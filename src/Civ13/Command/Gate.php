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

use Discord\Parts\User\Member;

/**
 * Decides whether a member may run a command. Every hub click and every run is
 * checked here, because buttons and forms skip Discord's command permissions.
 */
final class Gate
{
    /** @var \Closure(Member, list<string>): bool */
    private \Closure $hasRank;

    /** @param callable(Member, list<string>): bool $hasRank Usually {@see \Civ13\Civ13::hasRank()}. */
    public function __construct(callable $hasRank)
    {
        $this->hasRank = \Closure::fromCallable($hasRank);
    }

    public function allows(Action $action, ?Member $member): bool
    {
        $ranks = $action instanceof HubOnly ? $action->ranks() : $action->tier()->ranks();
        if (! $ranks) {
            return true;
        }

        return $member !== null && ($this->hasRank)($member, $ranks);
    }
}
