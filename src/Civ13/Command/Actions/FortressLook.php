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
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\World\FortressPlay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ fortress look [center] [fortress]`: renders a live 15x15 snapshot of
 * an awake PS13 fortress slot via `discord_view` (`swift=1`) and
 * `launcher-render.json`. Private, requiring a Discord-linked BYOND key.
 */
final class FortressLook extends BaseAction
{
    public const KEY = 'fortress.look';

    public function __construct(private FortressPlay $fortress)
    {
    }

    public function path(): array
    {
        return ['fortress', 'look'];
    }

    public function category(): string
    {
        return 'Fortress';
    }

    public function label(): string
    {
        return 'Look at fortress';
    }

    public function description(): string
    {
        return 'See a 15x15 snapshot around your dwarf or the embark in a running fortress';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function params(): array
    {
        return [
            Param::choice('center', 'What to center the snapshot on', [
                'Your dwarf' => 'dwarf',
                'Embark / fortress' => 'embark',
            ], false),
            Param::string('fortress', 'Fortress name or 8-character ID (leave out for the active one)', false, 64),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('Looking at a fortress is private. Use `/civ fortress look`.'));
        }
        $ckey = $this->fortress->ckeyFor($invocation->userId);
        if ($ckey === null) {
            return resolve(Reply::error("Your Discord account isn't linked to a BYOND key yet. Join the game and click **Verify Discord**, or use `/civ verify`."));
        }

        $value = $invocation->arg('value');
        $center = is_string($value) && in_array($value, FortressPlay::CENTERS, true)
            ? $value
            : strtolower((string) ($invocation->arg('center') ?? 'dwarf'));
        if (! in_array($center, FortressPlay::CENTERS, true)) {
            return resolve(Reply::error('Choose `dwarf` or `embark`.'));
        }
        $wantedRaw = $invocation->arg('fortress');
        $wanted = is_string($wantedRaw) && trim($wantedRaw) !== '' ? trim($wantedRaw) : null;

        $prefix = CustomId::activePrefix();

        return $this->fortress->look($ckey, $center, FortressPlay::DEFAULT_RADIUS, $wanted)->then(
            fn (array $seen) => CharacterLook::card($seen, CustomId::act(self::KEY, $center, $prefix), 'Only you see this.'),
            fn (\Throwable $e) => CharacterLook::failure($e)
        );
    }
}
