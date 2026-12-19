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

namespace Civ13\Command\Legacy;

/**
 * Plain names and descriptions for the older `!` commands, so the menu says
 * what each one does and what to type. Commands made once per game server
 * (`<key>ranking`, `<key>restart` ...) are matched by their suffix and named
 * after the server.
 *
 * An entry is [name, description, input]: input is null when the command takes
 * nothing (the menu shows Run), else [what to type, required].
 */
final class Catalog
{
    /** Older commands the menu already offers in a newer form; they stay typeable. */
    public const HIDDEN = ['help', 'commands', 'ping'];

    /** @var array<string, array{0: string, 1: string, 2: ?array{0: string, 1: bool}}> */
    public const COMMANDS = [
        // Players
        'approveme' => ['Verify my account', 'Links your Discord to your BYOND account and gives you the Verified role.', ['Your BYOND username (ckey)', true]],
        'verifyme' => ['Verify my SS14 account', 'Links your Discord to your Space Station 14 account.', null],
        'ckey' => ['Who is linked', 'Shows which BYOND account a Discord user is linked to. Leave empty for your own.', ['A ckey or Discord ID; empty for yourself', false]],
        'bancheck' => ['Check bans', 'Checks whether a BYOND account is banned on our servers. Leave empty for your own.', ['A ckey; empty for yourself', false]],
        'bancheck_centcom' => ['Check other communities\' bans', 'Looks up a BYOND account\'s bans on other SS13 communities (CentCom).', ['A ckey; empty for yourself', false]],
        'getround' => ['Round details', 'Shows who played in a past round and when it started and ended.', ['The round (game) ID', true]],
        'checkip' => ['Server address', 'Shows the public IP address of the game servers.', null],
        'ooc' => ['Send OOC chat', 'Sends an OOC message into the game. Works in a server\'s #ooc channel.', ['Your message', true]],
        'asay' => ['Send admin chat', 'Sends a message to in-game admin chat. Works in a server\'s #asay channel.', ['Your message', true]],
        'insult' => ['Insult', 'Replies with a random insult. Just for fun.', null],
        'civ13medals' => ['My medals', 'Lists the medals a BYOND account has earned. Leave empty for your own.', ['A ckey; empty for yourself', false]],
        'civ13brmedals' => ['My battle royale medals', 'Lists battle royale medals for a BYOND account. Leave empty for your own.', ['A ckey; empty for yourself', false]],

        // Staff
        'listverified' => ['Verified list', 'Sends the list of verified accounts as a file.', null],
        'cpu' => ['CPU use', 'Shows how busy the bot\'s computer is.', null],
        'ckeyinfo' => ['Account history', 'Shows a ckey\'s known alts, IPs, computer IDs and first and last seen dates.', ['A ckey', true]],
        'ckey2discord' => ['Find Discord from ckey', 'Shows which Discord user a BYOND account is linked to.', ['A ckey', true]],
        'discord2ckey' => ['Find ckey from Discord', 'Shows which BYOND account a Discord user is linked to.', ['A Discord ID', true]],
        'dm' => ['Message a player', 'Sends a private admin message to a player in game.', ['ckey; message', true]],
        'pm' => ['Message a player', 'Sends a private admin message to a player in game.', ['ckey; message', true]],
        'globalooc' => ['OOC to every server', 'Sends one OOC message to every game server.', ['Your message', true]],
        'globalasay' => ['Admin chat to every server', 'Sends one admin chat message to every game server.', ['Your message', true]],
        'permit' => ['Permit a new account', 'Lets a ckey join even though the BYOND account is too new.', ['A ckey', true]],
        'unpermit' => ['Remove a permit', 'Takes back a permit given with Permit a new account.', ['A ckey', true]],
        'revoke' => ['Remove a permit', 'Takes back a permit given with Permit a new account.', ['A ckey', true]],
        'permitted' => ['Permitted accounts', 'Lists the ckeys allowed to join despite a new BYOND account.', null],
        'listbans' => ['Ban list', 'Sends each server\'s ban list as a file.', null],
        'softban' => ['Block verification', 'Stops a ckey or Discord ID from getting verified.', ['A ckey or Discord ID', true]],
        'unsoftban' => ['Allow verification', 'Undoes Block verification for a ckey or Discord ID.', ['A ckey or Discord ID', true]],
        'ban' => ['Ban on all servers', 'Bans a ckey from every game server.', ['ckey; duration; reason', true]],
        'unban' => ['Unban on all servers', 'Lifts a ckey\'s ban on every game server.', ['A ckey', true]],
        'maplist' => ['Map list', 'Sends the list of maps as a file.', null],
        'listadmins' => ['Admin list', 'Sends each server\'s admin list as a file.', null],
        'factionlist' => ['Faction list', 'Sends each server\'s faction list as a file.', null],
        'getrounds' => ['Rounds played', 'Lists the rounds a verified player took part in.', ['A Discord ID or ckey', true]],
        'poll' => ['Post a poll', 'Posts a ready-made Discord poll.', ['The poll\'s name', true]],
        'civ13logs' => ['Game logs', 'Browses a server\'s log folders and sends a log file.', ['server;folder;file (empty lists servers)', false]],
        'civ13playerlogs' => ['Player logs', 'Sends a server\'s player log file.', ['The server key', true]],
        'campaignveterans' => ['Campaign veterans', 'Lists the ckeys of campaign veterans.', null],
        'parole' => ['Parole', 'Puts a member on parole and logs it.', ['A Discord ID or mention', true]],
        'release' => ['End parole', 'Takes a member off parole and logs it.', ['A Discord ID or mention', true]],

        // Ambassadors
        'cv2poll' => ['Server poll', 'Starts or stops the bot\'s Components V2 poll.', ['start or stop', true]],
        'tests' => ['Staff tests', 'Lists, adds, posts and removes questions of staff application tests.', ['e.g. list key, add key question, post key 3', false]],
        'fullbancheck' => ['Ban check everyone', 'Runs a ban check on every verified member.', null],
        'updatebans' => ['Sync bans', 'Copies bans between servers from their player logs.', null],
        'fixroles' => ['Fix roles', 'Makes the Verified role match who is actually verified: adds or removes it.', null],
        'panic_bunker' => ['Panic bunker', 'Turns the panic bunker on or off: only verified players may join.', null],
        'serverstatus' => ['Server status', 'Posts the status of every game server.', null],
        'fortresses' => ['Fortress Mode fortresses', 'Lists the Pocket Stronghold fortresses: running, waiting for a slot and asleep.', null],
        'newmembers' => ['Newest members', 'Sends the 10 newest Discord members as a file.', null],
        'fullaltcheck' => ['Alt check everyone', 'Lists ckeys of members who have more than one account.', null],
        'togglerelaymethod' => ['Chat relay method', 'Switches how game chat reaches Discord: file or webhook.', ['file or webhook', false]],
        'listrounds' => ['Round list', 'Lists the recorded rounds of every server.', null],
        'updateadmins' => ['Update admins', 'Rewrites the servers\' admin lists from the staff roles.', null],
        'reloadconfig' => ['Reload settings', 'Restarts the bot so it reads its profile and settings again.', null],
        'pullrepo' => ['Pull game code', 'Pulls the latest game code into the servers\' folder.', null],
        'byondage' => ['BYOND account age', 'Shows when a BYOND account was made.', ['A ckey', true]],
        'civ13listmedals' => ['All medals', 'Sends the medal records as a file.', null],

        // Technical
        'botstats' => ['Bot stats', 'Shows the bot\'s uptime, memory and other running stats.', null],
        'stats' => ['Bot stats', 'Shows the bot\'s uptime, memory and other running stats.', null],
        'updatedeps' => ['Update bot libraries', 'Updates the bot\'s PHP libraries.', null],
        'stop' => ['Stop the bot', 'Shuts the bot down. Start it again from the launcher.', null],
        'ip_data' => ['IP lookup', 'Looks up where an IP address is and who runs it.', ['An IP address', true]],
        'botlog' => ['Bot log', 'Sends the bot\'s log file.', null],
        'output' => ['Bot output', 'Sends the bot\'s console output file.', null],
        'httphelp' => ['Web endpoints', 'Lists the bot\'s web addresses and what they do.', null],
        'dumpsessions' => ['Web sign-in sessions', 'Sends the stored Discord sign-in sessions.', null],
        'cleanupgamelogs' => ['Clean up game logs', 'Deletes old game log files on every server.', null],
        'playerlist' => ['Who is online', 'Lists every player on every server.', null],
        'civ13register' => ['Link accounts', 'Links a BYOND account to a Discord ID by hand.', ['ckey; Discord ID', true]],
        'civ13unverify' => ['Unlink accounts', 'Removes a verified link.', ['A ckey or Discord ID', true]],
        'civ14register' => ['Link SS14 accounts', 'Links an SS14 account to a Discord ID by hand.', ['SS14 name; Discord ID', true]],
        'civ14unverify' => ['Unlink SS14 accounts', 'Removes a verified SS14 link.', ['An SS14 name or Discord ID', true]],
        'dumpappcommands' => ['Registered slash commands', 'Lists the slash commands Discord has for the bot.', null],
        'ages' => ['BYOND account ages', 'Sends every known BYOND account age as a file.', null],
        'joinroles' => ['Give join roles', 'Registers waiting members and gives verified members their roles.', null],
        'ts' => ['TypeSpess server', 'Starts or stops the TypeSpess server.', ['on or off', true]],
        'ss14' => ['SS14 server', 'Starts or stops the SS14 server.', ['on or off', true]],
    ];

    /**
     * Commands made for each game server, by suffix. `{server}` is the server's name.
     *
     * @var array<string, array{0: string, 1: string, 2: ?array{0: string, 1: bool}}>
     */
    public const PER_SERVER = [
        'hoststatus' => ['{server}: host status', 'Shows whether {server} is running, as its host sees it.', null],
        'host' => ['{server}: start', 'Starts {server}.', null],
        'kill' => ['{server}: stop', 'Stops {server} right away.', null],
        'restart' => ['{server}: restart', 'Restarts {server}.', null],
        'update' => ['{server}: update', 'Pulls and compiles the latest code for {server} while it is stopped.', null],
        'deploy' => ['{server}: deploy', 'Updates the host and restarts every region but the gateway. Asks to confirm.', ['status, or empty to start', false]],
        'manage' => ['{server}: launcher', 'Runs a launcher management command for {server}.', ['The launcher command', false]],
        'activity' => ['{server}: weekly activity', 'Shows this week\'s player activity totals for {server}.', null],
        'karma' => ['{server}: karma', 'Shows a player\'s karma on {server}. Staff channel only.', ['A ckey', true]],
        'mapswap' => ['{server}: change map', 'Switches {server} to another map.', ['The map name', true]],
        'panic' => ['{server}: panic bunker', 'Turns {server}\'s panic bunker on or off.', null],
        'unban' => ['{server}: unban', 'Lifts a ckey\'s ban on {server}.', ['A ckey or Discord ID', true]],
        'ban' => ['{server}: ban', 'Bans a ckey from {server}.', ['ckey; duration; reason', true]],
        'ranking' => ['{server}: top players', 'Shows the top players by medal score on {server}.', null],
        'rank' => ['{server}: my rank', 'Shows a player\'s rank on {server}. Leave empty for your own.', ['A ckey; empty for yourself', false]],
        'medals' => ['{server}: medals', 'Lists the medals a player earned on {server}.', ['A ckey; empty for yourself', false]],
    ];

    /**
     * What the menu shows for a command.
     *
     * @param  array<string, string> $servers Game server key => name.
     * @return ?array{0: string, 1: string, 2: ?array{0: string, 1: bool}}
     */
    public static function describe(string $endpoint, array $servers = []): ?array
    {
        $endpoint = strtolower($endpoint);
        // A server key and suffix win over a plain name: `tdmban` must not read as `ban`.
        uksort($servers, static fn (string $a, string $b) => strlen($b) <=> strlen($a));
        foreach ($servers as $key => $name) {
            $key = strtolower((string) $key);
            if ($key === '' || ! str_starts_with($endpoint, $key)) {
                continue;
            }
            $suffix = substr($endpoint, strlen($key));
            if (isset(self::PER_SERVER[$suffix])) {
                [$label, $about, $input] = self::PER_SERVER[$suffix];
                $name = trim((string) $name) !== '' ? trim((string) $name) : $key;

                return [str_replace('{server}', $name, $label), str_replace('{server}', $name, $about), $input];
            }
        }

        return self::COMMANDS[$endpoint] ?? null;
    }

    /** How the command is typed: `!ban`, or `@Bot ban` when the prefix is a name. */
    public static function typed(string $prefix, string $endpoint): string
    {
        return $prefix.(preg_match('/\w$/u', $prefix) ? ' ' : '').$endpoint;
    }

    /** A readable name for a command the catalog doesn't know. */
    public static function humanize(string $endpoint): string
    {
        $words = trim(preg_replace('/[_\s-]+/', ' ', $endpoint));

        return ucfirst($words !== '' ? $words : $endpoint);
    }
}
