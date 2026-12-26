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
use Civ13\DiscordEntry;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civstaff discord-play`: turns playing from Discord without a BYOND key on
 * or off, and lets single Discord users in or keeps them out. The buttons on a
 * review card ({@see DiscordEntry}) run it too.
 */
final class DiscordPlay extends BaseAction
{
    private const UNSAVED = "That couldn't be saved, so nothing changed. Check the bot's log.";

    public function __construct(private DiscordEntry $entry, private bool $relayed = false)
    {
    }

    public function path(): array
    {
        return [DiscordEntry::KEY];
    }

    public function category(): string
    {
        return 'Moderation';
    }

    public function label(): string
    {
        return 'Play without a BYOND key';
    }

    public function description(): string
    {
        return 'Who may play from Discord without a BYOND key: turn it on or off, let someone in or refuse them';
    }

    public function tier(): Tier
    {
        return Tier::Admin;
    }

    public function params(): array
    {
        return [
            Param::choice('do', 'What to do (leave out to see how it stands)', ['Show' => 'show', 'Turn on' => 'on', 'Turn off' => 'off', 'Let in' => 'allow', 'Refuse' => 'refuse'], false),
            Param::user('user', 'The Discord user to let in or refuse', false),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if ($this->relayed) {
            return resolve(Reply::error('This bot relays Discord-only play checks to the main Civ13 bot. Run `/civstaff discord-play` on the main bot instead.'));
        }
        [$do, $user] = [$invocation->arg('do') ?? 'show', $invocation->arg('user')];
        $value = $invocation->arg('value');
        if (is_string($value)) {
            if (preg_match('/^([ar])-([0-9]{17,20})$/D', $value, $m) !== 1) {
                return resolve(Reply::error('That button no longer works.'));
            }
            [$do, $user] = [$m[1] === 'a' ? 'allow' : 'refuse', $m[2]];
        }
        if ($do === 'on' || $do === 'off') {
            try {
                $this->entry->turn($do === 'on');
            } catch (\RuntimeException) {
                return resolve(Reply::error(self::UNSAVED));
            }

            return resolve(Reply::text($do === 'on'
                ? 'People without a BYOND key can now play from Discord.'
                : 'People without a BYOND key can no longer play from Discord. Anyone playing now is stopped within ten minutes.'));
        }
        if ($do === 'allow' || $do === 'refuse') {
            if (! is_string($user) || ! DiscordEntry::validId($user)) {
                return resolve(Reply::error('Say which Discord user.'));
            }
            try {
                $this->entry->decide($user, $do === 'allow', $invocation->userId);
            } catch (\RuntimeException) {
                return resolve(Reply::error(self::UNSAVED));
            }

            return resolve(Reply::text($do === 'allow'
                ? "<@$user> may play without a BYOND key. They still need to be in the Civ13 Discord server and not banned."
                : "<@$user> can't play without a BYOND key. If they are playing now, they are stopped within ten minutes.")->under());
        }
        $text = 'Playing from Discord without a BYOND key is **'.($this->entry->enabled() ? 'on' : 'off').'**.';
        if (is_string($user) && DiscordEntry::validId($user)) {
            $row = $this->entry->account($user);
            $by = $row !== null && $row['by'] !== '' ? " by <@{$row['by']}>" : '';
            $text .= "\n<@$user>: ".match ($row['state'] ?? null) {
                'in' => 'approved automatically',
                'allowed' => "let in$by",
                'refused' => "refused$by",
                default => 'no decision yet',
            }.'.';
        }
        $waiting = $this->entry->waiting();
        if ($waiting) {
            $more = count($waiting) - DiscordEntry::MAX_LISTED;
            $text .= "\nWaiting for staff: ".implode(', ', array_map(static fn (string $id): string => "<@$id>", array_slice($waiting, 0, DiscordEntry::MAX_LISTED))).($more > 0 ? " and $more more" : '').'.';
        }

        return resolve(Reply::text($text, 'Play from Discord'));
    }
}
