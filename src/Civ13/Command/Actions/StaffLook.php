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
use Civ13\World\ViewPictures;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civstaff look <player> [slot]`: the 15x15 tiles around any player's
 * character, for staff. The bot only offers it to staff roles; the world
 * checks again that the asker's own verified key holds a moderator or admin
 * rank there, and logs who looked at whom.
 */
final class StaffLook extends BaseAction
{
    public const KEY = 'look';

    public function __construct(private ViewPictures $pictures)
    {
    }

    public function path(): array
    {
        return ['look'];
    }

    public function category(): string
    {
        return 'Moderation';
    }

    public function label(): string
    {
        return "Look around a player's character";
    }

    public function description(): string
    {
        return "See the 15x15 tiles around a player's character in game right now";
    }

    public function tier(): Tier
    {
        return Tier::Admin;
    }

    public function params(): array
    {
        return [
            Param::string('player', 'The player\'s BYOND key', true, 32),
            Param::integer('slot', 'A character slot, 1 to 4 (leave out for the one they play now)', false),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('Use `/civstaff look`; the picture is only shown to you.'));
        }
        $value = $invocation->arg('value');
        if (is_string($value) && preg_match('/^([a-z0-9]{1,22})-([0-4])$/D', $value, $m) === 1) {
            [$ckey, $slot] = [$m[1], $m[2] === '0' ? null : (int) $m[2]];
        } else {
            $ckey = strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) $invocation->arg('player')) ?? '');
            $slot = $invocation->arg('slot');
        }
        if ($ckey === '' || strlen($ckey) > 30 || ($slot !== null && (! is_int($slot) || $slot < 1 || $slot > 4))) {
            return resolve(Reply::error('Give a BYOND key and, if you like, a character slot from 1 to 4.'));
        }
        $refresh = strlen($ckey) <= 22 ? CustomId::act(self::KEY, $ckey.'-'.($slot ?? 0)) : null;

        return $this->pictures->view($invocation->userId, $slot, $ckey)->then(
            fn (array $seen) => CharacterLook::card($seen, $refresh, "Player $ckey. Only you see this, and the game logs it."),
            fn (\Throwable $e) => CharacterLook::failure($e)
        );
    }
}
