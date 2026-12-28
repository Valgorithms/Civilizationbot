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

use Civ13\MessageCommand\Civ13MessageCommand;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

/**
 * Handles the "approveme" command.
 */
class ApproveMe extends Civ13MessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        if (! $this->civ13->canWriteDiscordRoles()) {
            return $this->civ13->reply($message, \Civ13\Civ13::DISCORD_ROLE_AUTHORITY_MESSAGE);
        }

        if (isset($this->civ13->role_ids['Verified']) && $message->member->roles->has($this->civ13->role_ids['Verified'])) {
            return $this->civ13->reply($message, 'You already have the verification role!');
        }
        if ($item = $this->civ13->verifier->getVerifiedItem($message->author)) {
            return $this->civ13->replaceDiscordRoles($message->member, [$this->civ13->role_ids['Verified']], "approveme {$item['ss13']}")
                ->then(static fn () => $message->react('👍'));
        }
        if (! $ckey = self::messageWithoutCommand($command, $message_filtered, true, true)) {
            return $this->civ13->reply($message, 'Invalid format! Please use the format `approveme ckey`, or run the `/civ verify` slash command and click **Get in-game code** to get a private code for verifying from inside the game.');
        }

        return $this->civ13->reply($message, $this->civ13->verifier->process($ckey, $message->user_id, $message->member));
    }
}
