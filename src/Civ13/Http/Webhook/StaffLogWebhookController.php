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
use Civ13\Exceptions\VerifierException;
use Civ13\GameServer;
use Civ13\Http\RequestContext;
use Civ13\LogWebhookBatcher;
use Discord\Discord;
use Discord\Parts\User\Member;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\Http\Message\Response as HttpResponse;

/**
 * Handles staff display webhooks (`asay`, `ahelp`, `urgent`) and batched game display logs (`runtime`, `admin`, `attack`).
 */
final class StaffLogWebhookController
{
    private ?LogWebhookBatcher $logWebhookBatcher = null;

    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly \Closure $option,
        private readonly \Closure $roleId,
        private readonly \Closure $channelId,
        private readonly \Closure $guildId,
        private readonly \Closure $sendMessage,
        private readonly \Closure $verifierGet,
        private readonly ?LoopInterface $loop = null,
    ) {
    }

    public static function staffWebhookNeedsPing(array $data): ?bool
    {
        $truthy = static fn (mixed $value): bool => $value === true || $value === 1 || $value === '1';
        if ($truthy($data['from_staff'] ?? null)) {
            return false;
        }
        if (($data['kind'] ?? null) === 'asay') {
            return false;
        }
        if (! isset($data['kind']) && is_string($data['message'] ?? null) && preg_match('/^__\*\*\[[^\]]*\] \([^)]*\) ASAY:\*\*__/', $data['message'])) {
            return false;
        }
        if (isset($data['staff_online']) && is_numeric($data['staff_online'])) {
            return (int) $data['staff_online'] <= 0;
        }

        return null;
    }

    public function handleStaffWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind = 'asay'): HttpResponse
    {
        if (! in_array($kind, ['asay', 'ahelp', 'urgent'], true)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $secret = ($this->option)('http_key', '');
        $supplied = $request->getQueryParams()['key'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($supplied) || ! hash_equals($secret, $supplied) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (! isset($gameserver->asay)) {
            return HttpResponse::plaintext('Webhook Channel Not Defined')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        if (! $this->discord->getChannel($channelId = $gameserver->asay)) {
            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }

        $data = RequestContext::decodeParamData($request);
        if (! is_string($data['message'] ?? null) || $data['message'] === '' || strlen($data['message']) > 16384 || str_contains($data['message'], "\0")) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $time = '['.date('H:i:s', time()).']';
        $message = ($kind === 'ahelp' ? "**__{$time} AHELP__:** " : "**__{$time}__** ")
            .strip_tags(htmlspecialchars_decode(html_entity_decode($data['message'])));
        $adminRole = ($this->roleId)('Admin');
        if ($kind === 'urgent' && $adminRole !== null) {
            $message = "<@&{$adminRole}>, ".$message;
        }

        $gameserver->gameChatWebhookRelay($message, $channelId, null, true, false)
            ->then(null, fn (\Throwable $error) => $this->logger->error('Staff display relay failed: '.$error->getMessage()));

        if ($kind === 'urgent') {
            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        $presence = self::staffWebhookNeedsPing($data);
        if ($presence === false) {
            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }

        if ($adminRole !== null && $guild = $this->discord->guilds->get('id', ($this->guildId)())) {
            $urgent = true;
            if ($presence !== true && ($playerlist = array_map('strtolower', $gameserver->players))) {
                $admins = $guild->members->filter(static fn (Member $member): bool => $member->roles->has($adminRole));
                if ($admins) {
                    try {
                        foreach ($admins as $member) {
                            if ($item = ($this->verifierGet)('discord', $member->id)) {
                                if (in_array(strtolower((string) $item['ss13']), $playerlist, true)) {
                                    $urgent = false;
                                    break;
                                }
                            }
                        }
                    } catch (VerifierException $e) {
                        $this->logger->warning("Staff presence lookup unavailable for {$kind}: {$e->getMessage()}");
                        $urgent = true;
                    }
                }
            }
            $staffBotChannel = ($this->channelId)('staff_bot');
            if ($urgent && $staffBotChannel !== null && $channel = $this->discord->getChannel($staffBotChannel)) {
                $prefix = "<@&{$adminRole}>, an urgent asay message has been received in the {$gameserver->name} server. Please see the relevant message in <#{$gameserver->asay}>: `";
                $excerpt = $message;
                $budget = max(0, 2000 - strlen($prefix) - 4);
                if (strlen($excerpt) > $budget) {
                    $excerpt = preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', substr($excerpt, 0, $budget)).'...';
                }
                ($this->sendMessage)($channel, $prefix.$excerpt.'`');
            }
        }

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function handleLogWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind): HttpResponse
    {
        $routes = ['runtime' => ['runtime', 'RUNTIME'], 'admin' => ['adminlog', 'ADMIN LOG'], 'attack' => ['attack', 'ATTACK LOG']];
        if (! isset($routes[$kind])) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $secret = ($this->option)('http_key', '');
        $supplied = $request->getQueryParams()['key'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($supplied) || ! hash_equals($secret, $supplied)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($gameserver->legacy_relay || ($kind === 'attack' && ! $gameserver->log_attacks)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        [$property, $label] = $routes[$kind];
        $channel = $gameserver->$property ?? null;
        if (! $channel || ! $this->discord->getChannel($channel)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $data = RequestContext::decodeParamData($request);
        if (! is_string($data['message'] ?? null) || $data['message'] === '' || strlen($data['message']) > 16384 || str_contains($data['message'], "\0")) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        foreach (['ckey', 'ckey2'] as $field) {
            if (array_key_exists($field, $data) && (! is_string($data[$field]) || strlen($data[$field]) > 256 || str_contains($data[$field], "\0"))) {
                return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
            }
        }
        $message = strip_tags(htmlspecialchars_decode(html_entity_decode($data['message'])));
        if ($message === '') {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $message = '**__['.date('H:i:s').'] '.$label.'__:** '.$message;
        if ($kind === 'attack' && ($first = Civ13::sanitizeInput($data['ckey'] ?? '')) !== '' && $first === Civ13::sanitizeInput($data['ckey2'] ?? '')) {
            $message .= ' (Self-Attack)';
        }
        $deliver = function (string $payload) use ($gameserver, $channel): void {
            $gameserver->gameChatWebhookRelay($payload, $channel, null, true, false)
                ->then(null, fn (\Throwable $error) => $this->logger->error('Game display-log relay failed: '.$error->getMessage()));
        };
        if ($this->loop !== null) {
            $loop = $this->loop;
            $this->logWebhookBatcher ??= new LogWebhookBatcher(
                static fn (float $seconds, callable $callback) => $loop->addTimer($seconds, $callback),
                static fn ($timer) => $loop->cancelTimer($timer),
            );
            $this->logWebhookBatcher->enqueue((string) $channel, $message, $deliver);
        } else {
            $deliver($message);
        }

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }
}
