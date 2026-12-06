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
use Civ13\Command\Param;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/** Staff lookup of the BYOND key a Discord user is linked to. */
final class Whois extends BaseAction
{
    /** @var \Closure(string): ?array */
    private \Closure $lookup;

    /** @param callable(string): ?array $lookup Discord ID to verified record (`ss13` field), or null. */
    public function __construct(callable $lookup)
    {
        $this->lookup = \Closure::fromCallable($lookup);
    }

    public function path(): array
    {
        return ['whois'];
    }

    public function category(): string
    {
        return 'Moderation';
    }

    public function label(): string
    {
        return 'Who is this?';
    }

    public function description(): string
    {
        return 'Show the BYOND key a Discord user is linked to';
    }

    public function params(): array
    {
        return [Param::user('user', 'The Discord user to look up')];
    }

    public function tier(): Tier
    {
        return Tier::Admin;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $id = (string) $invocation->arg('user');
        $record = ($this->lookup)($id);

        return resolve(Reply::text(
            ($record && ! empty($record['ss13']))
                ? "<@$id> is linked to `{$record['ss13']}`."
                : "<@$id> is not linked to a BYOND key, or the verified list hasn't loaded yet."
        ));
    }
}
