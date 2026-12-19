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

use Civ13\FortressDirectory;
use Civ13\MessageCommand\Civ13GameServerMessageCommand;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

/**
 * Handles the "fortresses" command: Pocket Stronghold's Fortress Mode fortresses, read from the lobby's
 * fortress store (FortressDirectory). Anyone may ask; whitelists and join requests are never shown.
 */
class FortressList extends Civ13GameServerMessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        $directory = FortressDirectory::read($this->gameserver->basedir);

        return $this->civ13->reply($message, $directory === null
            ? 'The Fortress lobby has no fortress list yet.'
            : FortressDirectory::describe($directory));
    }
}
