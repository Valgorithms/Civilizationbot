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

use Civ13\Mesh\RigmeshVoiceBridge;
use React\Promise\PromiseInterface;

/**
 * Launcher voice chat, bot side (Civ13 issue #5122 Phase 3; game side is
 * code/modules/voice/voice_chat.dm, design in Civ13 docs/launcher-voice-plan.md).
 *
 * Each game world POSTs a roster of its voice players ({ckey, key, team}) to
 * `/webhook/<server>/voice_roster`. For every ckey this service:
 * - mints a Discord provisional account keyed on the ckey with the bot token
 *   (DiscordPHP SessionManager::createProvisionalAccount), so players need no
 *   Discord login, and answers the game with each ckey's Discord user ID;
 * - keeps one Discord lobby per world (the region call) and one per team, with
 *   members set from the roster. A member who leaves the roster is removed
 *   after REMOVE_GRACE seconds, so a reconnect or a missed POST does not
 *   churn the lobby.
 *
 * The launcher fetches its access token from the public `/voice/token`
 * endpoint by showing `sha256("civ13-voice-token:" + key)`. The answer is
 * sealed with AES-256-GCM under HKDF-SHA256(key, "civ13-voice-seal"), so the
 * plain-HTTP web API only ever carries sealed bytes. The raw key reaches the
 * bot only in the roster, over https or loopback.
 *
 * Age gate: Discord offers its social features only to users who meet the
 * minimum age (13, or higher where their country requires it). The launcher
 * asks the player to confirm that, and the game reports it per roster member
 * as `"age": 1`. A member without it is treated as not in the roster at all:
 * no provisional account is minted, its launcher key gets no token, it joins
 * no lobby and it gets no ID back. Any other `age` value makes the roster
 * malformed; one unconfirmed member does not reject the rest.
 *
 * Every Discord effect is an injected closure, so the class runs offline in
 * tests. Nothing is stored on disk: a bot restart mints fresh tokens.
 */
final class VoiceLobbies
{
    public const REMOVE_GRACE = 30;
    public const ROSTER_LEASE = 45;
    public const RECONCILE_INTERVAL = 5;
    public const MAX_MEMBERS = 500; // per world roster
    public const MAX_MATRIX_EDGES = 4096;
    public const TOKEN_MARGIN = 86400; // re-mint a token with less than a day left
    public const IDLE_TIMEOUT = 600;
    public const SEAL_INFO = 'civ13-voice-seal';
    public const TOKEN_LABEL = 'civ13-voice-token:';

    /** @var array<string,array{user_id:string,access_token:string,expires_at:int}> ckey => token */
    private array $tokens = [];
    /** @var array<string,true> ckeys being minted */
    private array $minting = [];
    /** @var array<string,array{server:string,ckey:string,key:string}> token id => owner */
    private array $keys = [];
    /** @var array<string,array<string,array{team:string,seen:int,gone?:int}>> server => ckey => presence */
    private array $rosters = [];
    /** @var array<string,int> server => unix seconds of latest accepted roster */
    private array $lastRosterAt = [];
    /** @var array<string,int> server => latest accepted roster generation */
    private array $worldGen = [];
    /** @var array<string,list<array{s:string,l:string,g:int,m:int,c:string}>> server => raw matrix edges */
    private array $matrices = [];
    /** @var array<string,array<string,string>> server => ckey => Rigmesh session token */
    private array $rigmeshTokens = [];
    /** @var array<string,string|false> lobby name => Discord lobby ID (false while creating) */
    private array $lobbies = [];
    /** @var array<string,array<string,true>> lobby name => user IDs Discord has as members */
    private array $members = [];
    /** @var array<string,true> lobby names with a membership request in flight */
    private array $syncing = [];
    /** @var \Closure():int */
    private \Closure $clock;

    /**
     * @param \Closure(string $ckey): PromiseInterface $mint resolves {access_token, expires_in, id_token}
     * @param \Closure(array $metadata): PromiseInterface $createLobby resolves the new lobby's ID
     * @param \Closure(string $lobby, list<array> $members): PromiseInterface $updateMembers bulk add/remove, at most 25
     */
    public function __construct(
        private \Closure $mint,
        private \Closure $createLobby,
        private \Closure $updateMembers,
        private string $applicationId,
        ?\Closure $clock = null,
        private ?RigmeshVoiceBridge $rigmesh = null,
    ) {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * The roster body the game sends, normalised; null when it is not one. Only members
     * that confirmed Discord's minimum age (`"age": 1`) are returned: the rest are
     * validated, then left out, so {@see roster()} never sees them.
     */
    public static function parseRoster(mixed $data): ?array
    {
        if (!is_array($data) || ($data['v'] ?? null) !== 1 || !is_array($data['members'] ?? null) || !array_is_list($data['members'])) {
            return null;
        }
        if (count($data['members']) > self::MAX_MEMBERS) {
            return null;
        }
        $members = [];
        foreach ($data['members'] as $member) {
            if (!is_array($member)) {
                return null;
            }
            $ckey = $member['ckey'] ?? null;
            $key = $member['key'] ?? null;
            $team = $member['team'] ?? '';
            if (!is_string($ckey) || preg_match('/^[a-z0-9]{1,30}$/D', $ckey) !== 1) {
                return null;
            }
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_-]{32,64}$/D', $key) !== 1) {
                return null;
            }
            if (!is_string($team) || strlen($team) > 64 || preg_match('/[\x00-\x1F\x7F]/', $team) === 1) {
                return null;
            }
            if (array_key_exists('age', $member) && $member['age'] !== 1) {
                return null;
            }
            if (($member['age'] ?? null) !== 1) {
                unset($members[$ckey]); // not age-confirmed: not in the roster

                continue;
            }
            $members[$ckey] = ['key' => $key, 'team' => $team];
        }

        return $members;
    }

    /**
     * Parse the optional server-authoritative hearing matrix from a roster payload.
     * Each entry is `{s: speaker_ckey, l: listener_ckey, g: 0..100, m?: 0..100, c?: "p"|"r"|"t"}`.
     *
     * @return list<array{s:string,l:string,g:int,m:int,c:string}>
     */
    public static function parseMatrix(mixed $data): array
    {
        if (!is_array($data) || !isset($data['matrix']) || !is_array($data['matrix'])) {
            return [];
        }
        $edges = [];
        foreach ($data['matrix'] as $edge) {
            if (count($edges) >= self::MAX_MATRIX_EDGES) {
                break;
            }
            if (!is_array($edge)) {
                continue;
            }
            $s = $edge['s'] ?? null;
            $l = $edge['l'] ?? null;
            $g = $edge['g'] ?? null;
            $m = $edge['m'] ?? 0;
            $c = $edge['c'] ?? 'p';
            if (!is_string($s) || preg_match('/^[a-z0-9]{1,30}$/D', $s) !== 1) {
                continue;
            }
            if (!is_string($l) || preg_match('/^[a-z0-9]{1,30}$/D', $l) !== 1) {
                continue;
            }
            if (!is_int($g) || $g < 0 || $g > 100) {
                continue;
            }
            if (!is_int($m) || $m < 0 || $m > 100) {
                continue;
            }
            if (!is_string($c) || !in_array($c, ['p', 'r', 't'], true)) {
                continue;
            }
            if ($g === 0 || $s === $l) {
                continue;
            }
            $edges[] = ['s' => $s, 'l' => $l, 'g' => $g, 'm' => $m, 'c' => $c];
        }

        return $edges;
    }

    /**
     * The name a roster's call is kept under. Hosts that run several worlds behind one
     * bot server (Pocket Stronghold's lobby and fortress slots) name the world in the
     * roster ("world"), so each world gets its own call; others use the server key.
     */
    public static function rosterServer(string $server, mixed $data): string
    {
        $world = is_array($data) ? ($data['world'] ?? null) : null;

        return is_string($world) && preg_match('/^[a-z0-9_-]{1,40}$/D', $world) === 1 ? $server.'/'.$world : $server;
    }

    /**
     * Where a Team OOC line from ckey can go: the team lobby's ID and the player's token, when
     * the latest roster has ckey on that team, Discord has confirmed them as a member, and
     * every confirmed member is someone the roster has on that team now. While a player who
     * left the team (or the world) is still in the lobby, during REMOVE_GRACE or until
     * Discord confirms the removal, team lines stay in game so they never reach them.
     *
     * @return array{lobby:string,token:string}|null
     */
    public function teamLine(string $server, string $ckey, string $team): ?array
    {
        $name = 'team:'.$server.':'.$team;
        $lobby = $this->lobbies[$name] ?? null;
        $token = $this->tokens[$ckey] ?? null;
        $presence = $this->rosters[$server][$ckey] ?? null;
        if (!is_string($lobby) || $token === null || $presence === null || isset($presence['gone']) || $presence['team'] !== $team) {
            return null;
        }
        if (!isset($this->members[$name][$token['user_id']]) || $token['expires_at'] <= ($this->clock)()) {
            return null;
        }
        $teamUsers = [];
        foreach ($this->rosters[$server] as $other => $seen) {
            if (!isset($seen['gone']) && $seen['team'] === $team && isset($this->tokens[$other])) {
                $teamUsers[$this->tokens[$other]['user_id']] = true;
            }
        }
        foreach ($this->members[$name] as $user => $_) {
            if (!isset($teamUsers[(string) $user])) {
                return null;
            }
        }

        return ['lobby' => $lobby, 'token' => $token['access_token']];
    }

    /**
     * The server, team and ckey behind a message in a team lobby, or null for any other lobby
     * or an author who is not on that team's roster now.
     *
     * @return array{server:string,team:string,ckey:string}|null
     */
    public function teamAuthor(string $lobbyId, string $userId): ?array
    {
        $name = array_search($lobbyId, $this->lobbies, true);
        if (!is_string($name) || !str_starts_with($name, 'team:')) {
            return null;
        }
        foreach ($this->tokens as $ckey => $token) {
            if ($token['user_id'] !== $userId) {
                continue;
            }
            foreach ($this->rosters as $server => $roster) {
                $presence = $roster[(string) $ckey] ?? null;
                if ($presence !== null && !isset($presence['gone']) && $name === 'team:'.$server.':'.$presence['team']) {
                    return ['server' => $server, 'team' => $presence['team'], 'ckey' => (string) $ckey];
                }
            }
        }

        return null;
    }

    /** What the launcher shows instead of its key. */
    public static function tokenId(string $key): string
    {
        return hash('sha256', self::TOKEN_LABEL.$key);
    }

    /**
     * Takes one world's roster, starts any minting and lobby work it needs, and
     * returns the Discord user IDs known so far for its ckeys.
     *
     * @param  array<string,array{key:string,team:string}> $members from {@see parseRoster()}
     * @param  list<array{s:string,l:string,g:int,m:int,c:string}> $matrix optional hearing matrix from {@see parseMatrix()}
     * @return array<string,string>                        ckey => Discord user ID
     */
    public function roster(string $server, array $members, array $matrix = [], ?int $gen = null): array
    {
        $now = ($this->clock)();
        if ($gen !== null && isset($this->worldGen[$server]) && $gen < $this->worldGen[$server]) {
            // Stale replay: do not extend the world-silence lease or alter presence.
            return [];
        }
        $this->worldGen[$server] = $gen ?? (($this->worldGen[$server] ?? 0) + 1);
        $this->lastRosterAt[$server] = $now;
        $this->matrices[$server] = $matrix;

        // PHP turns numeric array keys ("123") into integers; ckeys stay strings.
        $members = array_combine(array_map('strval', array_keys($members)), array_values($members)) ?: [];
        foreach ($this->keys as $id => $owner) {
            if ($owner['server'] === $server && (!isset($members[$owner['ckey']]) || $members[$owner['ckey']]['key'] !== $owner['key'])) {
                unset($this->keys[$id]);
            }
        }
        $presence = $this->rosters[$server] ?? [];
        foreach ($members as $ckey => $member) {
            $ckey = (string) $ckey;
            $this->keys[self::tokenId($member['key'])] = ['server' => $server, 'ckey' => $ckey, 'key' => $member['key']];
            $presence[$ckey] = ['team' => $member['team'], 'seen' => $now];
            if (!isset($this->rigmeshTokens[$server][$ckey])) {
                $this->rigmeshTokens[$server][$ckey] = bin2hex(random_bytes(24));
            }
            $this->ensureToken($ckey);
        }
        // The grace period runs from the first roster without the player.
        foreach ($presence as $ckey => $seen) {
            if (isset($members[(string) $ckey])) {
                continue;
            }
            if (isset($this->rigmeshTokens[$server][$ckey])) {
                unset($this->rigmeshTokens[$server][$ckey]);
                $revokedUser = $this->tokens[$ckey]['user_id'] ?? null;
                if ($revokedUser !== null && $this->rigmesh?->isConfigured()) {
                    $this->rigmesh->revokeMember($server, $revokedUser);
                }
            }
            $gone = $seen['gone'] ?? $now;
            if ($gone <= $now - self::REMOVE_GRACE) {
                unset($presence[$ckey]);
            } else {
                $presence[$ckey]['gone'] = $gone;
            }
        }
        $this->rosters[$server] = $presence;
        $this->syncServer($server);
        $this->syncRigmesh($server);

        $ids = [];
        foreach ($members as $ckey => $member) {
            $ckey = (string) $ckey;
            if (isset($this->tokens[$ckey])) {
                $ids[$ckey] = $this->tokens[$ckey]['user_id'];
            }
        }

        return $ids;
    }

    /**
     * Immediately revoke a player's voice access with zero grace.
     */
    public function revoke(string $server, string $ckey): bool
    {
        $existed = isset($this->rosters[$server][$ckey]) || isset($this->rigmeshTokens[$server][$ckey]);
        foreach ($this->keys as $id => $owner) {
            if ($owner['server'] === $server && $owner['ckey'] === $ckey) {
                unset($this->keys[$id]);
                $existed = true;
            }
        }
        unset($this->rosters[$server][$ckey], $this->rigmeshTokens[$server][$ckey]);
        $userId = $this->tokens[$ckey]['user_id'] ?? null;
        if ($userId !== null && $this->rigmesh?->isConfigured()) {
            $this->rigmesh->revokeMember($server, $userId);
        }
        $this->syncServer($server);

        return $existed;
    }

    /**
     * Periodic lease reconciliation (call every {@see RECONCILE_INTERVAL} seconds).
     * Expires worlds silent longer than {@see ROSTER_LEASE} fail-closed and retries
     * pending Discord lobby updates without waiting for another roster POST.
     *
     * @return list<string> server keys whose world-silence lease expired
     */
    public function tick(): array
    {
        $now = ($this->clock)();
        $expired = [];
        foreach (array_keys($this->rosters) as $server) {
            $last = $this->lastRosterAt[$server] ?? 0;
            if ($now - $last > self::ROSTER_LEASE) {
                foreach ($this->keys as $id => $owner) {
                    if ($owner['server'] === $server) {
                        unset($this->keys[$id]);
                    }
                }
                if ($this->rigmesh?->isConfigured()) {
                    foreach (array_keys($this->rosters[$server]) as $ckey) {
                        $userId = $this->tokens[$ckey]['user_id'] ?? null;
                        if ($userId !== null) {
                            $this->rigmesh->revokeMember($server, $userId);
                        }
                    }
                }
                $this->rosters[$server] = [];
                $this->matrices[$server] = [];
                $this->rigmeshTokens[$server] = [];
                $expired[] = $server;
                $this->syncServer($server);
                continue;
            }
            $changed = false;
            foreach ($this->rosters[$server] as $ckey => $seen) {
                if (isset($seen['gone']) && $seen['gone'] <= $now - self::REMOVE_GRACE) {
                    unset($this->rosters[$server][$ckey]);
                    $changed = true;
                }
            }
            if ($changed) {
                $this->syncServer($server);
            } else {
                $this->syncServer($server);
            }
        }

        return $expired;
    }

    /**
     * The launcher's sealed token answer for a token ID, or null when the ID
     * is unknown, its world lease expired, or its token is not ready yet.
     */
    public function token(string $id): ?string
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $id) !== 1 || !isset($this->keys[$id])) {
            return null;
        }
        $now = ($this->clock)();
        $owner = $this->keys[$id];
        $last = $this->lastRosterAt[$owner['server']] ?? null;
        if ($last === null || $now - $last > self::ROSTER_LEASE) {
            return null;
        }
        $token = $this->tokens[$owner['ckey']] ?? null;
        if ($token === null || $token['expires_at'] <= $now) {
            $this->ensureToken($owner['ckey']);

            return null;
        }
        $fields = [
            'v' => 1,
            'application_id' => $this->applicationId,
            'server' => $owner['server'],
            'user_id' => $token['user_id'],
            'access_token' => $token['access_token'],
            'expires_in' => $token['expires_at'] - $now,
        ];
        $rigmeshUrl = $this->rigmesh?->isConfigured() ? $this->rigmesh->voiceUrl() : null;
        $rigmeshTok = $this->rigmeshTokens[$owner['server']][$owner['ckey']] ?? null;
        if ($rigmeshUrl !== null && $rigmeshTok !== null) {
            $fields['transport'] = $this->rigmesh->transportMode();
            $fields['rigmesh_url'] = $rigmeshUrl;
            $fields['rigmesh_token'] = $rigmeshTok;
            $fields['rigmesh_user'] = $token['user_id'];
        } else {
            $fields['transport'] = 'discord';
        }
        $payload = json_encode($fields, JSON_THROW_ON_ERROR);

        return json_encode(['v' => 1, 'sealed' => self::seal($owner['key'], $id, $payload)], JSON_THROW_ON_ERROR);
    }

    /** AES-256-GCM under HKDF-SHA256(key, SEAL_INFO); AAD is the token ID. base64(nonce|ciphertext|tag). */
    public static function seal(string $key, string $id, string $plaintext): string
    {
        $nonce = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', self::sealKey($key), OPENSSL_RAW_DATA, $nonce, $tag, $id, 16);
        if ($ciphertext === false) {
            throw new \RuntimeException('Voice token sealing failed');
        }

        return base64_encode($nonce.$ciphertext.$tag);
    }

    /** The inverse of {@see seal()}, for tests and tooling. Null when it does not open. */
    public static function open(string $key, string $id, string $sealed): ?string
    {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) < 28) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 12, -16), 'aes-256-gcm', self::sealKey($key), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, -16), $id);

        return $plain === false ? null : $plain;
    }

    private static function sealKey(string $key): string
    {
        return hash_hkdf('sha256', $key, 32, self::SEAL_INFO);
    }

    /** The Discord user ID inside a token response's id_token (its `sub`), or null. */
    public static function userIdFromIdToken(mixed $idToken): ?string
    {
        if (!is_string($idToken) || substr_count($idToken, '.') !== 2) {
            return null;
        }
        $part = explode('.', $idToken)[1];
        $json = base64_decode(strtr($part, '-_', '+/').str_repeat('=', (4 - strlen($part) % 4) % 4), true);
        $claims = $json === false ? null : json_decode($json, true);
        $sub = is_array($claims) ? ($claims['sub'] ?? null) : null;

        return is_string($sub) && preg_match('/^[0-9]{17,20}$/D', $sub) === 1 ? $sub : null;
    }

    /** Lobby names for one world, for tests and status. */
    public function lobbyIds(): array
    {
        return array_filter($this->lobbies, 'is_string');
    }

    public function memberIds(string $lobby): array
    {
        return array_map('strval', array_keys($this->members[$lobby] ?? []));
    }

    private function ensureToken(string $ckey): void
    {
        $token = $this->tokens[$ckey] ?? null;
        if (isset($this->minting[$ckey]) || ($token !== null && $token['expires_at'] > ($this->clock)() + self::TOKEN_MARGIN)) {
            return;
        }
        $this->minting[$ckey] = true;
        ($this->mint)($ckey)->then(function ($response) use ($ckey): void {
            unset($this->minting[$ckey]);
            $response = (array) $response;
            $user = self::userIdFromIdToken($response['id_token'] ?? null);
            $access = $response['access_token'] ?? null;
            $expires = (int) ($response['expires_in'] ?? 0);
            if ($user === null || !is_string($access) || $access === '' || $expires <= 0) {
                return;
            }
            $this->tokens[$ckey] = ['user_id' => $user, 'access_token' => $access, 'expires_at' => ($this->clock)() + $expires];
            foreach (array_keys($this->rosters) as $server) {
                if (isset($this->rosters[$server][$ckey])) {
                    $this->syncServer($server);
                    $this->syncRigmesh($server);
                }
            }
        }, function () use ($ckey): void {
            unset($this->minting[$ckey]);
        });
    }

    /** Desired members of every lobby belonging to one world. */
    private function desired(string $server): array
    {
        $want = ['region:'.$server => []];
        foreach ($this->rosters[$server] ?? [] as $ckey => $presence) {
            $user = $this->tokens[$ckey]['user_id'] ?? null;
            if ($user === null) {
                continue;
            }
            $want['region:'.$server][$user] = true;
            if ($presence['team'] !== '') {
                $want['team:'.$server.':'.$presence['team']][$user] = true;
            }
        }
        foreach (array_keys($this->lobbies) as $name) {
            if (str_starts_with($name, 'team:'.$server.':') && !isset($want[$name])) {
                $want[$name] = []; // empty a team nobody is on any more
            }
        }

        return $want;
    }

    private function syncRigmesh(string $server): void
    {
        if ($this->rigmesh === null || !$this->rigmesh->isConfigured()) {
            return;
        }
        $members = [];
        $ckeyToId = [];
        foreach ($this->rosters[$server] ?? [] as $ckey => $presence) {
            if (isset($presence['gone'])) {
                continue;
            }
            $userId = $this->tokens[$ckey]['user_id'] ?? null;
            if ($userId === null) {
                continue;
            }
            $ckeyToId[(string) $ckey] = $userId;
            $members[] = ['ckey' => (string) $ckey, 'user_id' => $userId, 'team' => $presence['team']];
            $sessionTok = $this->rigmeshTokens[$server][$ckey] ?? null;
            if ($sessionTok !== null) {
                $this->rigmesh->grantSession($server, (string) $ckey, $userId, $sessionTok, 300);
            }
        }
        $matrix = [];
        foreach ($this->matrices[$server] ?? [] as $edge) {
            $sId = $ckeyToId[$edge['s']] ?? null;
            $lId = $ckeyToId[$edge['l']] ?? null;
            if ($sId === null || $lId === null) {
                continue;
            }
            $matrix[] = ['s' => $sId, 'l' => $lId, 'g' => $edge['g'], 'm' => $edge['m'], 'c' => $edge['c']];
        }
        $this->rigmesh->syncRoster($server, $members, $matrix, $this->worldGen[$server] ?? 1);
    }

    private function syncServer(string $server): void
    {
        foreach ($this->desired($server) as $name => $users) {
            $this->syncLobby($server, $name, $users);
        }
    }

    private function syncLobby(string $server, string $name, array $users): void
    {
        if (isset($this->syncing[$name])) {
            return;
        }
        if (!isset($this->lobbies[$name])) {
            if (!$users) {
                return;
            }
            $this->lobbies[$name] = false;
            $kind = str_starts_with($name, 'team:') ? 'team' : 'region';
            $metadata = ['civ13_server' => $server, 'civ13_kind' => $kind];
            if ($kind === 'team') {
                $metadata['civ13_team'] = substr($name, strlen('team:'.$server.':'));
            }
            ($this->createLobby)($metadata)->then(function ($id) use ($server, $name): void {
                if (!is_string($id) || $id === '') {
                    unset($this->lobbies[$name]);

                    return;
                }
                $this->lobbies[$name] = $id;
                $this->members[$name] = [];
                $this->syncServer($server);
            }, function () use ($name): void {
                unset($this->lobbies[$name]);
            });

            return;
        }
        $lobby = $this->lobbies[$name];
        if ($lobby === false) {
            return;
        }
        $have = $this->members[$name] ?? [];
        $changes = [];
        foreach ($users as $user => $_) {
            if (!isset($have[$user])) {
                $changes[] = ['id' => (string) $user];
            }
        }
        foreach ($have as $user => $_) {
            if (!isset($users[$user])) {
                $changes[] = ['id' => (string) $user, 'remove_member' => true];
            }
        }
        if (!$changes) {
            return;
        }
        $batch = array_slice($changes, 0, 25);
        $this->syncing[$name] = true;
        ($this->updateMembers)($lobby, $batch)->then(function ($confirmed = null) use ($server, $name, $batch): void {
            unset($this->syncing[$name]);
            // Discord can leave out an addition it refused; only confirmed
            // additions count, so the rest are tried again on the next roster.
            $added = is_array($confirmed) ? array_flip(array_map('strval', $confirmed)) : null;
            $progress = false;
            foreach ($batch as $change) {
                if ($change['remove_member'] ?? false) {
                    unset($this->members[$name][$change['id']]);
                    $progress = true;
                } elseif ($added === null || isset($added[$change['id']])) {
                    $this->members[$name][$change['id']] = true;
                    $progress = true;
                }
            }
            if ($progress) {
                $this->syncServer($server); // the next batch, if any
            }
        }, function ($error = null) use ($name): void {
            unset($this->syncing[$name]); // the next roster tries again
            if ($error instanceof \Discord\Http\Exceptions\NotFoundException) {
                // Discord deleted the lobby (idle timeout); make a new one next time.
                unset($this->lobbies[$name], $this->members[$name]);
            }
        });
    }
}
