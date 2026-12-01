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
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

/**
 * Handles the "joinroles" command.
 */
class JoinRoles extends Civ13MessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        if (! $this->civ13->canWriteDiscordRoles()) {
            return $this->civ13->reply($message, \Civ13\Civ13::DISCORD_ROLE_AUTHORITY_MESSAGE);
        }

        $this->civ13->verifier->getVerified();
        foreach ($this->civ13->verifier->provisional as $item) {
            $this->civ13->verifier->provisionalRegistration($item['ss13'], $item['discord']);
        } // Attempt to register all provisional user
        if ($guild = $this->civ13->discord->guilds->get('id', $this->civ13->civ13_guild_id)) {
            foreach ($guild->members as $member) {
                /** @var Member $member */
                if (! $member->user->bot && ! (isset($this->civ13->role_ids['Verified']) && $member->roles->has($this->civ13->role_ids['Verified'])) && ! (isset($this->civ13->role_ids['SS14 Verified']) && $member->roles->has($this->civ13->role_ids['SS14 Verified']))) {
                    $this->civ13->verifier->joinRoles($member, false);
                }
            }
        }

        return $message->react('👍');
    }
}
