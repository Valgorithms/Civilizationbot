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
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\Thumbnail;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

/**
 * Handles the "getrounds" command.
 */
class GetRounds extends Civ13MessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        if (! $ckey = self::messageWithoutCommand($command, $message_filtered, true, true)) {
            return $this->civ13->reply($message, 'Invalid format! Please use the format: getrounds `ckey`');
        }
        if (! $item = $this->civ13->verifier->getVerifiedItem($ckey)) {
            return $this->civ13->reply($message, "No verified data found for ID `$ckey`.");
        }
        $rounds = [];
        foreach ($this->civ13->enabled_gameservers as $gameserver) {
            if ($r = $gameserver->getRounds([$item['ss13']])) {
                $rounds[$gameserver->name] = $r;
            }
        }
        if (! $rounds) {
            return $this->civ13->reply($message, 'No data found for that ckey.');
        }
        $user = $this->civ13->verifier->getVerifiedUser($item);
        $title = $user ? "## Rounds for {$user->username}\n-# `{$item['ss13']}` · <@{$user->id}>" : "## Rounds for `{$item['ss13']}`";
        $container = Container::new()->setAccentColor(0x5865f2);
        if ($user && ! empty($user->avatar)) {
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($title))
                    ->setAccessory(Thumbnail::new($user->avatar)->setDescription("Discord avatar for {$user->username}"))
            );
        } else {
            $container->addComponent(TextDisplay::new($title));
        }

        $lines = [];
        foreach ($rounds as $server_name => $serverRounds) {
            $lines[] = "• **{$server_name}:** ".count($serverRounds).' round'.(count($serverRounds) === 1 ? '' : 's');
        }
        $container->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(implode("\n", $lines)));

        return $message->reply(
            Civ13::createBuilder(true)
                ->setIsComponentsV2Flag(true)
                ->addComponent($container)
        );
    }
}
