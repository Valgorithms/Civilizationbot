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

use Civ13\GameReady;
use Civ13\GameServer;
use Civ13\Http\RequestContext;
use Discord\Discord;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Http\Message\Response as HttpResponse;

/**
 * Handles game notices, round lifecycle, world saves, shutdown notices,
 * fortress chronicle batching, altar notices, and player notices.
 */
final class NoticeWebhookController
{
    public const int CHRONICLE_GATHER_SECONDS = 60;
    public const int CHRONICLE_MAX_LINES = 15;
    public const int ALTAR_NOTICE_SECONDS = 300;
    private const array ANNOUNCED_ROUND_REGIONS = ['gaia', 'battle'];

    /** @var array<string, array{name: string, channel: string, lines: list<string>}> */
    private array $chronicleBuffer = [];
    /** @var array<string, int> */
    private array $altarNoticeAt = [];

    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly \Closure $option,
        private readonly \Closure $roleId,
        private readonly \Closure $gameserver,
        private readonly \Closure $sendMessage,
        private readonly \Closure $noticesProvider,
        private readonly ?\Closure $deferProvider = null,
    ) {
    }

    public function handleGameReadyWebhook(ServerRequestInterface $request, GameServer $gameserver, ?GameReady &$gameReady = null): HttpResponse
    {
        $params = $request->getQueryParams();
        $secret = ($this->option)('http_key', '');
        if (! is_string($secret) || $secret === '' || ! is_string($params['key'] ?? null) || ! hash_equals($secret, $params['key'])) {
            return new HttpResponse(403);
        }
        if ($request->getMethod() !== 'GET') {
            return new HttpResponse(405, ['Allow' => 'GET']);
        }
        $root = '/webhook/'.$gameserver->key;
        $path = $request->getUri()->getPath();
        if (
            ! in_array($path, [$root, $root.'/game_ready'], true)
            || ($path === $root && ($params['method'] ?? null) !== 'game_ready')
            || ($path !== $root && isset($params['method']) && $params['method'] !== 'game_ready')
        ) {
            return new HttpResponse(400);
        }
        $settings = ($this->option)('game_ready_events', ['enabled' => false]);
        if (
            ! is_array($settings) || array_keys($settings) !== ['enabled'] || ($settings['enabled'] ?? null) !== true
            || ($gameserver->enabled ?? false) !== true
            || ($this->gameserver)($gameserver->key) !== $gameserver
        ) {
            return new HttpResponse(503);
        }
        if (! is_string($params['data'] ?? null) || strlen($params['data']) > GameReady::MAX_BYTES) {
            return new HttpResponse(400);
        }
        try {
            GameReady::decode($params['data'], $gameserver->key);
            $gameReady ??= new GameReady();
            $result = $gameReady->receive($params['data'], $gameserver->key);
        } catch (\JsonException|\InvalidArgumentException) {
            return new HttpResponse(400);
        } catch (\Throwable) {
            return new HttpResponse(503);
        }
        if (! isset($result['body'])) {
            return new HttpResponse($result['status'], ['Cache-Control' => 'no-store']);
        }
        try {
            $this->logger->info('Game ready observation', ['server' => $gameserver->key, 'event_id' => $result['body']['event_id'], 'state' => $result['body']['state']]);
        } catch (\Throwable) {
        }

        return new HttpResponse(
            $result['status'],
            ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store', 'X-Civ13-Game-Ready' => $result['ack']],
            json_encode($result['body'], JSON_THROW_ON_ERROR)
        );
    }

    public static function plainGameText(string $text, int $limit): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '') ?? '');
        $text = mb_substr($text, 0, $limit);

        return preg_replace('/([\\\\_*~`|>#<@\[\]])/', '\\\\$1', $text) ?? '';
    }

    public function handleFortressEventWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = ($this->option)('http_key', '');
        $key = $request->getQueryParams()['key'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($key) || ! hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $data = RequestContext::decodeParamData($request);
        $event = $data['event'] ?? null;
        $name = $data['fortress'] ?? null;
        $id = $data['fortress_id'] ?? '';
        $text = $data['text'] ?? null;
        $date = $data['date'] ?? null;
        if (
            ! in_array($event, ['chronicle', 'founded', 'woke', 'slept'], true)
            || ! is_string($name) || $name === '' || strlen($name) > 400
            || ! is_string($id) || ! preg_match('/^[0-9a-f]{0,8}$/D', $id)
            || ($text !== null && (! is_string($text) || strlen($text) > 2000))
            || ($date !== null && (! is_string($date) || strlen($date) > 400))
            || ($event === 'chronicle' && (! is_string($text) || trim($text) === ''))
        ) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $channelId = $gameserver->fortress_chronicle !== '' ? $gameserver->fortress_chronicle : ($gameserver->discussion ?? '');
        if ($channelId === '' || ! $this->discord->getChannel($channelId)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $fortress = self::plainGameText($name, 80);
        if ($fortress === '') {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if ($event !== 'chronicle') {
            $message = match ($event) {
                'founded' => "**{$fortress}** was founded.".(is_string($text) && ($said = self::plainGameText($text, 300)) !== '' ? " {$said}" : ''),
                'woke' => "**{$fortress}** woke up. Join it from the Fortress lobby.",
                'slept' => "**{$fortress}** went to sleep.",
            };
            $this->postFortressMessage($channelId, '['.date('H:i:s').'] '.$message);

            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        $line = self::plainGameText($text, 300);
        if (is_string($date) && ($when = self::plainGameText($date, 60)) !== '') {
            $line = "{$when}: {$line}";
        }
        $bucket = $gameserver->key.'|'.($id !== '' ? $id : strtolower($fortress));
        if (isset($this->chronicleBuffer[$bucket])) {
            $this->chronicleBuffer[$bucket]['lines'][] = $line;

            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        $this->chronicleBuffer[$bucket] = ['name' => $fortress, 'channel' => $channelId, 'lines' => [$line]];
        $defer = $this->deferProvider !== null ? ($this->deferProvider)() : null;
        ($defer ?? fn (float $seconds, callable $callback) => $this->discord->getLoop()->addTimer($seconds, $callback))(
            self::CHRONICLE_GATHER_SECONDS,
            fn () => $this->flushChronicle($bucket)
        );

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function flushChronicle(string $bucket): void
    {
        if (! isset($this->chronicleBuffer[$bucket])) {
            return;
        }
        ['name' => $name, 'channel' => $channel, 'lines' => $lines] = $this->chronicleBuffer[$bucket];
        unset($this->chronicleBuffer[$bucket]);
        $shown = array_slice($lines, 0, self::CHRONICLE_MAX_LINES);
        $message = "📜 **{$name}**\n- ".implode("\n- ", $shown);
        if (($more = count($lines) - count($shown)) > 0) {
            $message .= "\n…and {$more} more ".($more === 1 ? 'entry' : 'entries').' in the chronicle.';
        }
        $this->postFortressMessage($channel, $message);
    }

    private function postFortressMessage(string $channelId, string $message): void
    {
        ($this->sendMessage)($channelId, $message, 'message.txt', true)->then(null, function (\Throwable $error): void {
            $this->logger->error('Queued fortress notice failed', ['exception' => $error]);
        });
    }

    public function handleRespawnNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver, ?int $now = null): HttpResponse
    {
        $secret = ($this->option)('http_key', '');
        $key = $request->getQueryParams()['key'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($key) || ! hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($gameserver->game() !== 'ps13') {
            return new HttpResponse(HttpResponse::STATUS_OK);
        }
        $now ??= time();
        if (($this->altarNoticeAt[$gameserver->key] ?? -PHP_INT_MAX) > $now - self::ALTAR_NOTICE_SECONDS) {
            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        $channelId = $gameserver->fortress_chronicle !== '' ? $gameserver->fortress_chronicle : ($gameserver->discussion ?? '');
        if ($channelId === '' || ! $this->discord->getChannel($channelId)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $this->altarNoticeAt[$gameserver->key] = $now;
        $where = self::noticeServerName($gameserver, RequestContext::decodeParamData($request));
        $this->postFortressMessage($channelId, '['.date('H:i:s')."] A new dwarf is ready at an altar in **{$where}**. Join to play it.");

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function handleRoundStartWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = ($this->option)('http_key', '');
        $key = $request->getQueryParams()['key'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($key) || ! hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $data = RequestContext::decodeParamData($request);
        if (! is_string($data['round'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $data['round'])) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $channelId = isset($gameserver->lobby) && $gameserver->lobby !== ''
            ? $gameserver->lobby
            : ($gameserver->discussion ?? '');
        if ($channelId === '' || ! $channel = $this->discord->getChannel($channelId)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        try {
            $gameserver->logNewRound($data['round'], '['.date('H:i:s').']');
        } catch (\Throwable $error) {
            $this->logger->error('Round persistence failed', ['exception' => $error]);

            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $region = $data['region'] ?? null;
        if (is_string($region) && $region !== '' && ! in_array(strtolower($region), self::ANNOUNCED_ROUND_REGIONS, true)) {
            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        $name = self::noticeServerName($gameserver, $data);
        $map = self::noticeMapName($data);
        $onMap = $map === '' ? '' : ' on **'.$map.'**';
        if (in_array($data['resumed'] ?? false, [true, 1, '1'], true)) {
            $message = 'Round `'.$data['round'].'` in **'.$name.'**'.$onMap.' has resumed from a save.';
        } else {
            $role = ($this->roleId)('round_start');
            $message = ($role ? "<@&$role>, " : '').'New round `'.$data['round'].'` has started in **'.$name.'**'.$onMap.'!';
        }
        ($this->sendMessage)($channel, $message)->then(null, function (\Throwable $error): void {
            $this->logger->error('Queued round notification failed', ['exception' => $error]);
        });

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public static function noticeServerName(GameServer $gameserver, array $data): string
    {
        $name = is_string($gameserver->name ?? null) && $gameserver->name !== '' ? $gameserver->name : $gameserver->key;
        $region = $data['region_name'] ?? null;
        if (! is_string($region)) {
            return $name;
        }
        $region = trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\\p{L}\\p{N} .,'()-]+/u", ' ', $region) ?? '') ?? '');
        $region = mb_substr($region, 0, 80);
        if ($region === '' || strcasecmp($region, $name) === 0) {
            return $name;
        }

        return "{$name} ({$region})";
    }

    public static function noticeMapName(array $data): string
    {
        $map = $data['map_name'] ?? null;
        if (! is_string($map)) {
            return '';
        }
        $map = trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\\p{L}\\p{N} .,'()!:-]+/u", ' ', $map) ?? '') ?? '');

        return mb_substr($map, 0, 80);
    }

    public function handleWorldSaveWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = ($this->option)('http_key', '');
        $key = $request->getQueryParams()['key'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($key) || ! hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $data = RequestContext::decodeParamData($request);
        $event = $data['event'] ?? null;
        if (! in_array($event, ['started', 'completed', 'failed'], true)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $seconds = $data['seconds'] ?? null;
        if ($seconds !== null && ((! is_int($seconds) && ! is_float($seconds)) || $seconds < 0 || $seconds > 86400)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (! isset($gameserver->discussion) || ! $channel = $this->discord->getChannel($gameserver->discussion)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $shutdown = in_array($data['shutdown'] ?? false, [true, 1, '1'], true);
        $name = self::noticeServerName($gameserver, $data);
        $time = '['.date('H:i:s').']';
        $message = match ($event) {
            'started' => "{$time} **{$name}**: world save started".($shutdown ? ' before a restart' : '').'. The server may pause briefly.',
            'completed' => "{$time} **{$name}**: world save completed".($seconds !== null ? ' in '.round($seconds, 1).' s' : '').'.',
            'failed' => "{$time} **{$name}**: world save did not complete. Staff have been notified in game.",
        };
        ($this->sendMessage)($channel, $message)->then(null, function (\Throwable $error): void {
            $this->logger->error('Queued world save notification failed', ['exception' => $error]);
        });

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function handlePlayerNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver, ?\Civ13\World\Notices $notices = null): HttpResponse
    {
        $secret = ($this->option)('http_key', '');
        $headerKey = $request->getHeaderLine('X-Webhook-Key');
        $queryKey = $request->getQueryParams()['key'] ?? null;
        $key = $headerKey !== '' ? $headerKey : (is_string($queryKey) ? $queryKey : '');
        if (! is_string($secret) || $secret === '' || $key === '' || ! hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $method = $request->getMethod();
        if (! in_array($method, ['GET', 'POST'], true)) {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $data = $method === 'POST'
            ? (RequestContext::forRequest($request)->jsonBody(8192, 8) ?? RequestContext::decodeParamData($request))
            : RequestContext::decodeParamData($request);
        if (\Civ13\World\Notices::validate($data) === null) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        try {
            ($notices ?? ($this->noticesProvider)())->deliver($data)
                ->then(null, fn (\Throwable $e) => $this->logger->warning("Player notice not delivered: {$e->getMessage()}"));
        } catch (\Throwable $e) {
            $this->logger->warning("Player notice not delivered: {$e->getMessage()}");
        }

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function handleShutdownNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = ($this->option)('http_key', '');
        $key = $request->getQueryParams()['key'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($key) || ! hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $data = RequestContext::decodeParamData($request);
        $event = $data['event'] ?? null;
        $kind = $data['kind'] ?? null;
        $seconds = $data['seconds'] ?? 0;
        $reason = $data['reason'] ?? null;
        if (
            ! in_array($event, ['scheduled', 'cancelled'], true)
            || ! in_array($kind, ['restart', 'shutdown', 'maintenance', 'update', 'fresh', 'reboot'], true)
            || ! is_int($seconds) || $seconds < 0 || $seconds > 86400
            || ($reason !== null && (! is_string($reason) || strlen($reason) > 400 || str_contains($reason, "\0")))
        ) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (! isset($gameserver->discussion) || ! $channel = $this->discord->getChannel($gameserver->discussion)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $name = self::noticeServerName($gameserver, $data);
        $time = '['.date('H:i:s').']';
        $what = match ($kind) {
            'shutdown' => 'save and shut down',
            'maintenance' => 'save and go down for maintenance',
            'update' => 'move to an updated build',
            'reboot' => 'restart',
            default => 'save and restart',
        };
        $noun = match ($kind) {
            'shutdown', 'maintenance' => 'shutdown',
            'update' => 'update',
            default => 'restart',
        };
        if ($event === 'cancelled') {
            $message = "{$time} **{$name}**: the planned {$noun} was called off.";
        } else {
            $when = $seconds === 0 ? 'now' : 'in '.self::shutdownNoticeDuration($seconds);
            $message = "{$time} **{$name}** will {$what} {$when}.";
        }
        if (is_string($reason) && ($reason = trim(preg_replace('/[\x00-\x1F\x7F@<>`*_~|]+/u', ' ', strip_tags(html_entity_decode($reason))) ?? '')) !== '') {
            $message .= ' ('.mb_substr($reason, 0, 200).')';
        }
        ($this->sendMessage)($channel, $message, 'message.txt', true)->then(null, function (\Throwable $error): void {
            $this->logger->error('Queued shutdown notice failed', ['exception' => $error]);
        });

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public static function shutdownNoticeDuration(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);
        $rest = $seconds % 60;
        if ($minutes === 0) {
            return $rest.' second'.($rest === 1 ? '' : 's');
        }
        $text = $minutes.' minute'.($minutes === 1 ? '' : 's');

        return $rest ? $text.' '.$rest.' second'.($rest === 1 ? '' : 's') : $text;
    }
}
