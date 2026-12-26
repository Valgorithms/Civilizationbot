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
 * Admin help tickets as private Discord threads (Val, 2026-12-19; game side is
 * Civ13 code/modules/admin/verbs/ahelp_tickets.dm).
 *
 * The game sends `/webhook/<server>/ticket` events: open, reopen, message, and
 * resolved, closed, rejected or expired. Each ticket gets one private thread in
 * the `tickets` channel (`mentor_tickets` for mentor helps when set), named
 * `#<id> <key>`, with a card whose buttons close it. Staff see every thread
 * through Manage Threads; a player whose ckey is in the verified list is added
 * to their own thread. The thread holds the whole conversation: game lines are
 * posted into it, a staff reply in it reaches the player in game as an admin
 * PM, and a linked player's reply reaches online staff.
 *
 * When staff answer (from Discord or in game) or close a ticket, the linked
 * player also gets a short direct message pointing at the thread, at most once
 * per ticket every NOTICE_EVERY seconds (Val, 2026-12-21). The Civ13 launcher's
 * Friends window shows a DM from the bot as a ticket-reply notice. The DM names
 * the ticket and thread only, never the reply text.
 *
 * Every Discord and game effect is an injected closure, so the class runs
 * offline in tests. State lives in memory: after a bot restart the next event
 * for an old ticket opens a fresh thread that says so.
 */
final class Tickets
{
    public const MAX_TEXT = 1800;
    public const NOTICE_EVERY = 300;
    public const OUTCOMES = ['resolved', 'closed', 'rejected'];
    private const EVENTS = ['open', 'reopen', 'message', 'resolved', 'closed', 'rejected', 'expired'];

    /** @var array<string,array{server:string,id:string,ckey:string,key:string,kind:string,state:string,thread:string|false,queue:list<string>,region:string,claimed_by:?string}> "<server>:<id>" => ticket */
    private array $tickets = [];
    /** @var array<string,string> thread ID => ticket handle */
    private array $threads = [];
    /** @var array<string,int> ticket handle => when its player was last told */
    private array $noticed = [];

    /**
     * @param \Closure(string $kind, string $name): PromiseInterface                    $openThread resolves the new private thread's ID
     * @param \Closure(string $thread, string $text): PromiseInterface                  $post       posts plain text, no mentions
     * @param \Closure(string $thread, string $handle, string $kind): PromiseInterface  $postCard   posts the card with its close buttons
     * @param \Closure(string $thread, string $userId): PromiseInterface                $addMember
     * @param \Closure(string $thread, bool $closed): PromiseInterface                  $setClosed  archives and locks, or reopens
     * @param \Closure(string $ckey): ?string                                           $discordOf  verified Discord ID for a ckey, or null
     * @param \Closure(string $server, string $ckey, string $sender, string $text): bool $toPlayer  admin PM in game
     * @param \Closure(string $server, string $sender, string $text): bool              $toStaff    line for online staff in game
     * @param \Closure(string $server, string $closer, string $ckey, string $how, string $id): bool $closeInGame
     * @param (\Closure(string $userId, string $text): PromiseInterface)|null $notify DMs the linked player; null sends none
     * @param (\Closure(): int)|null                                          $now    seconds, for the notice rate limit
     * @param (\Closure(array): mixed)|null                                   $save   persists active open ticket mappings across restarts
     * @param array<string, mixed>|null                                       $initialState previously exported active tickets to restore
     */
    public function __construct(
        private \Closure $openThread,
        private \Closure $post,
        private \Closure $postCard,
        private \Closure $addMember,
        private \Closure $setClosed,
        private \Closure $discordOf,
        private \Closure $toPlayer,
        private \Closure $toStaff,
        private \Closure $closeInGame,
        private ?\Closure $notify = null,
        private ?\Closure $now = null,
        private ?\Closure $save = null,
        ?array $initialState = null,
    ) {
        if ($initialState !== null) {
            $this->restoreState($initialState);
        }
    }

    /**
     * Checks one game event. Returns the cleaned event or null when it is malformed.
     *
     * @return array{event:string,id:string,kind:string,ckey:string,key:string,author:string,from_staff:bool,message:string,region:string}|null
     */
    public static function parse(mixed $data): ?array
    {
        if (!is_array($data)) {
            return null;
        }
        $text = static fn (string $field, int $max): ?string => is_string($v = $data[$field] ?? '') && strlen($v) <= $max && !str_contains($v, "\0") ? $v : null;
        $event = $text('event', 16);
        $id = $text('id', 80);
        $ckey = $text('ckey', 64);
        $key = $text('key', 64);
        $author = $text('author', 200);
        $message = $text('message', 16384);
        $region = $text('region_name', 80) ?? '';
        if ($event === null || !in_array($event, self::EVENTS, true) || $id === null || $id === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $id)
            || $ckey === null || !preg_match('/^[a-z0-9]{1,64}$/', $ckey) || $key === null || $author === null || $message === null) {
            return null;
        }
        if ($region === '' && is_string($data['region'] ?? null) && strlen($data['region']) <= 80) {
            $region = $data['region'];
        }

        return [
            'event' => $event,
            'id' => $id,
            'kind' => ($data['kind'] ?? '') === 'mhelp' ? 'mhelp' : 'ahelp',
            'ckey' => $ckey,
            'key' => $key !== '' ? $key : $ckey,
            'author' => self::plain($author),
            'from_staff' => filter_var($data['from_staff'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'message' => self::plain($message),
            'region' => self::plain($region),
        ];
    }

    /** Applies one parsed game event from server. */
    public function event(string $server, array $e): void
    {
        $handle = $server.':'.$e['id'];
        $ticket = $this->tickets[$handle] ?? null;
        $line = $e['message'] !== '' ? $this->line($e['author'], $e['message'], $e['from_staff']) : null;

        if ($ticket === null) {
            if (in_array($e['event'], ['expired', ...self::OUTCOMES], true)) {
                return; // Nothing to close: the thread was never made, or the bot restarted.
            }
            $this->tickets[$handle] = $ticket = [
                'server' => $server, 'id' => $e['id'], 'ckey' => $e['ckey'], 'key' => $e['key'], 'kind' => $e['kind'],
                'state' => 'open', 'thread' => false, 'queue' => [], 'region' => $e['region'], 'claimed_by' => null,
            ];
            if ($e['event'] !== 'open') {
                $this->tickets[$handle]['queue'][] = '-# This admin help started before the bot last restarted; earlier lines are in the staff channel.';
            }
            if ($line !== null) {
                $this->tickets[$handle]['queue'][] = $line;
            }
            $this->create($handle);

            return;
        }

        switch ($e['event']) {
            case 'open':
            case 'reopen':
                $wasClosed = $ticket['state'] !== 'open';
                $this->tickets[$handle]['state'] = 'open';
                if ($wasClosed) {
                    $this->persist();
                    $this->say($handle, "**Reopened** by {$e['key']}.");
                    if ($ticket['thread'] !== false) {
                        ($this->setClosed)($ticket['thread'], false)->then(null, static fn () => null);
                    }
                }
                if ($line !== null) {
                    $this->say($handle, $line);
                }
                break;
            case 'message':
                if ($line !== null) {
                    $this->say($handle, $line);
                    if ($e['from_staff']) {
                        $this->notice($handle, 'replied to');
                    }
                }
                break;
            default: // resolved, closed, rejected, expired
                $this->finish($handle, $e['event'], $e['event'] === 'expired' ? 'nobody replied for an hour' : $e['author']);
        }
    }

    /**
     * A message posted in a thread. Returns what happened: "staff" (sent to the player),
     * "player" (sent to staff), or null when the thread is not a ticket or the author may not write.
     */
    public function fromDiscord(string $thread, string $authorId, string $authorName, bool $isStaff, string $text): ?string
    {
        $handle = $this->threads[$thread] ?? null;
        $text = trim(self::plain($text));
        if ($handle === null || $text === '' || !isset($this->tickets[$handle])) {
            return null;
        }
        $t = $this->tickets[$handle];
        $text = mb_substr($text, 0, 1024);
        $name = mb_substr(self::plain($authorName), 0, 45);
        if ($isStaff) {
            ($this->toPlayer)($t['server'], $t['ckey'], $name, $text);
            $this->notice($handle, 'replied to');

            return 'staff';
        }
        if (($this->discordOf)($t['ckey']) === $authorId) {
            ($this->toStaff)($t['server'], "{$t['key']} (Discord, admin help #{$t['id']})", $text);

            return 'player';
        }

        return null;
    }

    /** A card button: claim, or one of OUTCOMES. Returns the text to show the presser, or null when the ticket is gone. */
    public function button(string $handle, string $action, string $staffName): ?string
    {
        if (!isset($this->tickets[$handle])) {
            return null;
        }
        $t = $this->tickets[$handle];
        $name = mb_substr(self::plain($staffName), 0, 45);
        if ($action === 'claim') {
            $this->tickets[$handle]['claimed_by'] = $name;
            $this->persist();
            $this->say($handle, "**{$name}** is handling this.");

            return 'Claimed.';
        }
        if (!in_array($action, self::OUTCOMES, true)) {
            return null;
        }
        if ($t['state'] !== 'open') {
            return "Already {$t['state']}.";
        }
        ($this->closeInGame)($t['server'], $name, $t['ckey'], $action, $t['id']);
        $this->finish($handle, $action, $name);

        return ucfirst($action).'.';
    }

    /** The ticket handle for a thread, or null. */
    public function handleOf(string $thread): ?string
    {
        return $this->threads[$thread] ?? null;
    }

    /** @return array{server:string,id:string,ckey:string,key:string,kind:string,state:string,thread:string|false,queue:list<string>,region:string,claimed_by:?string}|null */
    public function ticket(string $handle): ?array
    {
        return $this->tickets[$handle] ?? null;
    }

    /**
     * Exports active open tickets that have live Discord threads so a bot restart can restore them.
     *
     * @return array<string, array{server:string,id:string,ckey:string,key:string,kind:string,state:string,thread:string,region:string,claimed_by:?string}>
     */
    public function exportState(): array
    {
        $out = [];
        foreach ($this->tickets as $handle => $t) {
            if ($t['state'] !== 'open' || ! is_string($t['thread']) || $t['thread'] === '') {
                continue;
            }
            $out[$handle] = [
                'server' => $t['server'],
                'id' => $t['id'],
                'ckey' => $t['ckey'],
                'key' => $t['key'],
                'kind' => $t['kind'],
                'state' => 'open',
                'thread' => $t['thread'],
                'region' => $t['region'],
                'claimed_by' => $t['claimed_by'] ?? null,
            ];
        }

        return $out;
    }

    /** Restores previously exported active open tickets on startup. */
    private function restoreState(array $state): void
    {
        foreach ($state as $handle => $row) {
            if (! is_string($handle) || ! is_array($row) || ($row['state'] ?? '') !== 'open') {
                continue;
            }
            $server = $row['server'] ?? null;
            $id = $row['id'] ?? null;
            $ckey = $row['ckey'] ?? null;
            $thread = $row['thread'] ?? null;
            if (! is_string($server) || $server === '' || ! is_string($id) || $id === ''
                || ! is_string($ckey) || $ckey === '' || ! is_string($thread) || $thread === '') {
                continue;
            }
            $claimedBy = isset($row['claimed_by']) && is_string($row['claimed_by']) && $row['claimed_by'] !== '' ? $row['claimed_by'] : null;
            $this->tickets[$handle] = [
                'server' => $server,
                'id' => $id,
                'ckey' => $ckey,
                'key' => is_string($row['key'] ?? null) && $row['key'] !== '' ? $row['key'] : $ckey,
                'kind' => ($row['kind'] ?? '') === 'mhelp' ? 'mhelp' : 'ahelp',
                'state' => 'open',
                'thread' => $thread,
                'queue' => [],
                'region' => is_string($row['region'] ?? null) ? $row['region'] : '',
                'claimed_by' => $claimedBy,
            ];
            $this->threads[$thread] = $handle;
        }
    }

    private function persist(): void
    {
        if ($this->save !== null) {
            ($this->save)($this->exportState());
        }
    }

    /** Thread name: "#<id> <key> (<region>)", at most 100 characters. */
    public static function threadName(array $t): string
    {
        $name = '#'.$t['id'].' '.$t['key'].($t['region'] !== '' ? " ({$t['region']})" : '');

        return mb_substr($name, 0, 100);
    }

    private function create(string $handle): void
    {
        $t = $this->tickets[$handle];
        ($this->openThread)($t['kind'], self::threadName($t))->then(function ($thread) use ($handle): void {
            $thread = (string) $thread;
            $this->tickets[$handle]['thread'] = $thread;
            $this->threads[$thread] = $handle;
            $this->persist();
            $t = $this->tickets[$handle];
            $flush = function () use ($handle, $thread): void {
                $queue = $this->tickets[$handle]['queue'];
                $this->tickets[$handle]['queue'] = [];
                foreach ($queue as $text) {
                    ($this->post)($thread, $text)->then(null, static fn () => null);
                }
                if ($this->tickets[$handle]['state'] !== 'open') {
                    ($this->setClosed)($thread, true)->then(null, static fn () => null);
                }
            };
            ($this->postCard)($thread, $handle, $t['kind'], $t['ckey'])->then($flush, $flush);
            if (is_string($id = ($this->discordOf)($t['ckey'])) && $id !== '') {
                ($this->addMember)($thread, $id)->then(null, static fn () => null);
            }
        }, function () use ($handle): void {
            // No thread: the staff channel relay still has these lines. Forget the ticket so the next event retries.
            unset($this->tickets[$handle]);
        });
    }

    private function say(string $handle, string $text): void
    {
        $t = $this->tickets[$handle];
        if ($t['thread'] === false) {
            $this->tickets[$handle]['queue'][] = $text;

            return;
        }
        ($this->post)($t['thread'], $text)->then(null, static fn () => null);
    }

    private function finish(string $handle, string $how, string $by): void
    {
        if ($this->tickets[$handle]['state'] !== 'open') {
            return;
        }
        $this->tickets[$handle]['state'] = $how;
        $this->persist();
        $this->say($handle, $how === 'expired' ? "**Closed:** {$by}." : '**'.ucfirst($how)."** by {$by}.");
        if ($how !== 'expired') {
            $this->notice($handle, $how === 'rejected' ? 'rejected' : 'closed', true);
        }
        $thread = $this->tickets[$handle]['thread'];
        if ($thread !== false) {
            ($this->setClosed)($thread, true)->then(null, static fn () => null);
        }
    }

    /**
     * DMs the linked player that staff acted on their ticket. Once per ticket per
     * NOTICE_EVERY seconds; a close always goes out, so the player hears the end.
     */
    private function notice(string $handle, string $what, bool $always = false): void
    {
        $t = $this->tickets[$handle] ?? null;
        if ($this->notify === null || $t === null || $t['thread'] === false) {
            return;
        }
        $user = ($this->discordOf)($t['ckey']);
        if (!is_string($user) || !preg_match('/^[0-9]{17,20}$/', $user)) {
            return;
        }
        $now = $this->now !== null ? ($this->now)() : time();
        if (!$always && isset($this->noticed[$handle]) && $now - $this->noticed[$handle] < self::NOTICE_EVERY) {
            return;
        }
        $this->noticed[$handle] = $now;
        $kind = $t['kind'] === 'mhelp' ? 'mentor help' : 'admin help';
        $who = $t['kind'] === 'mhelp' ? 'A mentor' : 'An admin';
        $text = "{$who} {$what} your {$kind} #{$t['id']}. ".($what === 'replied to' ? 'Read and answer it' : 'See it').' in <#'.$t['thread'].'> or in game.';
        ($this->notify)($user, $text)->then(null, static fn () => null);
    }

    private function line(string $author, string $text, bool $fromStaff): string
    {
        $text = mb_substr($text, 0, self::MAX_TEXT);

        return ($fromStaff ? '🛡️ ' : '').'**'.mb_substr($author, 0, 80).':** '.$text;
    }

    /** Game text to Discord-safe plain text: tags and entities out, mass mentions defused. */
    private static function plain(string $text): string
    {
        $text = strip_tags(html_entity_decode(htmlspecialchars_decode($text), ENT_QUOTES | ENT_HTML5));

        return str_replace(['@everyone', '@here'], ["@\u{200B}everyone", "@\u{200B}here"], $text);
    }
}
