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
 * Handles the "Unban" command.
 */
class UnBan extends Civ13MessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        $item = null;
        if (is_numeric($ckey = Civ13::sanitizeInput($message_filtered['message_content_lower'] = substr($message_filtered['message_content_lower'], strlen(trim($command)))))) {
            if (! $item = $this->civ13->verifier->getVerifiedItem($ckey)) {
                if (! $account = $this->civ13->banAccount($ckey)) {
                    return $this->civ13->reply($message, "No data found for Discord ID `$ckey`.");
                }
                $admin = $this->authorName($message);

                return $this->civ13->unban($account, $admin)->then(
                    fn () => $this->civ13->reply($message, "`$admin` queued an unban for <@$ckey>, who has no BYOND key linked."),
                    fn (\Throwable $error) => $this->civ13->reply($message, 'Unban failed; some destinations may already have queued the request.')
                );
            }
        }
        $item ??= $this->civ13->verifier->getVerifiedItem($ckey);
        if (! $item) {
            return $this->civ13->reply($message, "No data found for input `$ckey`.");
        }
        $ckey = $item['ss13'];
        if (isset($this->civ13->verifier) && ! $message->member->roles->has($this->civ13->role_ids['Ambassador']) && ! $this->civ13->verifier->isVerified($ckey)) {
            return $this->civ13->reply($message, "No verified data found for ID `$ckey`. Byond user must verify with `approveme` first.");
        }
        if (! isset($this->civ13->ages[$ckey]) && ! Byond::isValidCkey($ckey)) {
            return $this->civ13->reply($message, "Byond username `$ckey` does not exist.");
        }
        $admin = $this->authorName($message);
        return $this->civ13->unban($ckey, $admin)->then(
            fn () => $this->civ13->reply($message, "`$admin` queued an unban for `$ckey`."),
            fn (\Throwable $error) => $this->civ13->reply($message, 'Unban failed; some destinations may already have queued the request.')
        );
    }
}
