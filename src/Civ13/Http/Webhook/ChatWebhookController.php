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

use Civ13\Civ13;
use Civ13\GameServer;
use Civ13\Http\RequestContext;
use Discord\Discord;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Http\Message\Response as HttpResponse;

/**
 * Handles structured chat (OOC, IC, emote), lobby, team chat, garbage, and transit (login/logout) webhooks.
 */
final class ChatWebhookController
{
    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly \Closure $option,
        private readonly \Closure $roleId,
        private readonly \Closure $channelId,
        private readonly \Closure $isParoled,
        private readonly \Closure $gameserver,
        private readonly \Closure $sendMessage,
        private readonly \Closure $scrutinizeCkey,
        private readonly \Closure $socialLobbiesProvider,
        private readonly \Closure $teamChatProvider,
    ) {
    }

    public function handleOocWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->handleStructuredChatWebhook($request, $gameserver, 'ooc');
    }

    public function handleStructuredChatWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind): HttpResponse
    {
        if (! in_array($kind, ['ooc', 'ic', 'me'], true)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $context = RequestContext::forRequest($request);
        $data = $context->paramData();
        $key = ($this->option)('http_key', '');
        $requestKey = $context->queryParams['key'] ?? null;
        if (! is_string($key) || $key === '' || ! is_string($requestKey) || ! hash_equals($key, $requestKey)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (
            ! is_string($data['ckey'] ?? null) || ! preg_match('/^[A-Za-z0-9_ ]{1,64}$/D', $data['ckey'])
            || ! is_string($data['message'] ?? null) || $data['message'] === '' || strlen($data['message']) > 16384
            || str_contains($data['message'], "\0")
        ) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $ckey = Civ13::sanitizeInput($data['ckey']);
        if ($ckey === '') {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if ($gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $channel = $kind === 'ooc' ? ($gameserver->ooc ?? null) : ($gameserver->ic ?? null);
        if (! $channel || ! $this->discord->getChannel($channel)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $message = strip_tags(htmlspecialchars_decode(html_entity_decode($data['message'])));
        if ($message === '') {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if ($kind === 'me') {
            $message = '**__['.date('H:i:s').'] EMOTE__ '.$ckey.':** '.$message;
        }
        $relay = fn () => $gameserver->gameChatWebhookRelay($message, $channel, $ckey, $kind === 'ooc')
            ->then(null, fn (\Throwable $error) => $this->logger->error('Structured chat relay failed: '.$error->getMessage()));

        if ($kind === 'ooc' && ($lobbies = ($this->socialLobbiesProvider)()) && $lobbies->enabled($gameserver->key.':ooc')) {
            $lobbies->send($gameserver->key.':ooc', strtolower(preg_replace('/[^A-Za-z0-9]/', '', $ckey)), $message, $relay);
        } else {
            $relay();
        }

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function handleLobbyWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $context = RequestContext::forRequest($request);
        $data = $context->paramData();
        $key = ($this->option)('http_key', '');
        $requestKey = $context->queryParams['key'] ?? null;
        if (! is_string($key) || $key === '' || ! is_string($requestKey) || ! hash_equals($key, $requestKey)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $kind = $data['kind'] ?? 'chat';
        if (! is_string($kind) || ! in_array($kind, ['chat', 'join_screen', 'entered'], true)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (! is_string($data['ckey'] ?? null) || ! preg_match('/^[A-Za-z0-9_ ]{1,64}$/D', $data['ckey'])) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $ckey = Civ13::sanitizeInput($data['ckey']);
        if ($ckey === '') {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (
            $kind === 'chat'
            && (! is_string($data['message'] ?? null) || $data['message'] === '' || strlen($data['message']) > 16384 || str_contains($data['message'], "\0"))
        ) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if ($gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $channel = $gameserver->lobby ?? '';
        if (! $channel || ! $this->discord->getChannel($channel)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $time = '['.date('H:i:s').']';
        if ($kind === 'chat') {
            $message = strip_tags(htmlspecialchars_decode(html_entity_decode($data['message'])));
            if ($message === '') {
                return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
            }
            $send = fn () => $gameserver->gameChatWebhookRelay("**__{$time} LOBBY__ $ckey:** $message", $channel, $ckey, true)
                ->then(null, fn (\Throwable $error) => $this->logger->error('Lobby relay failed: '.$error->getMessage()));
            if (($lobbies = ($this->socialLobbiesProvider)()) && $lobbies->enabled($gameserver->key.':lobby')) {
                $lobbies->send($gameserver->key.':lobby', strtolower(preg_replace('/[^A-Za-z0-9]/', '', $ckey)), $message, $send);
            } else {
                $send();
            }

            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }

        $name = self::lobbyMarkdownName($data['ckey']);
        $line = $kind === 'join_screen' ? "`{$time}` **{$name}** is on the join screen." : "`{$time}` **{$name}** entered the world.";
        $gameserver->gameChatWebhookRelay($line, $channel)
            ->then(null, fn (\Throwable $error) => $this->logger->error('Lobby relay failed: '.$error->getMessage()));

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public static function lobbyMarkdownName(string $key): string
    {
        return preg_replace('/([\\\\_*~`|>])/', '\\\\$1', $key) ?? $key;
    }

    public function handleTeamWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $context = RequestContext::forRequest($request);
        $data = $context->paramData();
        $key = ($this->option)('http_key', '');
        $requestKey = $context->queryParams['key'] ?? null;
        if (! is_string($key) || $key === '' || ! is_string($requestKey) || ! hash_equals($key, $requestKey) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $ckey = $data['ckey'] ?? null;
        $team = $data['team'] ?? null;
        $message = $data['message'] ?? null;
        if (
            ! is_string($ckey) || preg_match('/^[a-z0-9]{1,30}$/D', $ckey) !== 1
            || ! is_string($team) || $team === '' || strlen($team) > 64
            || ! is_string($message) || $message === '' || strlen($message) > 16384 || str_contains($message, "\0")
        ) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $text = strip_tags(htmlspecialchars_decode(html_entity_decode($message)));
        ($this->teamChatProvider)()->send($gameserver->key, $ckey, html_entity_decode($team), $text);

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function handleGarbageWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        if ($gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (! isset($gameserver->adminlog)) {
            return HttpResponse::plaintext('Webhook Channel Not Defined')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        if (! $this->discord->getChannel($channelId = $gameserver->adminlog)) {
            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }

        $data = RequestContext::decodeParamData($request);
        $time = '['.date('H:i:s', time()).']';
        $ckey = isset($data['ckey']) ? Civ13::sanitizeInput((string) $data['ckey']) : '(NULL)';
        $message = isset($data['message']) ? strip_tags(htmlspecialchars_decode(html_entity_decode((string) $data['message']))) : '(NULL)';
        $gameserver->gameChatWebhookRelay("**__{$time} GARBAGE__ $ckey:** $message", $channelId, $ckey);

        return new HttpResponse(HttpResponse::STATUS_OK);
    }

    public function handleLoginWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        if ($gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (! isset($gameserver->transit)) {
            return HttpResponse::plaintext('Webhook Channel Not Defined')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        if (! $this->discord->getChannel($channelId = $gameserver->transit)) {
            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        $paroleChannelId = ($this->channelId)('parole_notif');
        $paroleNotifChannel = $paroleChannelId !== null ? $this->discord->getChannel($paroleChannelId) : null;

        $data = RequestContext::decodeParamData($request);
        if (
            ! is_string($data['ckey'] ?? null) || ! preg_match('/^[A-Za-z0-9_ ]{1,64}$/D', $data['ckey'])
            || ($ckey = Civ13::sanitizeInput($data['ckey'])) === ''
        ) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        foreach (['ip', 'cid'] as $field) {
            if (array_key_exists($field, $data) && (! is_string($data[$field]) || strlen($data[$field]) > 128 || str_contains($data[$field], "\0"))) {
                return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
            }
        }
        if ($enabled = ($this->gameserver)($gameserver->key)) {
            if (! in_array($ckey, $enabled->players, true)) {
                $enabled->players[] = $ckey;
            }
        }

        $time = '['.date('H:i:s', time()).']';
        $message = "$ckey connected to the server";
        if (isset($data['ip'])) {
            $message .= " with IP of {$data['ip']}";
        }
        if (isset($data['cid'])) {
            $message .= " and CID of {$data['cid']}";
        }
        $message .= '.';
        $gameserver->logPlayerLogin($ckey, $time, $data['ip'] ?? '', $data['cid'] ?? '')
            ->then(null, fn (\Throwable $error) => $this->logger->error('Player login persistence failed', ['exception' => $error]));

        if ($paroleNotifChannel && ($this->isParoled)($ckey)) {
            $paroleRole = ($this->roleId)('Parolemin');
            $message2 = ($paroleRole !== null ? "<@&{$paroleRole}>, " : '')."`$ckey` has logged into `{$gameserver->name}`";
            ($this->sendMessage)($paroleNotifChannel, $message2);
        }

        $gameserver->gameChatWebhookRelay($message, $channelId, $ckey, true, false);
        if ($ckey !== '(NULL)') {
            try {
                ($this->scrutinizeCkey)($ckey);
            } catch (\Throwable $e) {
                $this->logger->warning("Login scrutiny for `$ckey` failed: {$e->getMessage()}");
            }
            try {
                $gameserver->panicCheck($ckey);
            } catch (\Throwable $e) {
                $this->logger->warning("Panic bunker check for `$ckey` failed: {$e->getMessage()}");
            }
        }

        return new HttpResponse(HttpResponse::STATUS_OK);
    }

    public function handleLogoutWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        if ($gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (! isset($gameserver->transit)) {
            return HttpResponse::plaintext('Webhook Channel Not Defined')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        if (! $this->discord->getChannel($channelId = $gameserver->transit)) {
            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        $paroleChannelId = ($this->channelId)('parole_notif');
        $paroleNotifChannel = $paroleChannelId !== null ? $this->discord->getChannel($paroleChannelId) : null;

        $data = RequestContext::decodeParamData($request);
        if (
            ! is_string($data['ckey'] ?? null) || ! preg_match('/^[A-Za-z0-9_ ]{1,64}$/D', $data['ckey'])
            || ($ckey = Civ13::sanitizeInput($data['ckey'])) === ''
        ) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        foreach (['ip', 'cid'] as $field) {
            if (array_key_exists($field, $data) && (! is_string($data[$field]) || strlen($data[$field]) > 128 || str_contains($data[$field], "\0"))) {
                return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
            }
        }
        $time = '['.date('H:i:s', time()).']';
        $message = "$ckey disconnected from the server.";
        $gameserver->logPlayerLogout($ckey, $time)
            ->then(null, fn (\Throwable $error) => $this->logger->error('Player logout persistence failed', ['exception' => $error]));

        $gameserver->gameChatWebhookRelay($message, $channelId, $ckey, true, false);
        if ($paroleNotifChannel && ($this->isParoled)($ckey)) {
            $paroleRole = ($this->roleId)('Parolemin');
            $message2 = ($paroleRole !== null ? "<@&{$paroleRole}>, " : '')."`$ckey` has log out of `{$gameserver->name}`";
            ($this->sendMessage)($paroleNotifChannel, $message2);
        }

        return new HttpResponse(HttpResponse::STATUS_OK);
    }
}
