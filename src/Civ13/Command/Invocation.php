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
 * Everything a command needs about one call, whatever started it.
 */
final class Invocation
{
    public const SOURCE_SLASH = 'slash';
    public const SOURCE_PREFIX = 'prefix';
    /** A card shared to the channel: the command should leave out private controls. */
    public const SOURCE_SHARE = 'share';
    public const SOURCE_HUB = 'hub';

    /**
     * @param array<string, string|int|bool|null> $args Coerced arguments by parameter name.
     */
    public function __construct(
        public readonly string $source,
        public readonly string $userId,
        public readonly ?Member $member,
        public readonly array $args = [],
        public readonly ?string $guildId = null,
        public readonly ?string $channelId = null,
    ) {
    }

    public function arg(string $name): string|int|bool|null
    {
        return $this->args[$name] ?? null;
    }
}
