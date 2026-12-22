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

namespace Civ13;

use React\Promise\PromiseInterface;

/**
 * Team OOC through the team voice lobbies (Civ13 code/modules/client/team_ooc.dm).
 *
 * The game already shows every Team OOC line to the team in game. This only adds the
 * Discord side: a line goes into that team's private lobby (the one team voice uses, whose
 * members follow the game's voice roster, see {@see VoiceLobbies}), posted with the
 * speaker's provisional account, so launcher players see it. A line a launcher player
 * writes in the lobby comes back to the game as SQL/discord2team.txt, and the game shows
 * it only while that player is still on that team.
 *
 * There is no relay: team lines never go to a Discord channel. When the message budget is
 * spent, or the speaker is not a lobby member yet, the line simply stays in game.
 *
 * Budget: Discord counts every message in the application's lobbies, including the lines
 * launcher players post themselves, so inbound team lines are counted in the same window
 * as the lines this service posts. When a game line is held back because the budget is
 * spent, the team gets one in-game notice (per server and team, at most once per
 * NOTICE_INTERVAL) through the optional notice effect.
 */
final class TeamChat
{
    public const WINDOW = 7200;
    /**
     * Messages per window this service may spend from the app's 100. HttpServiceManager
     * builds SocialLobbies with the rest, so the two never spend more than the app has.
     */
    public const LIMIT = 40;
    public const MAX_TEXT = 1024;
    public const ORIGIN = 'civ13_origin';
    /** Seconds between two budget notices to the same server and team. */
    public const NOTICE_INTERVAL = 900;
    public const NOTICE = 'Team chat to the launcher is paused for a few minutes (Discord message limit). Team OOC still works in game.';

    /** @var list<int> times of lobby messages inside the window (sent and received) */
    private array $spent = [];
    /** @var array<string,true> message IDs this service sent */
    private array $sent = [];
    /** @var array<string,true> lobby message IDs already handed to the game (Discord retries events) */
    private array $received = [];
    /** @var array<string,true> inbound message IDs already counted against the budget */
    private array $counted = [];
    /** @var array<string,int> "server\0team" => when the last budget notice went to the game */
    private array $noticed = [];
    /** @var \Closure():int */
    private \Closure $clock;

    /**
     * $notice (optional) takes the same arguments as $toGame and tells the team in game that
     * its lines are held back for the budget.
     *
     * @param \Closure(): ?VoiceLobbies                                               $voice  the voice service, if running
     * @param \Closure(string $token, string $lobby, string $text, array $metadata): PromiseInterface $sendAs resolves the new message's ID
     * @param \Closure(string $server, string $ckey, string $team, string $text): bool $toGame
     */
    public function __construct(
        private \Closure $voice,
        private \Closure $sendAs,
        private \Closure $toGame,
        ?\Closure $clock = null,
        private ?\Closure $notice = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** Messages left in this window. */
    public function remaining(): int
    {
        $this->prune();

        return self::LIMIT - count($this->spent);
    }

    /**
     * One Team OOC line from the game. Returns "queued" when it was handed to the team
     * lobby (the send settles later; a failed send is not retried, the game has already
     * shown the line), or "game" when it stays in game only.
     */
    public function send(string $server, string $ckey, string $team, string $text): string
    {
        $text = mb_substr(trim($text), 0, self::MAX_TEXT);
        if ($text === '' || $team === '' || mb_strlen($team) > 64 || preg_match('/^[a-z0-9]{1,30}$/D', $ckey) !== 1) {
            return 'game';
        }
        $line = ($this->voice)()?->teamLine($server, $ckey, $team);
        if ($line === null) {
            return 'game';
        }
        if ($this->remaining() <= 0) {
            $this->noticeBudget($server, $ckey, $team);

            return 'game';
        }
        $this->spent[] = ($this->clock)();
        ($this->sendAs)($line['token'], $line['lobby'], $text, [self::ORIGIN => 'game'])->then(function ($id): void {
            if (is_string($id) || is_int($id)) {
                $this->sent[(string) $id] = true;
                if (count($this->sent) > 500) {
                    $this->sent = array_slice($this->sent, -250, null, true);
                }
            }
        }, static fn () => null);

        return 'queued';
    }

    /**
     * A webhook event body (already signature-checked). Hands a team lobby line written in
     * the launcher to its world. Returns the team it went to, or null.
     */
    public function inbound(mixed $event): ?string
    {
        if (!is_array($event) || ($event['type'] ?? null) !== 'LOBBY_MESSAGE_CREATE' || !is_array($data = $event['data'] ?? null)) {
            return null;
        }
        $id = (string) ($data['id'] ?? '');
        if ($id !== '' && isset($this->received[$id])) {
            return null; // a redelivered event: already in game
        }
        $text = is_string($data['content'] ?? null) ? trim($data['content']) : '';
        $metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        if ($text === '' || isset($this->sent[$id]) || ($metadata[self::ORIGIN] ?? null) === 'game') {
            return null;
        }
        $author = is_array($data['author'] ?? null) ? (string) ($data['author']['id'] ?? '') : '';
        $from = $author === '' ? null : ($this->voice)()?->teamAuthor((string) ($data['lobby_id'] ?? ''), $author);
        if ($from === null) {
            return null;
        }
        if ($id === '' || !isset($this->counted[$id])) {
            // Discord counted this message against the app's lobby budget when it was posted.
            $this->spent[] = ($this->clock)();
            if ($id !== '') {
                $this->counted[$id] = true;
                if (count($this->counted) > 500) {
                    $this->counted = array_slice($this->counted, -250, null, true);
                }
            }
        }
        // One line, no record separators: the game splits records on ":::" and newlines.
        $text = trim(str_replace([':::', "\r", "\n"], [': ', ' ', ' '], mb_substr($text, 0, self::MAX_TEXT)));

        if ($text === '' || !($this->toGame)($from['server'], $from['ckey'], $from['team'], $text)) {
            return null;
        }
        if ($id !== '') {
            // Only after the write: a failed write may be retried by Discord.
            $this->received[$id] = true;
            if (count($this->received) > 500) {
                $this->received = array_slice($this->received, -250, null, true);
            }
        }

        return $from['team'];
    }

    /** One notice per server and team per NOTICE_INTERVAL that team lines are held back. */
    private function noticeBudget(string $server, string $ckey, string $team): void
    {
        if ($this->notice === null) {
            return;
        }
        $key = $server."\0".$team;
        $now = ($this->clock)();
        if (isset($this->noticed[$key]) && $this->noticed[$key] > $now - self::NOTICE_INTERVAL) {
            return;
        }
        if (($this->notice)($server, $ckey, $team, self::NOTICE)) {
            $this->noticed[$key] = $now;
        }
    }

    private function prune(): void
    {
        $since = ($this->clock)() - self::WINDOW;
        $this->spent = array_values(array_filter($this->spent, static fn (int $at): bool => $at > $since));
    }
}
