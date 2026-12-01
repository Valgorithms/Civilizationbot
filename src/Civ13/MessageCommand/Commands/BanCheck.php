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
use Civ13\GameServer;
use Civ13\MessageCommand\Civ13MessageCommand;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

/**
 * Handles the "bancheck" command.
 *
 * If no ckey is provided, attempts to use the verified SS13 ckey of the message author.
 *
 * Searches through enabled gameservers for ban records and responds with the results.
 *
 * If the user is found to be banned and does not already have the "Banished" role, assigns it.
 */
class BanCheck extends Civ13MessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        if (! $ckey = self::messageWithoutCommand($command, $message_filtered, true, true)) {
            if (! $ckey = $this->authorCkey($message)) {
                return $this->civ13->reply($message, 'Wrong format. Please try `bancheck [ckey]`.');
            }
        }
        if (is_numeric($ckey)) {
            if (! $item = $this->civ13->verifier->get('discord', $ckey)) {
                return $this->civ13->reply($message, "No ckey found for Discord ID `$ckey`.");
            }
            $ckey = $item['ss13'];
        }

        return ($content = $this->createContent($ckey))
            ? $this->civ13->reply($message, $content, 'bancheck.txt')
            : $message->react('🔥');
    }

    /**
     * Scans every enabled game server's ban file for `$ckey` and builds the reply text.
     *
     * @return string|false The formatted ban listing (or a "no bans" line), or false if a ban file could not be read.
     */
    protected function createContent(string $ckey): string|false
    {
        $content = '';
        $found = false;
        foreach ($this->civ13->enabled_gameservers as &$gameserver) {
            if (! $this->fillContent($gameserver, $content, $found, $ckey)) {
                return false;
            }
        }
        if (! $found) {
            $content .= "No bans were found for `$ckey`.".PHP_EOL;
        }
        $this->updateBanished($found, $ckey);

        return $content;
    }

    /**
     * Appends one game server's matching ban lines for `$ckey` to `$content`.
     *
     * @param GameServer $gameserver Server whose ban file is scanned.
     * @param string     $content    Accumulator for reply text (by reference).
     * @param bool       $found      Set to true if any ban matched (by reference).
     * @param string     $ckey       The ckey to match (case-insensitively).
     *
     * @return bool False if the ban file could not be opened, true otherwise.
     */
    protected function fillContent(GameServer &$gameserver, string &$content, bool &$found, string $ckey): bool
    {
        if (! touch($gameserver->basedir.Civ13::bans) || ! $file = @fopen($gameserver->basedir.Civ13::bans, 'r')) {
            $this->logger->warning('Could not open `'.$gameserver->basedir.Civ13::bans.'` for reading.');

            return false;
        }
        while (($fp = fgets($file, 4096)) !== false) {
            $linesplit = explode(';', trim(str_replace('|||', '', $fp))); // $split_ckey[0] is the ckey
            if (isset($linesplit[8]) && ($linesplit[8] === strtolower($ckey))) {
                $found = true;
                $type = $linesplit[0];
                $reason = $linesplit[3];
                $admin = $linesplit[4];
                $date = $linesplit[5];
                $duration = $linesplit[7];
                $content .= "`$date`: `$admin` `$type` banned `$ckey` from `{$gameserver->name}` for `{$duration}` with the reason `$reason`".PHP_EOL;
            }
        }
        fclose($file);

        return true;
    }

    /**
     * Grants the "Banished" role to `$ckey`'s verified member when a ban was found.
     *
     * @return PromiseInterface|null The role-add promise, or null when there is nothing to do.
     */
    protected function updateBanished(bool $found, string $ckey): ?PromiseInterface
    {
        if (! $this->civ13->canWriteDiscordRoles() || ! isset($this->civ13->role_ids['Banished'])) {
            return null;
        }
        if (! $member = $this->civ13->verifier->getVerifiedMember($ckey)) {
            return null;
        }
        if ($found && ! $member->roles->has($this->civ13->role_ids['Banished'])) {
            return $this->civ13->addDiscordRole($member, $this->civ13->role_ids['Banished']);
        }

        //if (! $found && $member->roles->has($this->civ13->role_ids['Banished'])) return $this->civ13->removeDiscordRole($member, $this->civ13->role_ids['Banished']); // They might be banned on a disabled server
        return null;
    }
}
