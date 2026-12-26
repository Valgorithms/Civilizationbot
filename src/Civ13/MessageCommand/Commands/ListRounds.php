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
use Discord\Builders\Components\File;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

/**
 * Handles the "listrounds" command.
 */
class ListRounds extends Civ13MessageCommand
{
    public const ACCENT = 0x5865f2;
    public const ACCENT_EMPTY = 0x4f545c;

    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        return $message->reply($this->createBuilder());
    }

    /** Builds a Components V2 summary of recorded rounds per server with an attached `rounds.json` export. */
    public function createBuilder(): MessageBuilder
    {
        $rounds = [];
        $lines = [];
        $total = 0;

        foreach ($this->civ13->enabled_gameservers ?? [] as $gameserver) {
            $r = $gameserver->getRounds();
            if (! $r) {
                continue;
            }
            $name = (string) ($gameserver->name ?: $gameserver->key);
            $rounds[$name] = $r;
            $count = count($r);
            $total += $count;
            $latestIds = array_slice(array_reverse(array_keys($r)), 0, 5);
            $latestFormatted = implode(', ', array_map(static fn ($id): string => '`'.$id.'`', $latestIds));
            $lines[] = "- **{$name}**: {$count} ".($count === 1 ? 'round' : 'rounds')." · Latest: {$latestFormatted}";
        }

        $builder = Civ13::createBuilder(true)->setAllowedMentions(['parse' => []]);
        if ($rounds === []) {
            $container = Container::new()->setAccentColor(self::ACCENT_EMPTY)
                ->addComponent(TextDisplay::new("## 🕹️ Recorded Rounds\nNo round data has been recorded yet."));

            return $builder->addComponent($container);
        }

        $serverCount = count($rounds);
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## 🕹️ Recorded Rounds\n**{$total}** ".($total === 1 ? 'round' : 'rounds')." across **{$serverCount}** ".($serverCount === 1 ? 'server' : 'servers').'.'))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(mb_substr(implode("\n", $lines), 0, 3400)))
            ->addComponent(File::new('rounds.json'));

        return $builder
            ->addComponent($container)
            ->addFileFromContent('rounds.json', json_encode($rounds, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
    }
}
