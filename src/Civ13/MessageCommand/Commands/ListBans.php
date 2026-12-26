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
 * Handles the "listbans" command.
 */
class ListBans extends Civ13MessageCommand
{
    public const int MAX_FILES = 10;

    protected const string TITLE = 'Civ13 Bans';
    protected const string UNAVAILABLE = 'No ban lists are available right now.';
    protected const string ACCENT_COLOR_DEFAULT = 'f1c40f';
    protected const string ACCENT_COLOR_ERROR = 'e91e63';

    protected Container $container;

    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        return $message->reply($this->createBuilder());
    }

    /** Builds the components-v2 reply that attaches up to {@see self::MAX_FILES} enabled server `bans.txt` files. */
    public function createBuilder(): MessageBuilder
    {
        $builder = Civ13::createBuilder(true);

        return $builder->addComponent($this->createContainer($builder));
    }

    /** Attaches up to Discord's 10-file limit and summarizes every enabled server's ban list. */
    private function createContainer(MessageBuilder $builder): Container
    {
        $this->container = Container::new()->setAccentColor(self::ACCENT_COLOR_DEFAULT)->addComponent(
            TextDisplay::new('## '.self::TITLE)
        );

        $summaryLines = [];
        $usedNames = [];
        $attached = 0;
        $omitted = [];

        foreach ($this->civ13->enabled_gameservers as $gameserver) {
            if (! $bans = $gameserver->listbans()) {
                continue;
            }
            $entries = count(array_filter(
                preg_split('/\r\n|\r|\n/', trim($bans)) ?: [],
                static fn (string $line): bool => trim($line) !== ''
            ));
            $label = $gameserver->name ?: $gameserver->key;
            $summaryLines[] = '- **'.$label.'**: '.$entries.' '.($entries === 1 ? 'ban' : 'bans');

            if ($attached >= self::MAX_FILES) {
                $omitted[] = $label;
                continue;
            }

            $base = ListAdmins::safeFilename((string) ($gameserver->key ?: $gameserver->name), '_bans.txt');
            $filename = $base;
            for ($n = 2; isset($usedNames[$filename]); $n++) {
                $filename = substr($base, 0, -9)."_{$n}_bans.txt";
            }
            $usedNames[$filename] = true;

            $builder->addFileFromContent($filename, $bans);
            $this->container->addComponent(File::new($filename));
            $attached++;
        }

        if ($attached === 0) {
            return $this->container
                ->addComponent(TextDisplay::new(self::UNAVAILABLE))
                ->setAccentColor(self::ACCENT_COLOR_ERROR);
        }

        $summary = implode("\n", $summaryLines);
        if ($omitted !== []) {
            $summary .= "\n\n-# Showing the first ".self::MAX_FILES.' files (Discord attachment limit). Not attached: '.implode(', ', $omitted).'.';
        }

        $this->container->addComponents([
            Separator::new(),
            TextDisplay::new(mb_substr($summary, 0, 3500)),
        ]);

        return $this->container;
    }
}
