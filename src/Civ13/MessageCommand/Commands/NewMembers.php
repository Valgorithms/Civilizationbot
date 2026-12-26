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

namespace Civ13\MessageCommand\Commands;

use Civ13\Civ13;
use Civ13\MessageCommand\Civ13MessageCommand;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

/**
 * Handles the "newmembers" command.
 */
class NewMembers extends Civ13MessageCommand
{
    public const ACCENT = 0x5865f2;

    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        $newest = $message->guild->members
            ->sort(static fn (Member $a, Member $b): int => ($b->joined_at?->getTimestamp() ?? 0) <=> ($a->joined_at?->getTimestamp() ?? 0))
            ->slice(0, 10);

        return $message->reply(self::buildCard($newest));
    }

    /**
     * Builds a Components V2 card listing the 10 newest members with Discord relative timestamps.
     *
     * @param iterable<Member|object> $members
     */
    public static function buildCard(iterable $members): MessageBuilder
    {
        $list = [];
        foreach ($members as $member) {
            $list[] = $member;
        }
        usort($list, static fn ($a, $b): int => ($b->joined_at?->getTimestamp() ?? 0) <=> ($a->joined_at?->getTimestamp() ?? 0));
        $list = array_slice($list, 0, 10);

        $lines = [];
        foreach ($list as $i => $member) {
            $rank = $i + 1;
            $username = (string) ($member->user->username ?? $member->username ?? 'Unknown');
            $id = (string) ($member->id ?? '');
            $ts = $member->joined_at?->getTimestamp();
            $when = is_int($ts) && $ts > 0 ? "<t:{$ts}:R>" : 'Unknown';
            $mention = $id !== '' ? " (<@{$id}>)" : '';
            $lines[] = "{$rank}. **{$username}**{$mention} · Joined {$when}";
        }

        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new('## 🆕 Newest Members'))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new($lines !== [] ? implode("\n", $lines) : 'No members found in cache.'));

        return Civ13::createBuilder(true)
            ->setAllowedMentions(['parse' => []])
            ->addComponent($container);
    }
}
