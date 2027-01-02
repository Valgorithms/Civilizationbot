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

namespace Civ13\Http\Webhook;

use Civ13\GameServer;
use Civ13\Http\RequestContext;
use Civ13\SocialLobbies;
use Civ13\TeamChat;
use Civ13\VoiceLobbies;
use Discord\Discord;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\Http\Message\Response as HttpResponse;
use React\Promise\PromiseInterface;

/**
 * Handles launcher voice roster/token routes, Discord webhook events, and shared SocialLobbies/TeamChat state.
 */
final class VoiceWebhookController
{
    private ?VoiceLobbies $voiceLobbies = null;
    private ?SocialLobbies $socialLobbies = null;
    private ?TeamChat $teamChat = null;
    private ?\Closure $lobbySender = null;
    private bool $socialLobbiesTried = false;

    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly \Closure $option,
        private readonly \Closure $gameserver,
        private readonly ?LoopInterface $loop = null,
    ) {
    }

    public function handleVoiceRosterWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = ($this->option)('http_key', '');
        $key = $request->getHeaderLine('X-Webhook-Key');
        if (! is_string($secret) || $secret === '' || $key === '' || ! hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $data = RequestContext::forRequest($request)->jsonBody(131072, 5);
        if (($members = VoiceLobbies::parseRoster($data)) === null) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (! $voice = $this->voiceLobbies()) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }

        return HttpResponse::json(['ids' => (object) $voice->roster(VoiceLobbies::rosterServer($gameserver->key, $data), $members)]);
    }

    public function handleVoiceToken(ServerRequestInterface $request): HttpResponse
    {
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $data = RequestContext::forRequest($request)->jsonBody(256, 2);
        $id = is_array($data) ? ($data['id'] ?? null) : null;
        if (! is_string($id) || preg_match('/^[0-9a-f]{64}$/D', $id) !== 1) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $sealed = $this->voiceLobbies()?->token($id);

        return $sealed === null
            ? HttpResponse::json(['v' => 1, 'ready' => false])->withStatus(HttpResponse::STATUS_ACCEPTED)
            : HttpResponse::plaintext($sealed)->withHeader('Content-Type', 'application/json');
    }

    public function handleDiscordEventsWebhook(ServerRequestInterface $request): HttpResponse
    {
        $key = $this->discord->application->verify_key ?? null;
        $body = (string) $request->getBody();
        if (
            $request->getMethod() !== 'POST'
            || ! is_string($key)
            || ! self::validDiscordSignature($key, $request->getHeaderLine('X-Signature-Ed25519'), $request->getHeaderLine('X-Signature-Timestamp'), $body)
        ) {
            return new HttpResponse(HttpResponse::STATUS_UNAUTHORIZED);
        }
        $data = json_decode($body, true, 32);
        if (is_array($data) && ($data['type'] ?? null) === 1) {
            if ($this->teamChat()->inbound($data['event'] ?? null) === null && ($lobbies = $this->socialLobbies())) {
                $lobbies->inbound($data['event'] ?? null);
            }
        }

        return new HttpResponse(HttpResponse::STATUS_NO_CONTENT);
    }

    public static function validDiscordSignature(string $publicKeyHex, string $signatureHex, string $timestamp, string $body): bool
    {
        if (! function_exists('sodium_crypto_sign_verify_detached') || strlen($body) > 262144 || ! ctype_xdigit($publicKeyHex) || strlen($publicKeyHex) !== 64 || ! ctype_xdigit($signatureHex) || strlen($signatureHex) !== 128 || $timestamp === '') {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached(hex2bin($signatureHex), $timestamp.$body, hex2bin($publicKeyHex));
        } catch (\SodiumException) {
            return false;
        }
    }

    public function voiceLobbies(): ?VoiceLobbies
    {
        if ($this->voiceLobbies !== null) {
            return $this->voiceLobbies;
        }
        $application = $this->discord->application->id ?? null;
        if (! is_string($application) || $application === '') {
            return null;
        }
        $discord = $this->discord;

        return $this->voiceLobbies = new VoiceLobbies(
            mint: static fn (string $ckey): PromiseInterface => $discord->getHttpClient()->post(\Discord\Http\Endpoint::PARTNER_SDK_TOKEN_BOT, [
                'external_user_id' => 'byond:'.$ckey,
                'preferred_global_name' => $ckey,
            ]),
            createLobby: static fn (array $metadata): PromiseInterface => $discord->lobbies->createLobby([
                'metadata' => $metadata,
                'idle_timeout_seconds' => VoiceLobbies::IDLE_TIMEOUT,
            ])->then(static fn ($lobby) => (string) $lobby->id),
            updateMembers: static fn (string $lobby, array $members): PromiseInterface => $discord->lobbies->bulkUpdateMembers($lobby, $members)
                ->then(static function ($confirmed): array {
                    $ids = [];
                    foreach ($confirmed as $member) {
                        $ids[] = (string) ($member->id ?? '');
                    }

                    return $ids;
                }),
            applicationId: $application,
        );
    }

    public function socialLobbies(): ?SocialLobbies
    {
        if ($this->socialLobbies !== null || $this->socialLobbiesTried) {
            return $this->socialLobbies;
        }
        $channels = ($this->option)('social_lobbies');
        if (! is_array($channels) || $channels === [] || ! is_string($this->discord->application->id ?? null)) {
            return null;
        }
        $this->socialLobbiesTried = true;
        $clean = [];
        foreach ($channels as $channel => $settings) {
            if (is_string($channel) && preg_match('/^[a-z0-9_-]+:(ooc|lobby)$/D', $channel)) {
                $clean[$channel] = ['linked' => is_array($settings) && ! empty($settings['linked'])];
            }
        }
        if ($clean === []) {
            return null;
        }
        $discord = $this->discord;
        $loop = $this->loop ?? $this->discord->getLoop();

        return $this->socialLobbies = new SocialLobbies(
            channels: $clean,
            mint: static fn (string $ckey): PromiseInterface => $discord->getHttpClient()->post(\Discord\Http\Endpoint::PARTNER_SDK_TOKEN_BOT, [
                'external_user_id' => 'byond:'.$ckey,
                'preferred_global_name' => $ckey,
            ]),
            createLobby: static fn (array $metadata): PromiseInterface => $discord->lobbies->createLobby([
                'metadata' => $metadata,
                'idle_timeout_seconds' => SocialLobbies::IDLE_TIMEOUT,
            ])->then(static fn ($lobby) => (string) $lobby->id),
            addMembers: static fn (string $lobby, array $ids): PromiseInterface => $discord->lobbies->bulkUpdateMembers($lobby, array_map(static fn (string $id): array => ['id' => $id], $ids)),
            sendAs: $this->lobbySender(),
            toGame: function (string $channel, string $author, string $text) use ($clean): bool {
                [$key, $kind] = explode(':', $channel, 2);
                if (! $gameserver = ($this->gameserver)($key)) {
                    return false;
                }
                $sender = "{$author} (Discord)";
                if (! $clean[$channel]['linked'] && $discordChannel = ($kind === 'ooc' ? ($gameserver->ooc ?? null) : ($gameserver->lobby ?? null))) {
                    $gameserver->gameChatWebhookRelay("**{$sender}:** {$text}", $discordChannel, null, true)
                        ->then(null, fn (\Throwable $e) => $this->logger->warning('Lobby line relay failed: '.$e->getMessage()));
                }

                return $kind === 'ooc' ? $gameserver->OOCMessage($text, $sender) : $gameserver->LobbyMessage($text, $sender);
            },
            later: static fn (float $seconds, \Closure $fn) => $loop->addTimer($seconds, $fn),
            limit: SocialLobbies::LIMIT - TeamChat::LIMIT,
        );
    }

    public function teamChat(): TeamChat
    {
        return $this->teamChat ??= new TeamChat(
            voice: fn (): ?VoiceLobbies => $this->voiceLobbies(),
            sendAs: $this->lobbySender(),
            toGame: function (string $server, string $ckey, string $team, string $text): bool {
                if (str_contains($server, '/')) {
                    return false;
                }
                $gameserver = ($this->gameserver)($server);

                return $gameserver !== null && $gameserver->TeamMessage($ckey, $team, $text);
            },
            notice: function (string $server, string $ckey, string $team, string $text): bool {
                $gameserver = str_contains($server, '/') ? null : ($this->gameserver)($server);

                return $gameserver !== null && $gameserver->TeamNotice($ckey, $team, $text);
            },
        );
    }

    private function lobbySender(): \Closure
    {
        if ($this->lobbySender !== null) {
            return $this->lobbySender;
        }
        $discord = $this->discord;
        /** @var array<string, \Discord\OAuth2\Session> $sessions */
        $sessions = [];

        return $this->lobbySender = static function (string $token, string $lobby, string $text, array $metadata) use ($discord, &$sessions): PromiseInterface {
            if (count($sessions) > 200) {
                $sessions = [];
            }
            $session = $sessions[$token] ??= new \Discord\OAuth2\Session($discord, \Discord\OAuth2\AccessToken::fromResponse(['access_token' => $token, 'token_type' => 'Bearer']));

            return $session->getHttpClient()->post(\Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::LOBBY_MESSAGES, $lobby), ['content' => $text, 'metadata' => $metadata])
                ->then(static fn ($message) => (string) ($message->id ?? ''));
        };
    }
}
