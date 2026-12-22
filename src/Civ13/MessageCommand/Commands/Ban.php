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

use Byond\Byond;
use Civ13\Civ13;
use Civ13\MessageCommand\Civ13MessageCommand;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

/**
 * Handles the "ban" command.
 */
class Ban extends Civ13MessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        // The reason is relayed to the player as written, so only the ckey is normalised.
        $split_message = array_map('trim', explode(';', self::messageWithoutCommand($command, $message_filtered), 3));
        if (! $split_message[0] = Civ13::sanitizeInput($split_message[0])) {
            return $this->civ13->reply($message, 'Missing ban ckey! Please use the format `ban ckey; duration; reason`');
        }
        if (! \Civ13\DiscordEntry::validId($split_message[0]) && ! isset($this->civ13->ages[$split_message[0]]) && ! Byond::isValidCkey($split_message[0])) {
            return $this->civ13->reply($message, "Byond username `{$split_message[0]}` does not exist.");
        }
        if (! isset($split_message[1]) || ! $split_message[1]) {
            return $this->civ13->reply($message, 'Missing ban duration! Please use the format `ban ckey; duration; reason`');
        }
        if (! isset($split_message[2]) || ! $split_message[2]) {
            return $this->civ13->reply($message, 'Missing ban reason! Please use the format `ban ckey; duration; reason`');
        }
        $arr = ['ckey' => $split_message[0], 'duration' => $split_message[1], 'reason' => $split_message[2]." Appeal at {$this->civ13->discord_formatted}"];

        return $this->civ13->reply($message, $this->civ13->ban($arr, $this->authorCkey($message)));
    }
}
