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
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message;
use Discord\Parts\Embed\Embed;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

/**
 * Handles the "getround" command.
 *
 * Allows users to fetch information about a specific game round from enabled gameservers.
 * Includes player lists, round start/end times, and, for staff, additional logging details.
 */
class GetRound extends Civ13MessageCommand
{
    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        if (! $input = self::messageWithoutCommand($command, $message_filtered)) {
            return $this->civ13->reply($message, 'Invalid format! Please use the format: getround `game_id`');
        }
        $input = explode(' ', $input);
        if (! $rounds = $this->getRounds($game_id = $input[0])) {
            return $this->civ13->reply($message, "No data found for round `$game_id`.");
        }

        return $message->reply($this->createBuilder(
            $message->member,
            $game_id,
            $rounds,
            isset($input[1]) ? Civ13::sanitizeInput($input[1]) : null
        ));
    }

    /**
     * Collects round `$game_id` data from every enabled game server.
     *
     * @return array<string, array<string, mixed>> Round data keyed by server name (with `server_key` added).
     */
    protected function getRounds(string $game_id): array
    {
        $rounds = [];
        foreach ($this->civ13->enabled_gameservers as $gameserver) {
            if ($round = $gameserver->getRound($game_id)) {
                $round['server_key'] = $gameserver->key;
                $rounds[$gameserver->name] = $round;
            }
        }

        return $rounds;
    }

    /**
     * Builds the reply: one Components V2 Container card per server's round,
     * keeping staff-only details and IP/CID redaction rules.
     *
     * @param Member                              $member  The requesting member, used for rank checks.
     * @param string                              $game_id The round id.
     * @param array<string, array<string, mixed>> $rounds  Per-server round data from {@see getRounds()}.
     * @param string|null                         $ckey    Optional ckey to include a per-player data field for.
     */
    protected function createBuilder(Member $member, string $game_id, array $rounds, ?string $ckey = null): MessageBuilder
    {
        $builder = Civ13::createBuilder(true)->setIsComponentsV2Flag(true);
        $highStaff = $this->civ13->hasRank($member, ['Owner', 'Chief Technical Officer', 'Ambassador']);
        $isAdmin = $this->civ13->hasRank($member, ['Admin']);
        $budget = 3600;
        $heading = "Round `{$game_id}`".($ckey ? " (ckey: `{$ckey}`)" : '');

        foreach ($rounds as $server => $round) {
            if ($budget < 120) {
                break;
            }
            $round['players'] = is_array($round['players'] ?? null) ? $round['players'] : [];
            $lines = [
                '**Start:** '.($round['start'] ?? 'Unknown').' · **End:** '.($round['end'] ?? 'Ongoing/Unknown'),
            ];
            $playerNames = implode(', ', array_keys($round['players']));
            $lines[] = '**Players ('.count($round['players']).'):** '.($playerNames !== '' && strlen($playerNames) <= 900 ? $playerNames : 'Either none or too many to list!');
            $discordIds = array_values(array_filter(array_map(
                fn ($c) => ($item = $this->civ13->verifier->get('ss13', $c)) ? "<@{$item['discord']}>" : null,
                array_keys($round['players'])
            )));
            if ($discordIds !== []) {
                $verified = implode(', ', $discordIds);
                $lines[] = '**Verified Players ('.count($discordIds).'):** '.(strlen($verified) <= 900 ? $verified : 'Too many to list!');
            }
            if ($ckey && $player = $round['players'][$ckey] ?? null) {
                $player['ip'] ??= [];
                $player['cid'] ??= [];
                $ip = $highStaff ? implode(', ', $player['ip']) : 'Redacted';
                $cid = $highStaff ? implode(', ', $player['cid']) : 'Redacted';
                $login = $player['login'] ?? 'Unknown';
                $logout = $player['logout'] ?? 'Unknown';
                $lines[] = "**Player Data ({$ckey})**\nIP: `{$ip}` · CID: `{$cid}`\nLogin: {$login} · Logout: {$logout}";
            }

            $body = implode("\n", $lines);
            $header = "## {$server}\n-# {$heading}";
            $maxBody = max(100, $budget - mb_strlen($header) - 80);
            if (mb_strlen($body) > $maxBody) {
                $body = rtrim(mb_substr($body, 0, $maxBody - 1)).'…';
            }

            $container = Container::new()
                ->setAccentColor(0x5865f2)
                ->addComponent(TextDisplay::new($header))
                ->addComponent(Separator::new())
                ->addComponent(TextDisplay::new($body));

            $budget -= mb_strlen($header) + mb_strlen($body);

            if ($isAdmin) {
                $log = (isset($round['log']) && ! empty($round['log']))
                    ? str_replace('/', ';', "logs {$round['server_key']}{$round['log']}")
                    : '';
                $interrupted = ($round['interrupted'] ?? false) ? 'Yes' : 'No';
                $footer = '-# Bot Logging Interrupted: **'.$interrupted.'** · Log: `'.($log ?: 'Unknown').'`';
                $container->addComponent(Separator::new());
                if ($log !== '') {
                    $container->addComponent(
                        Section::new()
                            ->addComponent(TextDisplay::new($footer))
                            ->setAccessory(
                                Button::new(Button::STYLE_PRIMARY, $log)
                                    ->setLabel('Log')
                                    ->setEmoji('📝')
                                    ->setListener(fn ($interaction) => $interaction->acknowledge()->then(fn () => $this->interaction_log_handler($interaction)), $this->discord, $oneOff = true)
                            )
                    );
                } else {
                    $container->addComponent(TextDisplay::new($footer));
                }
                $budget -= mb_strlen($footer);
            }

            $builder->addComponent($container);
        }

        return $builder;
    }

    /**
     * Builds one round embed: start/end times, player and verified-player lists, and an
     * optional per-player data field (IP/CID redacted unless `$high_staff`).
     *
     * @param array<string, mixed> $round      Round data for one server.
     * @param bool                 $high_staff Whether to show unredacted IP/CID values.
     * @param string|null          $ckey       Player to add a detail field for.
     */
    protected function createEmbed(string|int $server, array $round, bool $high_staff = false, ?string $ckey = null): Embed
    {
        $embed = $this->civ13->createEmbed()
            ->setTitle($server)
            //->addFieldValues('Game ID', $game_id);
            ->addFieldValues('Start', $round['start'] ?? 'Unknown', true)
            ->addFieldValues('End', $round['end'] ?? 'Ongoing/Unknown', true);
        $round['players'] = is_array($round['players'] ?? null) ? $round['players'] : []; // A round recorded only as interrupted has no player list
        if (($players = implode(', ', array_keys($round['players']))) && strlen($players) <= 1024) {
            $embed->addFieldValues('Players ('.count($round['players']).')', $players);
        } else {
            $embed->addFieldValues('Players ('.count($round['players']).')', 'Either none or too many to list!');
        }
        if ($discord_ids = array_filter(array_map(fn ($c) => ($item = $this->civ13->verifier->get('ss13', $c)) ? "<@{$item['discord']}>" : null, array_keys($round['players'])))) {
            if (strlen($verified_players = implode(', ', $discord_ids)) <= 1024) {
                $embed->addFieldValues('Verified Players ('.count($discord_ids).')', $verified_players);
            } else {
                $embed->addFieldValues('Verified Players ('.count($discord_ids).')', 'Too many to list!');
            }
        }
        if ($ckey && $player = $round['players'][$ckey] ?? null) {
            $player['ip'] ??= [];
            $player['cid'] ??= [];
            $ip = $high_staff ? implode(', ', $player['ip']) : 'Redacted';
            $cid = $high_staff ? implode(', ', $player['cid']) : 'Redacted';
            $login = $player['login'] ?? 'Unknown';
            $logout = $player['logout'] ?? 'Unknown';
            $embed->addFieldValues("Player Data ($ckey)", "IP: $ip".PHP_EOL."CID: $cid".PHP_EOL."Login: $login".PHP_EOL."Logout: $logout");
        }

        return $embed;
    }

    /**
     * Adds admin-only fields (logging-interrupted flag, log command) to `$embed` and a
     * "Log" button to `$builder` that fetches the round's log file on click.
     *
     * @param array<string, mixed> $round Round data for one server.
     */
    protected function addStaffDetails(Embed &$embed, MessageBuilder &$builder, array $round)
    {
        $log = (isset($round['log']) && ! empty($round['log']))
            ? str_replace('/', ';', "logs {$round['server_key']}{$round['log']}")
            : '';
        $interrupted = ($round['interrupted'] ?? false) ? 'Yes' : 'No';
        $embed->addFieldValues('Bot Logging Interrupted', $interrupted, true)->addFieldValues('Log Command', $log ?: 'Unknown', true);
        if ($log === '') {
            return; // No log file is known, so there is nothing for a button to fetch
        }
        $builder->addComponent(
            ActionRow::new()->addComponent(
                Button::new(Button::STYLE_PRIMARY, $log)
                    ->setLabel('Log')
                    ->setEmoji('📝')
                    ->setListener(fn ($interaction) => $interaction->acknowledge()->then(fn () => $this->interaction_log_handler($interaction)), $this->discord, $oneOff = true)
            )
        );
    }

    /**
     * Handles a "Log" button click: validates the Admin role, parses the `logs {server};{path}`
     * custom id, navigates the server's log directory and follows up with the file or the options.
     */
    protected function interaction_log_handler(Interaction $interaction): PromiseInterface
    {
        if (! isset($this->civ13->role_ids['Admin']) || ! $interaction->member->roles->has($this->civ13->role_ids['Admin'])) {
            return $interaction->sendFollowUpMessage(Civ13::createBuilder()->setContent('You do not have permission to use this command.'), true);
        }
        $result = $this->civ13->logNavigation(substr($interaction->data['custom_id'], strlen('logs ')));
        if (isset($result['error'])) {
            $this->logger->warning($result['error']);

            return $interaction->sendFollowUpMessage(Civ13::createBuilder()->setContent($result['error']));
        }
        if (isset($result['file'])) {
            return $interaction->sendFollowUpMessage(Civ13::createBuilder()->addFile($result['file'], 'log.txt'), true);
        }

        return $interaction->sendFollowUpMessage(Civ13::createBuilder()->setContent($result['text']));
    }
}
