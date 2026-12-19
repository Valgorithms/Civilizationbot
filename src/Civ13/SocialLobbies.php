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
 * Game text chat through Discord Social SDK lobbies, with the bot's channel relay as the
 * automatic fallback (Val, 2026-12-19: "Lobby messages should have a fallback to use if
 * we hit a cap").
 *
 * A chat channel is "<server>:ooc", "<server>:lobby" (join screen) or later
 * "<server>:faction:<name>". Each enabled channel gets one lobby, made on first use. A
 * player's line is sent into it as that player's provisional account (byond:<ckey>,
 * minted with the bot token), so launcher clients and a linked Discord channel show it
 * under their name. The game always shows the line itself; this class only decides how
 * Discord gets it.
 *
 * Discord's development limits are per application, 100 calls per two hours each for
 * lobby creation, member updates and messages. Each kind has a local budget that stops
 * at a reserve below the limit. A send that is refused, fails or takes longer than
 * SEND_TIMEOUT puts the channel in fallback until the window resets (DiscordPHP queues a
 * rate-limited call instead of failing it, so the timeout is what notices a cap). In
 * fallback, and for every line of a channel whose lobby is not linked to its Discord
 * channel, the line goes through the relay closure the caller passes, which is today's
 * channel relay. Lines from the fallback period are never replayed into the lobby.
 *
 * Lobby lines that did not come from the game (launcher or linked-channel users) arrive as
 * LOBBY_MESSAGE_CREATE webhook events; inbound() hands them to the game.
 */
final class SocialLobbies
{
    public const WINDOW = 7200;
    public const LIMIT = 100;
    public const RESERVE = 10;
    public const SEND_TIMEOUT = 5.0;
    public const IDLE_TIMEOUT = 604800;
    public const MAX_TEXT = 2000;
    public const ORIGIN = 'civ13_origin';
    private const TOKEN_MARGIN = 300;

    /** @var array<string,list<int>> kind => times of calls in the window */
    private array $spent = ['create' => [], 'members' => [], 'messages' => []];
    /** @var array<string,int> channel => time its fallback ends */
    private array $fallbackUntil = [];
    /** @var array<string,string|false> channel => lobby ID, false while creating */
    private array $lobbies = [];
    /** @var array<string,array<string,true>> channel => member user IDs Discord confirmed */
    private array $members = [];
    /** @var array<string,array<string,true>> channel => user IDs waiting for a member update */
    private array $pendingMembers = [];
    /** @var array<string,bool> channel => member update in flight */
    private array $updating = [];
    /** @var array<string,list<array{0:string,1:string,2:\Closure}>> channel => lines waiting for lobby or membership */
    private array $waiting = [];
    /** @var array<string,array{user_id:string,access_token:string,expires_at:int}> */
    private array $tokens = [];
    /** @var array<string,true> */
    private array $minting = [];
    /** @var array<string,true> IDs of messages this bot sent */
    private array $sent = [];

    /**
     * @param array<string,array{linked?:bool}>                                        $channels     enabled channels; linked = lobby forwards to the Discord channel
     * @param \Closure(string $ckey): PromiseInterface                                 $mint         resolves {access_token, expires_in, id_token}
     * @param \Closure(array $metadata): PromiseInterface                              $createLobby  resolves the lobby ID
     * @param \Closure(string $lobby, list<string> $userIds): PromiseInterface         $addMembers   resolves when added
     * @param \Closure(string $token, string $lobby, string $text, array $metadata): PromiseInterface $sendAs resolves the message ID
     * @param \Closure(string $channel, string $author, string $text): bool            $toGame       lobby line from outside the game
     * @param \Closure(float $seconds, \Closure $fn): mixed                            $later        timer
     * @param \Closure(): int                                                          $clock
     */
    public function __construct(
        private array $channels,
        private \Closure $mint,
        private \Closure $createLobby,
        private \Closure $addMembers,
        private \Closure $sendAs,
        private \Closure $toGame,
        private \Closure $later,
        private ?\Closure $clock = null,
        private int $limit = self::LIMIT,
        private int $reserve = self::RESERVE,
    ) {
        $this->clock ??= static fn (): int => time();
    }

    /** True when the channel is configured for lobbies. */
    public function enabled(string $channel): bool
    {
        return isset($this->channels[$channel]);
    }

    /** True when the channel's lines currently go through the relay instead of the lobby. */
    public function inFallback(string $channel): bool
    {
        return ($this->fallbackUntil[$channel] ?? 0) > ($this->clock)();
    }

    /** Calls left in the window for one kind, before the reserve. */
    public function remaining(string $kind): int
    {
        $this->prune($kind);

        return max(0, $this->limit - $this->reserve - count($this->spent[$kind]));
    }

    /**
     * One game line. Returns "lobby" when it went (or is going) to the lobby only, "both"
     * when it also went through the relay because the lobby is not linked, and "relay" when
     * only the relay carried it.
     *
     * @param \Closure(): mixed $relay today's channel relay for this line
     */
    public function send(string $channel, string $ckey, string $text, \Closure $relay): string
    {
        $text = mb_substr(trim($text), 0, self::MAX_TEXT);
        if ($text === '' || !$this->enabled($channel) || $this->inFallback($channel) || $this->remaining('messages') <= 0) {
            $relay();

            return 'relay';
        }
        $linked = (bool) ($this->channels[$channel]['linked'] ?? false);
        if (!$linked) {
            $relay();
            $relay = static fn () => null; // Already relayed; a lobby failure must not relay it twice.
        }
        $this->waiting[$channel][] = [$ckey, $text, $relay];
        $this->ensureToken($ckey, $channel);
        $this->pump($channel);

        return $linked ? 'lobby' : 'both';
    }

    /**
     * A webhook event body (already signature-checked). Delivers lobby lines that did not come
     * from the game. Returns the channel it went to, or null.
     */
    public function inbound(mixed $event): ?string
    {
        if (!is_array($event) || ($event['type'] ?? null) !== 'LOBBY_MESSAGE_CREATE' || !is_array($data = $event['data'] ?? null)) {
            return null;
        }
        $id = (string) ($data['id'] ?? '');
        $lobby = (string) ($data['lobby_id'] ?? '');
        $text = is_string($data['content'] ?? null) ? trim($data['content']) : '';
        if ($text === '' || isset($this->sent[$id]) || (($data['metadata'] ?? [])[self::ORIGIN] ?? null) === 'game') {
            return null;
        }
        $channel = array_search($lobby, $this->lobbies, true);
        if (!is_string($channel)) {
            return null;
        }
        $author = is_array($data['author'] ?? null) ? (string) ($data['author']['global_name'] ?? $data['author']['username'] ?? 'Discord') : 'Discord';
        ($this->toGame)($channel, mb_substr($author, 0, 45), mb_substr($text, 0, 1024));

        return $channel;
    }

    /** The lobby for a channel, if made. */
    public function lobbyOf(string $channel): ?string
    {
        return is_string($this->lobbies[$channel] ?? null) ? $this->lobbies[$channel] : null;
    }

    private function pump(string $channel): void
    {
        if (empty($this->waiting[$channel])) {
            return;
        }
        if ($this->inFallback($channel)) {
            $this->drainToRelay($channel);

            return;
        }
        $lobby = $this->lobbies[$channel] ?? null;
        if ($lobby === null) {
            if (!$this->spend('create')) {
                $this->fallback($channel);

                return;
            }
            $this->lobbies[$channel] = false;
            ($this->createLobby)(['civ13_chat' => $channel])->then(function ($id) use ($channel): void {
                $this->lobbies[$channel] = (string) $id;
                $this->pump($channel);
            }, function () use ($channel): void {
                unset($this->lobbies[$channel]);
                $this->fallback($channel);
            });

            return;
        }
        if ($lobby === false) {
            return; // Being made.
        }
        $keep = [];
        foreach ($this->waiting[$channel] as $line) {
            [$ckey] = $line;
            $token = $this->tokens[$ckey] ?? null;
            if ($token === null) {
                if (!isset($this->minting[$ckey])) {
                    ($line[2])(); // No account for this player (minting failed): relay.
                    continue;
                }
                $keep[] = $line;
                continue;
            }
            if (!isset($this->members[$channel][$token['user_id']])) {
                $this->pendingMembers[$channel][$token['user_id']] = true;
                $keep[] = $line;
                continue;
            }
            $this->deliver($channel, $lobby, $token['access_token'], $line);
        }
        $this->waiting[$channel] = $keep;
        $this->flushMembers($channel, $lobby);
    }

    private function deliver(string $channel, string $lobby, string $token, array $line): void
    {
        if ($this->inFallback($channel) || !$this->spend('messages')) {
            $this->fallback($channel);
            ($line[2])();

            return;
        }
        $done = false;
        ($this->later)(self::SEND_TIMEOUT, function () use (&$done, $channel, $line): void {
            if ($done) {
                return;
            }
            $done = true;
            $this->fallback($channel);
            ($line[2])();
        });
        ($this->sendAs)($token, $lobby, $line[1], [self::ORIGIN => 'game'])->then(function ($id) use (&$done): void {
            if (is_string($id) || is_int($id)) {
                $this->sent[(string) $id] = true;
                if (count($this->sent) > 500) {
                    $this->sent = array_slice($this->sent, -250, null, true);
                }
            }
            $done = true;
        }, function () use (&$done, $channel, $line): void {
            if ($done) {
                return;
            }
            $done = true;
            $this->fallback($channel);
            ($line[2])();
        });
    }

    private function flushMembers(string $channel, string $lobby): void
    {
        if (!empty($this->updating[$channel]) || empty($this->pendingMembers[$channel])) {
            return;
        }
        if (!$this->spend('members')) {
            $this->fallback($channel);

            return;
        }
        $ids = array_map('strval', array_slice(array_keys($this->pendingMembers[$channel]), 0, 25)); // Numeric keys come back as ints.
        $this->updating[$channel] = true;
        ($this->addMembers)($lobby, $ids)->then(function () use ($channel, $ids): void {
            $this->updating[$channel] = false;
            foreach ($ids as $id) {
                $this->members[$channel][$id] = true;
                unset($this->pendingMembers[$channel][$id]);
            }
            $this->pump($channel);
        }, function () use ($channel): void {
            $this->updating[$channel] = false;
            $this->fallback($channel);
        });
    }

    private function ensureToken(string $ckey, string $channel): void
    {
        $token = $this->tokens[$ckey] ?? null;
        if (isset($this->minting[$ckey]) || ($token !== null && $token['expires_at'] > ($this->clock)() + self::TOKEN_MARGIN)) {
            return;
        }
        unset($this->tokens[$ckey]);
        $this->minting[$ckey] = true;
        ($this->mint)($ckey)->then(function ($response) use ($ckey, $channel): void {
            unset($this->minting[$ckey]);
            $response = (array) $response;
            $user = VoiceLobbies::userIdFromIdToken($response['id_token'] ?? null);
            $access = $response['access_token'] ?? null;
            $expires = (int) ($response['expires_in'] ?? 0);
            if ($user !== null && is_string($access) && $access !== '' && $expires > 0) {
                $this->tokens[$ckey] = ['user_id' => $user, 'access_token' => $access, 'expires_at' => ($this->clock)() + $expires];
            }
            $this->pump($channel);
        }, function () use ($ckey, $channel): void {
            unset($this->minting[$ckey]); // Merged accounts (530010) and errors: this player's lines use the relay.
            $this->pump($channel);
        });
    }

    /** Puts a channel in fallback until the oldest spent call leaves the window, and relays what waits. */
    private function fallback(string $channel): void
    {
        $now = ($this->clock)();
        $oldest = min(array_merge([$now], ...array_values($this->spent)));
        $this->fallbackUntil[$channel] = max($this->fallbackUntil[$channel] ?? 0, $oldest + self::WINDOW, $now + 60);
        $this->drainToRelay($channel);
    }

    private function drainToRelay(string $channel): void
    {
        $waiting = $this->waiting[$channel] ?? [];
        $this->waiting[$channel] = [];
        foreach ($waiting as $line) {
            ($line[2])();
        }
    }

    private function spend(string $kind): bool
    {
        if ($this->remaining($kind) <= 0) {
            return false;
        }
        $this->spent[$kind][] = ($this->clock)();

        return true;
    }

    private function prune(string $kind): void
    {
        $cutoff = ($this->clock)() - self::WINDOW;
        $this->spent[$kind] = array_values(array_filter($this->spent[$kind], static fn (int $t): bool => $t > $cutoff));
    }
}
