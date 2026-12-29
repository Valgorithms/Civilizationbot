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

use Byond\Byond;
use Civ13\ServerDirectory\ByondStatusProbe;
use Civ13\ServerDirectory\Directory;
use Civ13\ServerDirectory\Endpoint as DirectoryEndpoint;
use Discord\Discord;
use Discord\DiscordWebAuth;
use Discord\Parts\Channel\Message;
use Discord\Parts\User\Member;
use Monolog\Logger;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\TimerInterface;
use React\Http\HttpServer;
use React\Http\Message\Response as HttpResponse;
use React\Promise\PromiseInterface;
use React\Socket\SocketServer;

class HttpServiceManager
{
    public const HTMLDIR = '/html';
    public readonly string $basedir;

    public Discord $discord;
    public Logger $logger;
    public HttpHandler $httpHandler;
    public HttpServer $webapi;
    public SocketServer $socket;
    public string $web_address;
    public int $http_port;

    protected array $dwa_sessions = [];
    protected array $dwa_timers = [];
    protected array $dwa_discord_ids = [];
    private ?Directory $launcherDirectory = null;
    private ?GameReady $gameReady = null;
    private ?VoiceLobbies $voiceLobbies = null;
    private ?Tickets $tickets = null;
    private ?SocialLobbies $socialLobbies = null;
    private ?TeamChat $teamChat = null;
    private ?\Closure $lobbySender = null;
    private bool $socialLobbiesTried = false;
    private ?TimerInterface $launcherDirectoryTimer = null;
    /** @var array<string, array{name: string, channel: string, lines: list<string>}> Chronicle lines waiting to be posted, by server and fortress. */
    private array $chronicleBuffer = [];
    /** @var array<string, int> When each server last posted an altar notice. */
    private array $altarNoticeAt = [];
    /** Runs a callback after some seconds; tests replace it. Defaults to the Discord loop. */
    public ?\Closure $defer = null;
    /** Seconds a fortress's chronicle lines are gathered before they are posted together. */
    public const CHRONICLE_GATHER_SECONDS = 60;
    /** The most chronicle lines in one post; the rest are counted. */
    public const CHRONICLE_MAX_LINES = 15;
    /** One altar notice per server in this many seconds. */
    public const ALTAR_NOTICE_SECONDS = 300;

    /** @param Civ13 $civ13 The bot instance; builds the {@see HttpHandler} and binds `discord`/`logger` by reference. */
    public function __construct(public Civ13 &$civ13)
    {
        $this->discord = &$civ13->discord;
        $this->logger = &$civ13->logger;
        $this->httpHandler = new HttpHandler($this->civ13, [], $this->civ13->options['http_whitelist'] ?? [], $this->civ13->options['http_key'] ?? '');
        $this->basedir = getcwd();
        $this->__afterConstruct();
    }

    /** Closes the listening socket, if one is open. */
    public function __destruct()
    {
        if ($this->launcherDirectoryTimer !== null) {
            $this->civ13->loop->cancelTimer($this->launcherDirectoryTimer);
        }
        if (isset($this->socket)) {
            $this->socket->close();
        }
    }

    /** Boots the web API: validates the required `webapi`/`socket`/`web_address`/`http_port` options, then binds endpoints and the listening socket. */
    protected function __afterConstruct()
    {
        if (! isset($this->civ13->options['webapi'], $this->civ13->options['socket'], $this->civ13->options['web_address'], $this->civ13->options['http_port'])) {
            $this->logger->warning('HttpServer API not set up! Missing variables in options.');
            $this->logger->warning('Missing webapi variable: '.(isset($this->civ13->options['webapi']) ? 'false' : 'true'));
            $this->logger->warning('Missing socket variable: '.(isset($this->civ13->options['socket']) ? 'false' : 'true'));
            $this->logger->warning('Missing web_address variable: '.(isset($this->civ13->options['web_address']) ? 'false' : 'true'));
            $this->logger->warning('Missing http_port variable: '.(isset($this->civ13->options['http_port']) ? 'false' : 'true'));

            return;
        }
        $this->webapi = $this->civ13->options['webapi'];
        $this->socket = $this->civ13->options['socket'];
        $this->web_address = $this->civ13->options['web_address'];
        $this->http_port = $this->civ13->options['http_port'];

        $this->__generateEndpoints();
        $fn = function () {
            $this->listenForTickets();
            //$this->logger->info('Populating HttpServer API whitelist...');
            //$this->__populateWhitelist(); // This is disabled for now because it takes >20 seconds.
            $this->webapi->listen($this->socket);
            if ($this->launcherDirectory !== null) {
                $refresh = fn () => $this->launcherDirectory->refresh()->then(null, fn (\Throwable $error) => $this->logger->warning('Launcher directory refresh failed'));
                $refresh();
                $this->launcherDirectoryTimer = $this->civ13->loop->addPeriodicTimer(Directory::REFRESH_SECONDS, $refresh);
            }
            $this->logger->info("HttpServer API is now listening on port {$this->http_port}");
            $this->logger->debug('[HTTP COMMAND LIST] '.PHP_EOL.$this->httpHandler->generateHelp());
        };
        $this->civ13->ready
            ? $fn()
            : $this->discord->once('init', fn () => $fn());
    }

    /**
     * Handles an incoming HTTP request and returns an HTTP response.
     *
     * If the Civ13 service is ready, the request is passed to the HTTP handler.
     * If the handler returns a response with a status code of 500 (Internal Server Error),
     * a warning is logged with the URI path of the request.
     *
     * If the Civ13 service is not ready, a 503 (Service Unavailable) response is returned.
     *
     * @param  ServerRequestInterface $request The incoming HTTP request.
     * @return HttpResponse           The HTTP response generated by the handler or a service unavailable response.
     */
    public function handle(ServerRequestInterface $request): HttpResponse
    {
        if ($this->civ13->ready) {
            $response = $this->httpHandler->handle($request);
            if ($response->getStatusCode() === HttpResponse::STATUS_INTERNAL_SERVER_ERROR) {
                $this->logger->warning('Internal Server Error on '.$request->getUri()->getPath());
            }

            return $response;
        }
        $this->logger->warning('Civ13 service is not ready.');

        return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/plain'], 'Service Unavailable');
    }

    /**
     * Decodes the 'data' parameter from the query parameters of the given server request.
     *
     * This method retrieves the query parameters from the provided ServerRequestInterface
     * instance, checks if the 'data' parameter exists, and attempts to decode it from a
     * URL-encoded JSON string into an associative array.
     *
     * @param ServerRequestInterface $request The server request containing query parameters.
     *
     * @return array The decoded 'data' parameter as an associative array, or an empty array
     *               if the 'data' parameter is not present or cannot be decoded.
     */
    public static function decodeParamData(ServerRequestInterface $request): array
    {
        $value = $request->getQueryParams()['data'] ?? null;
        if (!is_string($value) || strlen($value) > 65536) { return []; }
        // PSR query parsing normally decoded the URL once already. Preserve message %/plus bytes.
        $decoded = json_decode($value, true, 16);
        if (!is_array($decoded)) { $decoded = json_decode(urldecode($value), true, 16); }
        return is_array($decoded) ? $decoded : [];
    }

    /** Authenticated structured OOC identity, independent of network whitelist. */
    public function handleOocWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->handleStructuredChatWebhook($request, $gameserver, 'ooc');
    }

    /** Bounded native actor/message records for OOC, IC and emote chat. */
    public function handleStructuredChatWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind): HttpResponse
    {
        if (!in_array($kind, ['ooc', 'ic', 'me'], true)) { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        $data = self::decodeParamData($request);
        $key = $this->civ13->options['http_key'] ?? '';
        $requestKey = $request->getQueryParams()['key'] ?? null;
        if (!is_string($key) || $key === '' || !is_string($requestKey) || !hash_equals($key, $requestKey)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (!is_string($data['ckey'] ?? null) || !preg_match('/^[A-Za-z0-9_ ]{1,64}$/D', $data['ckey'])
            || !is_string($data['message'] ?? null) || $data['message'] === '' || strlen($data['message']) > 16384
            || str_contains($data['message'], "\0")) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $ckey = Civ13::sanitizeInput($data['ckey']);
        if ($ckey === '') { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        if ($gameserver->legacy_relay) { return new HttpResponse(HttpResponse::STATUS_FORBIDDEN); }
        $channel = $kind === 'ooc' ? ($gameserver->ooc ?? null) : ($gameserver->ic ?? null);
        if (!$channel || !$this->discord->getChannel($channel)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $message = strip_tags(htmlspecialchars_decode(html_entity_decode($data['message'])));
        if ($message === '') { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        if ($kind === 'me') { $message = '**__['.date('H:i:s').'] EMOTE__ '.$ckey.':** '.$message; }
        $relay = fn () => $gameserver->gameChatWebhookRelay($message, $channel, $ckey, $kind === 'ooc')
            ->then(null, fn (\Throwable $error) => $this->logger->error('Structured chat relay failed: '.$error->getMessage()));
        if ($kind === 'ooc' && ($lobbies = $this->socialLobbies()) && $lobbies->enabled($gameserver->key.':ooc')) {
            $lobbies->send($gameserver->key.':ooc', strtolower(preg_replace('/[^A-Za-z0-9]/', '', $ckey)), $message, $relay);
        } else {
            $relay();
        }
        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /**
     * Join-screen relay for the server's lobby channel. kind "chat" (default)
     * is lobby chat and needs a message; "join_screen" and "entered" are short
     * arrival notices that carry only the player's key.
     */
    public function handleLobbyWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $data = self::decodeParamData($request);
        $key = $this->civ13->options['http_key'] ?? '';
        $requestKey = $request->getQueryParams()['key'] ?? null;
        if (!is_string($key) || $key === '' || !is_string($requestKey) || !hash_equals($key, $requestKey)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $kind = $data['kind'] ?? 'chat';
        if (!is_string($kind) || !in_array($kind, ['chat', 'join_screen', 'entered'], true)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (!is_string($data['ckey'] ?? null) || !preg_match('/^[A-Za-z0-9_ ]{1,64}$/D', $data['ckey'])) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $ckey = Civ13::sanitizeInput($data['ckey']);
        if ($ckey === '') { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        if ($kind === 'chat' && (!is_string($data['message'] ?? null) || $data['message'] === ''
            || strlen($data['message']) > 16384 || str_contains($data['message'], "\0"))) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if ($gameserver->legacy_relay) { return new HttpResponse(HttpResponse::STATUS_FORBIDDEN); }
        $channel = $gameserver->lobby ?? '';
        if (!$channel || !$this->discord->getChannel($channel)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $time = '['.date('H:i:s').']';
        if ($kind === 'chat') {
            $message = strip_tags(htmlspecialchars_decode(html_entity_decode($data['message'])));
            if ($message === '') { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
            $send = fn () => $gameserver->gameChatWebhookRelay("**__{$time} LOBBY__ $ckey:** $message", $channel, $ckey, true)
                ->then(null, fn (\Throwable $error) => $this->logger->error('Lobby relay failed: '.$error->getMessage()));
            if (($lobbies = $this->socialLobbies()) && $lobbies->enabled($gameserver->key.':lobby')) {
                $lobbies->send($gameserver->key.':lobby', strtolower(preg_replace('/[^A-Za-z0-9]/', '', $ckey)), $message, $send);
            } else {
                $send();
            }

            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        } else {
            $name = self::lobbyMarkdownName($data['ckey']);
            $line = $kind === 'join_screen' ? "`{$time}` **{$name}** is on the join screen." : "`{$time}` **{$name}** entered the world.";
            $relay = $gameserver->gameChatWebhookRelay($line, $channel);
        }
        $relay->then(null, fn (\Throwable $error) => $this->logger->error('Lobby relay failed: '.$error->getMessage()));

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /** A BYOND key as literal Discord text: markdown characters escaped. */
    public static function lobbyMarkdownName(string $key): string
    {
        return preg_replace('/([\\\\_*~`|>])/', '\\\\$1', $key);
    }

    /** Existing keyed bridge only. Observations never upgrade lifecycle/Topic readiness. */
    public function handleGameReadyWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $params = $request->getQueryParams();
        $secret = $this->civ13->options['http_key'] ?? '';
        if (!is_string($secret) || $secret === '' || !is_string($params['key'] ?? null) || !hash_equals($secret, $params['key'])) {
            return new HttpResponse(403);
        }
        if ($request->getMethod() !== 'GET') { return new HttpResponse(405, ['Allow'=>'GET']); }
        $root = '/webhook/'.$gameserver->key;
        $path = $request->getUri()->getPath();
        if (!in_array($path, [$root, $root.'/game_ready'], true)
            || ($path === $root && ($params['method'] ?? null) !== 'game_ready')
            || ($path !== $root && isset($params['method']) && $params['method'] !== 'game_ready')) { return new HttpResponse(400); }
        $settings = $this->civ13->options['game_ready_events'] ?? ['enabled'=>false];
        if (!is_array($settings) || array_keys($settings) !== ['enabled'] || ($settings['enabled'] ?? null) !== true
            || ($gameserver->enabled ?? false) !== true
            || ($this->civ13->enabled_gameservers[$gameserver->key] ?? null) !== $gameserver) { return new HttpResponse(503); }
        if (!is_string($params['data'] ?? null) || strlen($params['data']) > GameReady::MAX_BYTES) { return new HttpResponse(400); }
        try {
            // No legacy second URL decode; native query parsing already decoded data once.
            GameReady::decode($params['data'], $gameserver->key);
            $this->gameReady ??= new GameReady();
            $result = $this->gameReady->receive($params['data'], $gameserver->key);
        } catch (\JsonException|\InvalidArgumentException) { return new HttpResponse(400); }
        catch (\Throwable) { return new HttpResponse(503); }
        if (!isset($result['body'])) { return new HttpResponse($result['status'], ['Cache-Control'=>'no-store']); }
        try { $this->logger->info('Game ready observation', ['server'=>$gameserver->key, 'event_id'=>$result['body']['event_id'], 'state'=>$result['body']['state']]); }
        catch (\Throwable) {} // Optional logging cannot undo a reserved observation.
        return new HttpResponse($result['status'], ['Content-Type'=>'application/json', 'Cache-Control'=>'no-store',
            'X-Civ13-Game-Ready'=>$result['ack']], json_encode($result['body'], JSON_THROW_ON_ERROR));
    }

    /** Text from a game as plain Discord words: no tags, entities, markdown or mentions. */
    public static function plainGameText(string $text, int $limit): string
    {
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);
        $text = trim(preg_replace('/\s+/u', ' ', preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '') ?? '');
        $text = mb_substr($text, 0, $limit);

        return preg_replace('/([\\\\_*~`|>#<@\[\]])/', '\\\\$1', $text) ?? '';
    }

    /**
     * Fortress Mode events from Pocket Stronghold (webhook.dm webhook_send_fortress_event): a line of a running
     * fortress's chronicle, or a fortress founded, woken or put to sleep by the lobby. Posted without pings to
     * the server's fortress_chronicle channel, else its discussion channel. A fortress's chronicle lines are
     * gathered for CHRONICLE_GATHER_SECONDS and posted as one message.
     */
    public function handleFortressEventWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getQueryParams()['key'] ?? null;
        if (!is_string($secret) || $secret === '' || !is_string($key) || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $data = self::decodeParamData($request);
        $event = $data['event'] ?? null;
        $name = $data['fortress'] ?? null;
        $id = $data['fortress_id'] ?? '';
        $text = $data['text'] ?? null;
        $date = $data['date'] ?? null;
        if (!in_array($event, ['chronicle', 'founded', 'woke', 'slept'], true)
            || !is_string($name) || $name === '' || strlen($name) > 400
            || !is_string($id) || !preg_match('/^[0-9a-f]{0,8}$/D', $id)
            || ($text !== null && (!is_string($text) || strlen($text) > 2000))
            || ($date !== null && (!is_string($date) || strlen($date) > 400))
            || ($event === 'chronicle' && (!is_string($text) || trim($text) === ''))) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $channelId = $gameserver->fortress_chronicle !== '' ? $gameserver->fortress_chronicle : ($gameserver->discussion ?? '');
        if ($channelId === '' || !$this->discord->getChannel($channelId)) {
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
        ($this->defer ?? fn (float $seconds, callable $callback) => $this->discord->getLoop()->addTimer($seconds, $callback))(
            self::CHRONICLE_GATHER_SECONDS,
            fn () => $this->flushChronicle($bucket)
        );

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /** Posts the chronicle lines gathered for one fortress as one message. */
    public function flushChronicle(string $bucket): void
    {
        if (!isset($this->chronicleBuffer[$bucket])) {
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
        $this->civ13->sendMessage($channelId, $message, prevent_mentions: true)->then(null, function (\Throwable $error): void {
            $this->logger->error('Queued fortress notice failed', ['exception' => $error]);
        });
    }

    /**
     * A dwarf waiting at a Pocket Stronghold altar (altar.dm): invites Discord to come and take it. At most one
     * notice per server every ALTAR_NOTICE_SECONDS. Other games' respawn notices are accepted and not posted.
     */
    public function handleRespawnNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver, ?int $now = null): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getQueryParams()['key'] ?? null;
        if (!is_string($secret) || $secret === '' || !is_string($key) || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($gameserver->game() !== 'ps13') {
            return new HttpResponse(HttpResponse::STATUS_OK); // Civ13 sends none; nothing to post
        }
        $now ??= time();
        if (($this->altarNoticeAt[$gameserver->key] ?? -PHP_INT_MAX) > $now - self::ALTAR_NOTICE_SECONDS) {
            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        $channelId = $gameserver->fortress_chronicle !== '' ? $gameserver->fortress_chronicle : ($gameserver->discussion ?? '');
        if ($channelId === '' || !$this->discord->getChannel($channelId)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $this->altarNoticeAt[$gameserver->key] = $now;
        $where = self::noticeServerName($gameserver, self::decodeParamData($request));
        $this->postFortressMessage($channelId, '['.date('H:i:s')."] A new dwarf is ready at an altar in **{$where}**. Join to play it.");

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /** Region ids whose round starts are announced; a notice with no region (single-world servers) always is. */
    private const ANNOUNCED_ROUND_REGIONS = ['gaia', 'battle'];

    /** Round identity is authenticated; a channel name is not a player-count source. */
    public function handleRoundStartWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getQueryParams()['key'] ?? null;
        if (!is_string($secret) || $secret === '' || !is_string($key) || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $data = self::decodeParamData($request);
        if (!is_string($data['round'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $data['round'])) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $channelId = isset($gameserver->lobby) && $gameserver->lobby !== ''
            ? $gameserver->lobby
            : ($gameserver->discussion ?? '');
        if ($channelId === '' || !$channel = $this->discord->getChannel($channelId)) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        try { $gameserver->logNewRound($data['round'], '['.date('H:i:s').']'); }
        catch (\Throwable $error) {
            $this->logger->error('Round persistence failed', ['exception' => $error]);
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        // Only the mainland (Gaia) and the TDM Battle region announce rounds; the gateway,
        // Barracks, tutorial and other regions restart too often and would spam the channel.
        $region = $data['region'] ?? null;
        if (is_string($region) && $region !== '' && !in_array(strtolower($region), self::ANNOUNCED_ROUND_REGIONS, true)) {
            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        // A round reloaded from a save keeps its identity; announce it without the ping.
        $name = self::noticeServerName($gameserver, $data);
        $map = self::noticeMapName($data);
        $onMap = $map === '' ? '' : ' on **'.$map.'**';
        if (in_array($data['resumed'] ?? false, [true, 1, '1'], true)) {
            $message = 'Round `'.$data['round'].'` in **'.$name.'**'.$onMap.' has resumed from a save.';
        } else {
            $role = $this->civ13->role_ids['round_start'] ?? null;
            $message = ($role ? "<@&$role>, " : '').'New round `'.$data['round'].'` has started in **'.$name.'**'.$onMap.'!';
        }
        $this->civ13->sendMessage($channel, $message)->then(null, function (\Throwable $error): void {
            $this->logger->error('Queued round notification failed', ['exception' => $error]);
        });
        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /**
     * The server name for round, save and shutdown notices. Every region of a group posts to
     * the same bot server, so the game sends its region's display name (Civ13 webhook_add_region)
     * and the notice says "Persistence (North America)". The name is reduced to plain words so
     * it can neither ping nor break the Markdown around it; a missing or matching name adds nothing.
     */
    public static function noticeServerName(GameServer $gameserver, array $data): string
    {
        $name = is_string($gameserver->name ?? null) && $gameserver->name !== '' ? $gameserver->name : $gameserver->key;
        $region = $data['region_name'] ?? null;
        if (!is_string($region)) return $name;
        $region = trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\\p{L}\\p{N} .,'()-]+/u", ' ', $region) ?? '') ?? '');
        $region = mb_substr($region, 0, 80);
        if ($region === '' || strcasecmp($region, $name) === 0) return $name;
        return "{$name} ({$region})";
    }

    /**
     * The map name for round notices (Civ13 webhook_add_map sends "map_name"), reduced to plain
     * words like the region name so it can neither ping nor break the Markdown. Empty when the
     * game sent none, so older game builds keep their notice unchanged.
     */
    public static function noticeMapName(array $data): string
    {
        $map = $data['map_name'] ?? null;
        if (!is_string($map)) return '';
        $map = trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\\p{L}\\p{N} .,'()!:-]+/u", ' ', $map) ?? '') ?? '');
        return mb_substr($map, 0, 80);
    }

    /**
     * World save notices from a persistent world: "started" when a save begins,
     * then "completed" (with its wall time) or "failed". Posted to the server's
     * discussion channel without pings; a save is routine, not an alert.
     */
    public function handleWorldSaveWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getQueryParams()['key'] ?? null;
        if (!is_string($secret) || $secret === '' || !is_string($key) || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $data = self::decodeParamData($request);
        $event = $data['event'] ?? null;
        if (!in_array($event, ['started', 'completed', 'failed'], true)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $seconds = $data['seconds'] ?? null;
        if ($seconds !== null && (!is_int($seconds) && !is_float($seconds) || $seconds < 0 || $seconds > 86400)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (!isset($gameserver->discussion) || !$channel = $this->discord->getChannel($gameserver->discussion)) {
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
        $this->civ13->sendMessage($channel, $message)->then(null, function (\Throwable $error): void {
            $this->logger->error('Queued world save notification failed', ['exception' => $error]);
        });
        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /**
     * Notices about one player's own character (Civ13 discord_notices.dm, PS13
     * core/modules/discord): delivered only to the verified owner in their
     * private notice thread, only for kinds they turned on with
     * `/civ notify settings`. Accepts both the legacy GET `?key=&data=` form
     * and POST JSON with `X-Webhook-Key`. Accepted at once; delivery runs on
     * the loop.
     */
    public function handlePlayerNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver, ?\Civ13\World\Notices $notices = null): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $headerKey = $request->getHeaderLine('X-Webhook-Key');
        $queryKey = $request->getQueryParams()['key'] ?? null;
        $key = $headerKey !== '' ? $headerKey : (is_string($queryKey) ? $queryKey : '');
        if (!is_string($secret) || $secret === '' || $key === '' || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $method = $request->getMethod();
        if (!in_array($method, ['GET', 'POST'], true)) {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        if ($method === 'POST') {
            $body = (string) $request->getBody();
            $data = $body !== '' && strlen($body) <= 8192 ? json_decode($body, true, 8) : null;
            if (!is_array($data)) {
                $data = self::decodeParamData($request);
            }
        } else {
            $data = self::decodeParamData($request);
        }
        if (\Civ13\World\Notices::validate($data) === null) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        try {
            ($notices ?? \Civ13\World\Notices::forBot($this->civ13))->deliver($data)
                ->then(null, fn (\Throwable $e) => $this->logger->warning("Player notice not delivered: {$e->getMessage()}"));
        } catch (\Throwable $e) {
            $this->logger->warning("Player notice not delivered: {$e->getMessage()}");
        }

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /**
     * Planned shutdown notices (Civ13 shutdown_notice.dm): "scheduled" when a restart or shutdown
     * starts counting down (seconds is the players' warning, 0 = at once), "cancelled" when an
     * admin calls it off. Posted to the server's discussion channel, like world saves; no pings.
     */
    public function handleShutdownNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getQueryParams()['key'] ?? null;
        if (!is_string($secret) || $secret === '' || !is_string($key) || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $data = self::decodeParamData($request);
        $event = $data['event'] ?? null;
        $kind = $data['kind'] ?? null;
        $seconds = $data['seconds'] ?? 0;
        $reason = $data['reason'] ?? null;
        if (!in_array($event, ['scheduled', 'cancelled'], true)
            || !in_array($kind, ['restart', 'shutdown', 'maintenance', 'update', 'fresh', 'reboot'], true)
            || !is_int($seconds) || $seconds < 0 || $seconds > 86400
            || ($reason !== null && (!is_string($reason) || strlen($reason) > 400 || str_contains($reason, "\0")))) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (!isset($gameserver->discussion) || !$channel = $this->discord->getChannel($gameserver->discussion)) {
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
        $this->civ13->sendMessage($channel, $message, prevent_mentions: true)->then(null, function (\Throwable $error): void {
            $this->logger->error('Queued shutdown notice failed', ['exception' => $error]);
        });
        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /**
     * Launcher voice (Civ13 code/modules/voice/voice_chat.dm): the game POSTs its voice roster as
     * JSON with the webhook key in X-Webhook-Key, and gets back {ids: {ckey: Discord user ID}}.
     * See {@see VoiceLobbies}.
     */
    public function handleVoiceRosterWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getHeaderLine('X-Webhook-Key');
        if (!is_string($secret) || $secret === '' || $key === '' || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $body = (string) $request->getBody();
        $data = strlen($body) <= 131072 ? json_decode($body, true, 5) : null;
        if (($members = VoiceLobbies::parseRoster($data)) === null) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (!$voice = $this->voiceLobbies()) {
            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }

        return HttpResponse::json(['ids' => (object) $voice->roster(VoiceLobbies::rosterServer($gameserver->key, $data), $members)]);
    }

    /**
     * Launcher voice: the launcher POSTs {id: sha256("civ13-voice-token:" + key)} and gets its
     * Discord access token sealed with a key only it and the game know (202 while it is minted).
     */
    public function handleVoiceToken(ServerRequestInterface $request): HttpResponse
    {
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $body = (string) $request->getBody();
        $data = strlen($body) <= 256 ? json_decode($body, true, 2) : null;
        $id = is_array($data) ? ($data['id'] ?? null) : null;
        if (!is_string($id) || preg_match('/^[0-9a-f]{64}$/D', $id) !== 1) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $sealed = $this->voiceLobbies()?->token($id);

        return $sealed === null
            ? HttpResponse::json(['v' => 1, 'ready' => false])->withStatus(HttpResponse::STATUS_ACCEPTED)
            : HttpResponse::plaintext($sealed)->withHeader('Content-Type', 'application/json');
    }

    /**
     * Admin help ticket events (Civ13 ahelp_tickets.dm): one private thread per ticket in the
     * `tickets` channel. Without that channel the route accepts and ignores events, so the
     * existing ahelp relay to the staff channel is the whole Discord side, as before.
     */
    public function handleTicketWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $supplied = $request->getQueryParams()['key'] ?? null;
        if (!is_string($secret) || $secret === '' || !is_string($supplied) || !hash_equals($secret, $supplied) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (!$event = Tickets::parse(self::decodeParamData($request))) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if ($tickets = $this->tickets()) {
            $tickets->event($gameserver->key, $event);
        }

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /** Delivers a saved deathcam/gameplay clip into a private thread in #mail, pinging the member. */
    private function handleMailClipWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        if ($gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $clip = Tickets::parseMailClip(self::decodeParamData($request));
        if ($clip === null) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $channels = $this->civ13->channel_ids ?? [];
        $mailChannel = $channels['mail'] ?? $channels['email'] ?? $channels['tickets'] ?? null;
        if (empty($mailChannel)) {
            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        $http = $this->discord->getHttpClient();
        $threadName = mb_substr("Clip #{$clip['clip_id']} ({$clip['ckey']})", 0, 100);
        $content = Tickets::formatMailClip($clip);
        $allowedMentions = $clip['ping_member']
            ? ['parse' => [], 'users' => [$clip['discord_id']]]
            : ['parse' => []];

        $http->post(
            \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_THREADS, (string) $mailChannel),
            ['name' => $threadName, 'type' => 12, 'invitable' => false, 'auto_archive_duration' => 1440]
        )->then(static function ($thread) use ($http, $clip, $content, $allowedMentions): PromiseInterface {
            $threadId = (string) $thread->id;

            return $http->put(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::THREAD_MEMBER, $threadId, $clip['discord_id'])
            )->then(null, static fn () => null)->then(
                static fn () => $http->post(
                    \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGES, $threadId),
                    ['content' => $content, 'allowed_mentions' => $allowedMentions]
                )
            );
        })->then(null, static fn () => null);

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /** The ticket service, or null while no `tickets` channel is configured. */
    private function tickets(): ?Tickets
    {
        if ($this->tickets !== null) {
            return $this->tickets;
        }
        $channels = $this->civ13->channel_ids ?? [];
        if (empty($channels['tickets'])) {
            return null;
        }
        $http = $this->discord->getHttpClient();
        $server = fn (string $key): ?GameServer => $this->civ13->enabled_gameservers[$key] ?? null;
        $none = ['parse' => []];

        return $this->tickets = new Tickets(
            openThread: static fn (string $kind, string $name): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_THREADS, ($kind === 'mhelp' && !empty($channels['mentor_tickets'])) ? $channels['mentor_tickets'] : $channels['tickets']),
                ['name' => $name, 'type' => 12, 'invitable' => false, 'auto_archive_duration' => 1440]
            )->then(static fn ($thread): string => (string) $thread->id),
            post: static fn (string $thread, string $text): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGES, $thread),
                ['content' => mb_substr($text, 0, 2000), 'allowed_mentions' => $none]
            ),
            postCard: static fn (string $thread, string $handle, string $kind, ?string $ckey = null): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGES, $thread),
                self::ticketCard($handle, $kind, $ckey)
            ),
            addMember: static fn (string $thread, string $user): PromiseInterface => $http->put(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::THREAD_MEMBER, $thread, $user)
            ),
            setClosed: static fn (string $thread, bool $closed): PromiseInterface => $http->patch(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::THREAD, $thread),
                ['archived' => $closed, 'locked' => $closed]
            ),
            discordOf: function (string $ckey): ?string {
                try {
                    $item = isset($this->civ13->verifier) ? $this->civ13->verifier->get('ss13', $ckey) : null;
                } catch (\Throwable) {
                    return null;
                }

                return is_array($item) && isset($item['discord']) ? (string) $item['discord'] : null;
            },
            toPlayer: static fn (string $key, string $ckey, string $sender, string $text): bool => (bool) $server($key)?->DirectMessage($text, $sender, $ckey),
            toStaff: static fn (string $key, string $sender, string $text): bool => (bool) $server($key)?->AdminMessage($text, $sender),
            closeInGame: static fn (string $key, string $closer, string $ckey, string $how, string $id): bool => (bool) $server($key)?->TicketClose($closer, $ckey, $how, $id),
            // A short DM to the linked player; players who block DMs from server members just miss it.
            notify: static fn (string $user, string $text): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::USER_CURRENT_CHANNELS,
                ['recipient_id' => $user]
            )->then(static fn ($dm): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGES, (string) $dm->id),
                ['content' => mb_substr($text, 0, 2000), 'allowed_mentions' => $none]
            )),
            save: fn (array $state): bool => $this->civ13->VarSave('tickets_state.json', $state),
            initialState: $this->civ13->VarLoad('tickets_state.json'),
        );
    }

    /** The ticket's first message: a Components V2 card with claim, close, and optional Player Dossier buttons. */
    public static function ticketCard(
        string $handle,
        string $kind,
        ?string $ckey = null,
        ?string $statusLine = null,
        string $state = 'open',
    ): array {
        $closed = $state !== 'open';
        $button = static function (string $action, string $label, int $style) use ($handle, $closed): array {
            $b = ['type' => 2, 'style' => $style, 'label' => $label, 'custom_id' => "ticket:{$action}:{$handle}"];
            if ($closed) {
                $b['disabled'] = true;
            }

            return $b;
        };

        $accent = match ($state) {
            'resolved' => 0x2ecc71,
            'closed' => 0x4f545c,
            'rejected' => 0xd83c3e,
            default => 0x5865f2,
        };

        $content = ($kind === 'mhelp' ? '### Mentor help' : '### Admin help')
            ."\nReplies posted here reach the player in game. Close the ticket with a button when it is done.";
        if ($statusLine !== null && trim($statusLine) !== '') {
            $content .= "\n\n".trim($statusLine);
        }

        $buttons = [
            $button('claim', 'Claim', 2),
            $button('resolved', 'Resolved', 3),
            $button('closed', 'Close', 2),
            $button('rejected', 'Reject', 4),
        ];

        if ($ckey !== null) {
            $lowerCkey = strtolower(trim($ckey));
            if ($lowerCkey !== '' && \Civ13\Command\CustomId::validValue('o_'.$lowerCkey)) {
                $buttons[] = [
                    'type' => 2,
                    'style' => 2,
                    'label' => 'Player Dossier',
                    'custom_id' => \Civ13\Command\CustomId::act(\Civ13\Command\Actions\StaffPlayer::KEY, 'o_'.$lowerCkey),
                ];
            }
        }

        return [
            'flags' => 1 << 15, // IS_COMPONENTS_V2
            'allowed_mentions' => ['parse' => []],
            'components' => [[
                'type' => 17, // Container
                'accent_color' => $accent,
                'components' => [
                    ['type' => 10, 'content' => $content],
                    ['type' => 1, 'components' => $buttons],
                ],
            ]],
        ];
    }

    /** Staff for tickets: the Admin role, or Moderate Members, Manage Threads or Administrator. */
    private function ticketStaff(?Member $member): bool
    {
        if ($member === null) {
            return false;
        }
        if (isset($this->civ13->role_ids['Admin']) && $member->roles->has($this->civ13->role_ids['Admin'])) {
            return true;
        }
        $perms = $member->getPermissions();

        return $perms !== null && ($perms->administrator || $perms->moderate_members || $perms->manage_threads);
    }

    /** Thread replies and card buttons for tickets; listeners do nothing until a ticket exists. */
    private function listenForTickets(): void
    {
        $this->discord->on('message', function (Message $message): void {
            if ($this->tickets === null || $message->author?->bot || $message->webhook_id) {
                return;
            }
            $this->tickets->fromDiscord((string) $message->channel_id, (string) $message->author->id, (string) ($message->member->nick ?? $message->author->global_name ?? $message->author->username), $this->ticketStaff($message->member), (string) $message->content);
        });
        $this->discord->on(\Discord\WebSockets\Event::INTERACTION_CREATE, function (\Discord\Parts\Interactions\Interaction $interaction): void {
            $id = $interaction->data->custom_id ?? null;
            if ($this->tickets === null || !is_string($id) || !str_starts_with($id, 'ticket:')) {
                return;
            }
            [, $action, $handle] = array_pad(explode(':', $id, 3), 3, '');
            $reply = fn (string $text) => $interaction->respondWithMessage(\Discord\Builders\MessageBuilder::new()->setContent($text), true)->then(null, fn (\Throwable $e) => $this->logger->warning('Ticket button reply failed: '.$e->getMessage()));
            if (!$this->ticketStaff($interaction->member)) {
                $reply('Only staff can use these buttons.');

                return;
            }
            $name = (string) ($interaction->member->nick ?? $interaction->user->global_name ?? $interaction->user->username);
            $result = $this->tickets->button($handle, $action, $name);
            $reply($result ?? 'This ticket is no longer tracked (the bot restarted). Close it in game.');
            if ($result !== null && ($ticket = $this->tickets->ticket($handle)) !== null && $interaction->channel_id && ($interaction->message->id ?? null)) {
                $statusLine = $action === 'claim'
                    ? "Claimed by **{$name}**"
                    : ucfirst($ticket['state'])." by **{$name}**";
                $this->discord->getHttpClient()->patch(
                    \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGE, (string) $interaction->channel_id, (string) $interaction->message->id),
                    self::ticketCard($handle, $ticket['kind'], $ticket['ckey'], $statusLine, $ticket['state'])
                )->then(null, fn (\Throwable $e) => $this->logger->debug('Ticket card update skipped: '.$e->getMessage()));
            }
        });
    }

    /**
     * Lobby chat (SocialLobbies): options['social_lobbies'] maps "<server>:ooc" or
     * "<server>:lobby" to {linked: bool}. Unset means off: every line uses the channel relay.
     */
    private function socialLobbies(): ?SocialLobbies
    {
        if ($this->socialLobbies !== null || $this->socialLobbiesTried) {
            return $this->socialLobbies;
        }
        $channels = $this->civ13->options['social_lobbies'] ?? null;
        if (!is_array($channels) || $channels === [] || !is_string($this->discord->application->id ?? null)) {
            return null;
        }
        $this->socialLobbiesTried = true;
        $clean = [];
        foreach ($channels as $channel => $settings) {
            if (is_string($channel) && preg_match('/^[a-z0-9_-]+:(ooc|lobby)$/D', $channel)) {
                $clean[$channel] = ['linked' => is_array($settings) && !empty($settings['linked'])];
            }
        }
        if ($clean === []) {
            return null;
        }
        $discord = $this->discord;
        $loop = $this->civ13->loop;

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
                if (!$gameserver = $this->civ13->enabled_gameservers[$key] ?? null) {
                    return false;
                }
                $sender = "{$author} (Discord)";
                if (!$clean[$channel]['linked'] && $discordChannel = ($kind === 'ooc' ? ($gameserver->ooc ?? null) : ($gameserver->lobby ?? null))) {
                    $gameserver->gameChatWebhookRelay("**{$sender}:** {$text}", $discordChannel, null, true)
                        ->then(null, fn (\Throwable $e) => $this->logger->warning('Lobby line relay failed: '.$e->getMessage()));
                }

                return $kind === 'ooc' ? $gameserver->OOCMessage($text, $sender) : $gameserver->LobbyMessage($text, $sender);
            },
            later: static fn (float $seconds, \Closure $fn) => $loop->addTimer($seconds, $fn),
            // Same application as TeamChat: its share comes off the top.
            limit: SocialLobbies::LIMIT - TeamChat::LIMIT,
        );
    }

    /**
     * Posts a lobby message as a player, with the provisional-account token the bot minted for
     * them (the token never leaves the bot). Resolves the new message's ID. Shared by
     * SocialLobbies and TeamChat.
     */
    private function lobbySender(): \Closure
    {
        if ($this->lobbySender !== null) {
            return $this->lobbySender;
        }
        $discord = $this->discord;
        /** @var array<string,\Discord\OAuth2\Session> $sessions */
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

    /**
     * Team OOC (TeamChat) through the team voice lobbies. Needs only the voice service: no
     * option, since team lines never reach a Discord channel and stay in game when the lobby
     * is not there.
     */
    private function teamChat(): TeamChat
    {
        return $this->teamChat ??= new TeamChat(
            voice: fn (): ?VoiceLobbies => $this->voiceLobbies(),
            sendAs: $this->lobbySender(),
            toGame: function (string $server, string $ckey, string $team, string $text): bool {
                // Only a whole server's roster has Team OOC; "<server>/<world>" rosters (one bot
                // server hosting several worlds) have no team inbox of their own.
                if (str_contains($server, '/')) {
                    return false;
                }
                $gameserver = $this->civ13->enabled_gameservers[$server] ?? null;

                return $gameserver !== null && $gameserver->TeamMessage($ckey, $team, $text);
            },
            notice: function (string $server, string $ckey, string $team, string $text): bool {
                $gameserver = str_contains($server, '/') ? null : ($this->civ13->enabled_gameservers[$server] ?? null);

                return $gameserver !== null && $gameserver->TeamNotice($ckey, $team, $text);
            },
        );
    }

    /**
     * Team OOC line from the game (Civ13 team_ooc.dm): GET ?key=&data={ckey, key, team,
     * message, region}. The game has already shown it to the team.
     */
    public function handleTeamWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $data = self::decodeParamData($request);
        $key = $this->civ13->options['http_key'] ?? '';
        $requestKey = $request->getQueryParams()['key'] ?? null;
        if (!is_string($key) || $key === '' || !is_string($requestKey) || !hash_equals($key, $requestKey) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $ckey = $data['ckey'] ?? null;
        $team = $data['team'] ?? null;
        $message = $data['message'] ?? null;
        if (!is_string($ckey) || preg_match('/^[a-z0-9]{1,30}$/D', $ckey) !== 1 || !is_string($team) || $team === '' || strlen($team) > 64
            || !is_string($message) || $message === '' || strlen($message) > 16384 || str_contains($message, "\0")) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $text = strip_tags(htmlspecialchars_decode(html_entity_decode($message)));
        $this->teamChat()->send($gameserver->key, $ckey, html_entity_decode($team), $text);

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    /**
     * Discord webhook events (Developer Portal > Webhooks > Endpoint URL). Signed with the
     * application's key; answers PING, hands LOBBY_MESSAGE_CREATE to SocialLobbies.
     */
    public function handleDiscordEventsWebhook(ServerRequestInterface $request): HttpResponse
    {
        $key = $this->discord->application->verify_key ?? null;
        $body = (string) $request->getBody();
        if ($request->getMethod() !== 'POST' || !is_string($key) || !self::validDiscordSignature($key, $request->getHeaderLine('X-Signature-Ed25519'), $request->getHeaderLine('X-Signature-Timestamp'), $body)) {
            return new HttpResponse(HttpResponse::STATUS_UNAUTHORIZED);
        }
        $data = json_decode($body, true, 32);
        if (is_array($data) && ($data['type'] ?? null) === 1) {
            // A team lobby line goes to TeamChat; any other lobby to SocialLobbies.
            if ($this->teamChat()->inbound($data['event'] ?? null) === null && ($lobbies = $this->socialLobbies())) {
                $lobbies->inbound($data['event'] ?? null);
            }
        }

        return new HttpResponse(HttpResponse::STATUS_NO_CONTENT);
    }

    /** Ed25519 check of a Discord-signed request: signature over timestamp.body. */
    public static function validDiscordSignature(string $publicKeyHex, string $signatureHex, string $timestamp, string $body): bool
    {
        // Fail closed where PHP lacks ext-sodium (some Windows builds): the route then answers 401.
        if (!function_exists('sodium_crypto_sign_verify_detached') || strlen($body) > 262144 || !ctype_xdigit($publicKeyHex) || strlen($publicKeyHex) !== 64 || !ctype_xdigit($signatureHex) || strlen($signatureHex) !== 128 || $timestamp === '') {
            return false;
        }
        try {
            return sodium_crypto_sign_verify_detached(hex2bin($signatureHex), $timestamp.$body, hex2bin($publicKeyHex));
        } catch (\SodiumException) {
            return false;
        }
    }

    /** The voice service, made on first use once the bot knows its application. */
    private function voiceLobbies(): ?VoiceLobbies
    {
        if ($this->voiceLobbies !== null) {
            return $this->voiceLobbies;
        }
        $application = $this->discord->application->id ?? null;
        if (!is_string($application) || $application === '') {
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
            // Resolves to the user IDs Discord confirmed as added or updated.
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

    /**
     * In-game verification (Civ13 code/modules/client/discord_verify.dm): the game POSTs the
     * player's ckey and the code they typed as JSON, with the webhook key in the X-Webhook-Key
     * header, so neither secret is ever part of a URL. The primary bot redeems it; a desktop bot
     * with a read-only verifier relays it, encrypted, to the primary bot. Once authenticated the
     * answer is always 200 JSON {ok, message}, which the game shows to the player.
     */
    public function handleDiscordVerifyWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getHeaderLine('X-Webhook-Key');
        if (!is_string($secret) || $secret === '' || $key === '' || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $body = (string) $request->getBody();
        $data = strlen($body) <= 1024 ? json_decode($body, true, 4) : null;
        if (!is_array($data) || !$data = self::inGameVerifyRequest($data)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if (!$this->civ13->verifier->readOnly) {
            return HttpResponse::json($this->civ13->verifier->redeemInGame($data['ckey'], $data['code']));
        }

        // The web API runs each request in a fiber (bot.php), so waiting here does not block the loop.
        return HttpResponse::json(\React\Async\await($this->relayInGameVerification($data['ckey'], $data['code'])));
    }

    /**
     * Whether a Discord user may play without a BYOND key (Civ13 agent_discord_entry.dm). Same key
     * header as discord_verify; answers 200 JSON {state, message}, or 503 when Discord can't be asked.
     * The primary bot decides directly; a desktop bot with a read-only verifier relays it, sealed,
     * to the primary bot so `/civstaff discord-play` stays managed in one place.
     */
    public function handleDiscordEntryWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getHeaderLine('X-Webhook-Key');
        if (!is_string($secret) || $secret === '' || $key === '' || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $body = (string) $request->getBody();
        if (!$data = DiscordEntry::parse(strlen($body) <= 8192 ? json_decode($body, true, 4) : null)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        try {
            return HttpResponse::json(\React\Async\await($this->discordEntryAnswer($data['discord'], $data['ask'], $data['same_device'])));
        } catch (\Throwable $e) {
            $this->logger->warning('Discord entry check failed: '.$e->getMessage());

            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
    }

    /**
     * Verification from the page inside Discord (Civ13 agent_discord_link.dm). Same key header as
     * discord_verify; {discord, ckey, check, same_device} is answered with 200 JSON {ok, message, token?}.
     * A ckey that never joined our servers is taken only from someone who may play without one, so
     * linking is no way around the checks of {@see DiscordEntry}.
     */
    public function handleDiscordLinkWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = $this->civ13->options['http_key'] ?? '';
        $key = $request->getHeaderLine('X-Webhook-Key');
        if (!is_string($secret) || $secret === '' || $key === '' || !hash_equals($secret, $key) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $body = (string) $request->getBody();
        $raw = strlen($body) <= 8192 ? json_decode($body, true, 4) : null;
        $who = DiscordEntry::parse($raw);
        if (!$who || !$data = self::pageLinkRequest($raw)) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $verifier = $this->civ13->verifier;
        $readOnly = isset($verifier->readOnly) && $verifier->readOnly;
        $vouched = $verifier->seen($data['ckey']);
        if (!$vouched) {
            try {
                $vouched = \React\Async\await($this->discordEntryAnswer($who['discord'], false, $who['same_device']))['state'] === 'yes';
            } catch (\Throwable $e) {
                $this->logger->warning('Discord entry check failed: '.$e->getMessage());
                if ($readOnly) {
                    return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                }
            }
        }

        return HttpResponse::json($readOnly
            ? \React\Async\await($this->relayVerification($data + ['vouched' => $vouched]))
            : $verifier->linkFromPage($data['ckey'], $data['discord'], $data['check'], $vouched));
    }

    /**
     * Primary bot: in-game registrations relayed by a desktop bot that shares INGAME_VERIFY_TOKEN.
     * Request and answer are sealed with it ({@see InGameVerification::seal()}), so the code is
     * never readable on the wire even over plain HTTP, and the answer is bound to its request.
     */
    public function handleInGameVerifyRelay(ServerRequestInterface $request): HttpResponse
    {
        $secret = $this->civ13->options['ingame_verify_key'] ?? '';
        if (!is_string($secret) || $secret === '' || $this->civ13->verifier->readOnly) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $opened = InGameVerification::open($secret, 'request', (string) $request->getBody());
        if ($opened === null) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($data = self::pageLinkRequest($opened['payload'])) {
            $answer = $this->civ13->verifier->linkFromPage($data['ckey'], $data['discord'], $data['check'], ($opened['payload']['vouched'] ?? null) === true);
        } elseif ($data = self::inGameVerifyRequest($opened['payload'])) {
            $answer = $this->civ13->verifier->redeemInGame($data['ckey'], $data['code']);
        } else {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }

        return HttpResponse::plaintext(InGameVerification::seal($secret, 'response', $answer, $opened['nonce']))
            ->withHeader('Content-Type', 'application/json');
    }

    public const DISCORD_ENTRY_RELAY_MAX_BYTES = 16384;

    /**
     * Primary bot: Discord-only play entry checks relayed by a desktop bot that shares INGAME_VERIFY_TOKEN.
     * Request and answer are sealed with it ({@see InGameVerification::seal()}), bound by direction and nonce.
     */
    public function handleDiscordEntryRelay(ServerRequestInterface $request): HttpResponse
    {
        $secret = $this->civ13->options['ingame_verify_key'] ?? '';
        if (!is_string($secret) || $secret === '' || (isset($this->civ13->verifier->readOnly) && $this->civ13->verifier->readOnly)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $opened = InGameVerification::open($secret, 'discord_entry_request', (string) $request->getBody(), null, null, self::DISCORD_ENTRY_RELAY_MAX_BYTES);
        if ($opened === null) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (!$data = DiscordEntry::parse($opened['payload'])) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        try {
            $answer = \React\Async\await($this->civ13->discordEntry()->answer($data['discord'], $data['ask'], $data['same_device']));
        } catch (\Throwable $e) {
            $this->logger->warning('Discord entry relay check failed: '.$e->getMessage());

            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }

        return HttpResponse::plaintext(InGameVerification::seal($secret, 'discord_entry_response', $answer, $opened['nonce']))
            ->withHeader('Content-Type', 'application/json');
    }

    public const WEB_PROFILE_MAX_BYTES = 1048576;

    /** Primary bot: stores a public profile a desktop bot sent (players' opted-in characters). */
    public function handleWebProfileRelay(ServerRequestInterface $request): HttpResponse
    {
        $secret = $this->civ13->options['ingame_verify_key'] ?? '';
        if (!is_string($secret) || $secret === '' || $this->civ13->verifier->readOnly) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $opened = InGameVerification::open($secret, 'web_profile', (string) $request->getBody(), null, null, self::WEB_PROFILE_MAX_BYTES, 8);
        if ($opened === null) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (!\Civ13\Character\WebProfiles::forBot($this->civ13)->receive($opened['payload'])) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }

        return HttpResponse::plaintext(InGameVerification::seal($secret, 'web_profile_ok', ['ok' => true], $opened['nonce']))
            ->withHeader('Content-Type', 'application/json');
    }

    /**
     * `GET /profiles/<ckey>` for the profile page on this machine. Requests that came
     * through the web server (a forwarded-for header) are refused, so only local programs read it.
     */
    public function handleWebProfileRead(ServerRequestInterface $request, bool $whitelisted): HttpResponse
    {
        if (!$whitelisted || $request->getHeaderLine('X-Forwarded-For') !== '' || $request->getHeaderLine('X-Forwarded-Host') !== '') {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $ckey = strtolower(rawurldecode(substr($request->getUri()->getPath(), strlen('/profiles/'))));
        if (!\Civ13\Character\CharacterRecords::validCkey($ckey)) {
            return HttpResponse::json(['error' => 'Not found'])->withStatus(HttpResponse::STATUS_NOT_FOUND);
        }
        $profile = \Civ13\Character\WebProfiles::forBot($this->civ13)->get($ckey);

        return $profile ? HttpResponse::json($profile) : HttpResponse::json(['error' => 'Not found'])->withStatus(HttpResponse::STATUS_NOT_FOUND);
    }

    /** Desktop bot: sends a public profile to the primary bot, sealed. Resolves on success, rejects otherwise. */
    public function relayWebProfile(array $profile): PromiseInterface
    {
        $url = InGameVerification::relayUrl($this->civ13->verifier->verify_url);
        $key = $this->civ13->options['ingame_verify_key'] ?? '';
        if ($url === null || !is_string($key) || $key === '') {
            return \React\Promise\reject(new \RuntimeException('No main bot to send website profiles to (verify_url or INGAME_VERIFY_TOKEN missing)'));
        }
        $url = substr($url, 0, -strlen('/ingame')).'/profiles';
        $body = InGameVerification::seal($key, 'web_profile', $profile);
        $nonce = InGameVerification::nonceOf($body);

        return $this->civ13->browser->withTimeout(20.0)->withRejectErrorResponse(false)->post(
            $url,
            ['Content-Type' => 'application/json'],
            $body
        )->then(function (ResponseInterface $response) use ($key, $nonce): bool {
            if ($response->getStatusCode() === 200 && InGameVerification::open($key, 'web_profile_ok', (string) $response->getBody(), $nonce) !== null) {
                return true;
            }
            throw new \RuntimeException('The main bot refused the website profile (HTTP '.$response->getStatusCode().')');
        });
    }

    /**
     * Primary bot checks Discord directly; a desktop bot with a read-only verifier relays the
     * check to the primary bot so `/civstaff discord-play` stays managed in one place.
     *
     * @param  list<string>                                         $sameDevice
     * @return PromiseInterface<array{state:string,message:string}>
     */
    private function discordEntryAnswer(string $discordId, bool $ask, array $sameDevice): PromiseInterface
    {
        if (isset($this->civ13->verifier->readOnly) && $this->civ13->verifier->readOnly) {
            return $this->relayDiscordEntry($discordId, $ask, $sameDevice);
        }

        return $this->civ13->discordEntry()->answer($discordId, $ask, $sameDevice);
    }

    /**
     * Desktop bot: forwards a Discord-only play entry check to the primary bot, sealed both ways.
     * Resolves {state, message}; rejects when unconfigured, refused or unreachable so the game gets 503.
     *
     * @param  list<string>                                         $sameDevice
     * @return PromiseInterface<array{state:string,message:string}>
     */
    public function relayDiscordEntry(string $discordId, bool $ask = false, array $sameDevice = []): PromiseInterface
    {
        $verifyUrl = isset($this->civ13->verifier->verify_url) ? $this->civ13->verifier->verify_url : '';
        $url = InGameVerification::relayUrl($verifyUrl);
        $key = $this->civ13->options['ingame_verify_key'] ?? '';
        if ($url === null || !is_string($key) || $key === '') {
            return \React\Promise\reject(new \RuntimeException('No main bot to check Discord-only play with (verify_url or INGAME_VERIFY_TOKEN missing)'));
        }
        $url = substr($url, 0, -strlen('/ingame')).'/discord_entry';
        $body = InGameVerification::seal($key, 'discord_entry_request', [
            'discord' => $discordId,
            'ask' => $ask ? 1 : 0,
            'same_device' => array_values($sameDevice),
        ]);
        $nonce = InGameVerification::nonceOf($body);

        return $this->civ13->browser->withTimeout(12.0)->withRejectErrorResponse(false)->post(
            $url,
            ['Content-Type' => 'application/json'],
            $body
        )->then(function (ResponseInterface $response) use ($key, $nonce): array {
            $opened = $response->getStatusCode() === 200
                ? InGameVerification::open($key, 'discord_entry_response', (string) $response->getBody(), $nonce)
                : null;
            $answer = $opened['payload'] ?? null;
            if (is_array($answer) && in_array($answer['state'] ?? null, ['yes', 'review', 'asked', 'no'], true) && is_string($answer['message'] ?? null)) {
                return ['state' => $answer['state'], 'message' => mb_substr($answer['message'], 0, 400)];
            }
            throw new \RuntimeException('The main Civ13 bot refused the Discord entry check (HTTP '.$response->getStatusCode().')');
        });
    }

    /** Desktop bot: forwards to the primary bot, sealed both ways. Resolves {ok, message}; never rejects. */
    public function relayInGameVerification(string $ckey, string $code): PromiseInterface
    {
        return $this->relayVerification(['ckey' => $ckey, 'code' => $code]);
    }

    /** Sends one sealed verification request to the primary bot. Resolves its {ok, message, token?}; never rejects. */
    private function relayVerification(array $payload): PromiseInterface
    {
        $url = InGameVerification::relayUrl($this->civ13->verifier->verify_url);
        $key = $this->civ13->options['ingame_verify_key'] ?? '';
        if ($url === null || !is_string($key) || $key === '') {
            return \React\Promise\resolve(['ok' => false, 'message' => 'Verifying from this server is not set up yet. Use /civ verify in Discord instead.']);
        }
        $body = InGameVerification::seal($key, 'request', $payload);
        $nonce = InGameVerification::nonceOf($body);

        return $this->civ13->browser->withTimeout(isset($payload['discord']) ? 20.0 : 10.0)->withRejectErrorResponse(false)->post(
            $url,
            ['Content-Type' => 'application/json'],
            $body
        )->then(function (ResponseInterface $response) use ($key, $nonce): array {
            $opened = $response->getStatusCode() === 200 ? InGameVerification::open($key, 'response', (string) $response->getBody(), $nonce) : null;
            $answer = $opened['payload'] ?? null;
            if (is_array($answer) && is_bool($answer['ok'] ?? null) && is_string($answer['message'] ?? null)) {
                $token = $answer['token'] ?? null;

                return ['ok' => $answer['ok'], 'message' => mb_substr($answer['message'], 0, 400)]
                    + (is_string($token) && preg_match('/^[A-Za-z0-9]{1,64}$/D', $token) === 1 ? ['token' => $token] : []);
            }
            $this->logger->warning('In-game verification relay refused', ['status' => $response->getStatusCode()]);

            return ['ok' => false, 'message' => 'The main Civ13 bot refused the request. Try again later, or use /civ verify in Discord.'];
        }, function (\Throwable $error): array {
            $this->logger->warning('In-game verification relay unreachable', ['error' => $error->getMessage()]);

            return ['ok' => false, 'message' => 'The main Civ13 bot could not be reached. Try again later, or use /civ verify in Discord.'];
        });
    }

    /** {ckey, code} from the game or a relay, or null. The game sends a BYOND ckey: lower-case letters and digits. */
    public static function inGameVerifyRequest(array $data): ?array
    {
        if (!is_string($data['ckey'] ?? null) || preg_match('/^[a-z0-9]{1,32}$/D', $data['ckey']) !== 1
            || !is_string($data['code'] ?? null) || $data['code'] === '' || strlen($data['code']) > 32) {
            return null;
        }

        return ['ckey' => $data['ckey'], 'code' => $data['code']];
    }

    /** @return array{discord:string,ckey:string,check:bool}|null a request of the page inside Discord, or null */
    public static function pageLinkRequest(mixed $data): ?array
    {
        if (!is_array($data) || !is_string($data['discord'] ?? null) || !DiscordEntry::validId($data['discord'])
            || !is_string($data['ckey'] ?? null) || preg_match('/^[a-z0-9]{1,32}$/D', $data['ckey']) !== 1) {
            return null;
        }

        return ['discord' => $data['discord'], 'ckey' => $data['ckey'], 'check' => !empty($data['check'])];
    }

    /** "2 minutes", "1 minute 30 seconds", "45 seconds". */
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

    /**
     * Whether a staff-channel line from the game should ping @Admin.
     * false: never (staff wrote it, or the game reports staff online);
     * true: ping (the game reports no staff online);
     * null: the game sent no presence fields, so guess from Discord presence.
     */
    public static function staffWebhookNeedsPing(array $data): ?bool
    {
        $truthy = static fn ($value): bool => $value === true || $value === 1 || $value === '1';
        if ($truthy($data['from_staff'] ?? null)) { return false; }
        if (($data['kind'] ?? null) === 'asay') { return false; } // Only staff can asay.
        // Games before the presence fields still mark asay lines in the text.
        if (! isset($data['kind']) && is_string($data['message'] ?? null) && preg_match('/^__\*\*\[[^\]]*\] \([^)]*\) ASAY:\*\*__/', $data['message'])) { return false; }
        if (isset($data['staff_online']) && is_numeric($data['staff_online'])) { return (int) $data['staff_online'] <= 0; }

        return null;
    }

    /** Staff messages preserve display text without inferring account authority. */
    public function handleStaffWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind = 'asay'): HttpResponse
    {
        if (!in_array($kind, ['asay', 'ahelp', 'urgent'], true)) { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        $secret = $this->civ13->options['http_key'] ?? '';
        $supplied = $request->getQueryParams()['key'] ?? null;
        if (!is_string($secret) || $secret === '' || !is_string($supplied) || !hash_equals($secret, $supplied)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (! isset($gameserver->asay)) {
            return HttpResponse::plaintext('Webhook Channel Not Defined')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
        if (! $channel = $this->discord->getChannel($channel_id = $gameserver->asay)) {
            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }

        $data = self::decodeParamData($request);
        $time = '['.date('H:i:s', time()).']';
        // Native asay's ckey currently contains key_name display text, not proven account identity.
        if (!is_string($data['message'] ?? null) || $data['message'] === '' || strlen($data['message']) > 16384 || str_contains($data['message'], "\0")) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        isset($data['message']) ? $message = strip_tags(htmlspecialchars_decode(html_entity_decode($data['message']))) : $message = '(NULL)';
        //$message = "**__{$time} ASAY__ $ckey:** $message";
        $message = ($kind === 'ahelp' ? "**__{$time} AHELP__:** " : "**__{$time}__** ").$message;
        if ($kind === 'urgent' && isset($this->civ13->role_ids['Admin'])) { $message = "<@&{$this->civ13->role_ids['Admin']}>, ".$message; }

        $gameserver->gameChatWebhookRelay($message, $channel_id, null, true, false)
            ->then(null, fn (\Throwable $error) => $this->logger->error('Staff display relay failed: '.$error->getMessage()));

        if ($kind === 'urgent') { return new HttpResponse(HttpResponse::STATUS_ACCEPTED); }

        // Staff wrote it, or the game says staff are online: never ping.
        $presence = self::staffWebhookNeedsPing($data);
        if ($presence === false) { return new HttpResponse(HttpResponse::STATUS_ACCEPTED); }

        // Notify staff based on verified online Discord members only.
        if (isset($this->civ13->role_ids['Admin']) && $guild = $this->discord->guilds->get('id', $this->civ13->civ13_guild_id)) {
            $urgent = true;
            $admin = $presence === true; // The game reported no online staff; skip the Discord guess.
            if (isset($this->civ13->verifier)) {
                if (! $admin) {
                    if ($playerlist = array_map('strtolower', $gameserver->players)) {
                        if ($admins = $guild->members->filter(function (Member $member) {
                            return $member->roles->has($this->civ13->role_ids['Admin']);
                        })) {
                            try {
                                foreach ($admins as $member) {
                                    if ($item = $this->civ13->verifier->get('discord', $member->id)) {
                                        if (in_array(strtolower((string) $item['ss13']), $playerlist, true)) {
                                            $urgent = false;
                                            break;
                                        }
                                    }
                                }
                            } catch (\Civ13\Exceptions\VerifierException $e) {
                                // Online staff cannot be proven, so notify rather than fail the
                                // already-relayed message with a 500.
                                $this->logger->warning("Staff presence lookup unavailable for {$kind}: {$e->getMessage()}");
                                $urgent = true;
                            }
                        }
                    }
                }
            }
            if ($urgent && isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                // Keep the ping in plain content: sendMessage() moves content over 2000 bytes into an embed/file, which never pings.
                $prefix = "<@&{$this->civ13->role_ids['Admin']}>, an urgent asay message has been received in the {$gameserver->name} server. Please see the relevant message in <#{$gameserver->asay}>: `";
                $excerpt = $message;
                $budget = max(0, 2000 - strlen($prefix) - 4); // closing backtick and '...'
                if (strlen($excerpt) > $budget) { // Byte cut without ext-mbstring; drop any split trailing UTF-8 sequence.
                    $excerpt = preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', substr($excerpt, 0, $budget)).'...';
                }
                $this->civ13->sendMessage($channel, $prefix.$excerpt.'`');
            }
        }

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    private ?LogWebhookBatcher $logWebhookBatcher = null;

    /** Authenticated bounded display logs; account sanctions never derive from log text. */
    public function handleLogWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind): HttpResponse
    {
        $routes = ['runtime' => ['runtime', 'RUNTIME'], 'admin' => ['adminlog', 'ADMIN LOG'], 'attack' => ['attack', 'ATTACK LOG']];
        if (!isset($routes[$kind])) { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        $secret = $this->civ13->options['http_key'] ?? '';
        $supplied = $request->getQueryParams()['key'] ?? null;
        if (!is_string($secret) || $secret === '' || !is_string($supplied) || !hash_equals($secret, $supplied)) { return new HttpResponse(HttpResponse::STATUS_FORBIDDEN); }
        if ($gameserver->legacy_relay || ($kind === 'attack' && !$gameserver->log_attacks)) { return new HttpResponse(HttpResponse::STATUS_FORBIDDEN); }
        [$property, $label] = $routes[$kind];
        $channel = $gameserver->$property ?? null;
        if (!$channel || !$this->discord->getChannel($channel)) { return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE); }
        $data = self::decodeParamData($request);
        if (!is_string($data['message'] ?? null) || $data['message'] === '' || strlen($data['message']) > 16384 || str_contains($data['message'], "\0")) { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        foreach (['ckey', 'ckey2'] as $field) {
            if (array_key_exists($field, $data) && (!is_string($data[$field]) || strlen($data[$field]) > 256 || str_contains($data[$field], "\0"))) { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        }
        $message = strip_tags(htmlspecialchars_decode(html_entity_decode($data['message'])));
        if ($message === '') { return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST); }
        $message = '**__['.date('H:i:s').'] '.$label.'__:** '.$message;
        if ($kind === 'attack' && ($first = Civ13::sanitizeInput($data['ckey'] ?? '')) !== '' && $first === Civ13::sanitizeInput($data['ckey2'] ?? '')) { $message .= ' (Self-Attack)'; }
        $deliver = function (string $payload) use ($gameserver, $channel): void {
            $gameserver->gameChatWebhookRelay($payload, $channel, null, true, false)
                ->then(null, fn (\Throwable $error) => $this->logger->error('Game display-log relay failed: '.$error->getMessage()));
        };
        if (isset($this->civ13->loop)) {
            $loop = $this->civ13->loop;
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

    /**
     * Starts a session for the given IP address.
     *
     * This method initializes a session for the specified IP address if it does not already exist.
     * It also ensures that any existing timer associated with the IP address is canceled before
     * creating a new timer. The session will automatically timeout after 30 minutes if no further
     * activity occurs.
     *
     * @param string $ip
     */
    protected function startSession(string $ip): void
    {
        if (isset($this->dwa_sessions[$ip])) {
            return;
        } // Session already exists
        $this->logger->info("Starting session for $ip");
        $this->dwa_sessions[$ip] = [];
        if (isset($this->dwa_timers[$ip]) && $this->dwa_timers[$ip] instanceof TimerInterface) {
            $this->discord->getLoop()->cancelTimer($this->dwa_timers[$ip]);
            unset($this->dwa_timers[$ip]);
        }
        $this->dwa_timers[$ip] = $this->discord->getLoop()->addTimer(30 * 60, fn () => $this->timeoutSession($ip)); // Timeout after 30 minutes
    }

    /**
     * Terminates a session for the given IP address.
     *
     * This method ensures that any active timers linked to the session are properly canceled
     * using the event loop, and both the timer and session data are cleaned up.
     *
     * @param string $ip
     */
    protected function endSession(string $ip): void
    {
        $this->logger->info("Ending session for $ip");
        if (isset($this->dwa_timers[$ip]) && $this->dwa_timers[$ip] instanceof TimerInterface) {
            $this->discord->getLoop()->cancelTimer($this->dwa_timers[$ip]);
            unset($this->dwa_timers[$ip]);
        }
        unset($this->dwa_sessions[$ip]);
    }

    /**
     * Terminates a session for the specified IP address after a timeout.
     *
     * Logs the timeout event and ends the session associated with the given IP address.
     *
     * @param string $ip
     */
    protected function timeoutSession(string $ip): void
    {
        $this->logger->info("Timeout session for $ip");
        $this->endSession($ip);
    }

    /**
     * Populates the whitelist with IP addresses of verified Ambassadors.
     *
     * This method retrieves the guild associated with the Civ13 guild ID and filters its members
     * to find those with the "Ambassador" role. For each Ambassador, it checks if they have a
     * verified item associated with them. If the verified item contains an SS13 ckey, it retrieves
     * the player's log collections and extracts their IP addresses. These IP addresses are then
     * added to the whitelist using the HTTP handler.
     */
    protected function __populateWhitelist(): void
    {
        if ($this->httpHandler && $this->civ13->civ13_guild_id && $guild = $this->discord->guilds->get('id', $this->civ13->civ13_guild_id)) { // Whitelist the IPs of all Ambassador            $members = $guild->members->filter(function ($member) {
            foreach ($guild->members->filter(fn ($member) => $member->roles->has($this->civ13->role_ids['Ambassador'])) as $member) {
                if ($item = $this->civ13->verifier->getVerifiedItem($member)) {
                    if (isset($item['ss13']) && $ckey = $item['ss13']) {
                        if ($playerlogs = $this->civ13->getCkeyLogCollections($ckey)['playerlogs']) {
                            foreach ($playerlogs as $log) {
                                if (isset($log['ip'])) {
                                    $this->httpHandler->whitelist($log['ip']);
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /** Registers the core web-API routes (channel browser, message/embed senders, admin actions), then delegates to the per-server and website route generators. */
    protected function __generateEndpoints()
    {
        $this->__generateLauncherDirectoryEndpoint();
        if ($this->civ13->calendarSync !== null && $this->civ13->calendarSync->exposesHttp()) {
            $calendar = $this->civ13->calendarSync;
            $endpoint = new \Civ13\Calendar\Endpoint($calendar->authority(), fn () => $calendar->snapshot());
            $this->httpHandler->offsetSet(\Civ13\Calendar\Endpoint::PATH,
                static fn (ServerRequestInterface $request, string $path, bool $whitelisted): HttpResponse => $endpoint->handle($request),
                false, 'exact', 'Read-only sanitized community event snapshot')
                ->setRateLimit(\Civ13\Calendar\Endpoint::PATH, 120, 60);
        }
        $this->httpHandler->offsetSet('/discord/events',
            fn (ServerRequestInterface $request, string $path, bool $whitelisted): HttpResponse => $this->handleDiscordEventsWebhook($request),
            false, 'exact', 'Discord webhook events (signed): lobby messages for game chat');
        $this->httpHandler
            ->offsetSet(
                '/get-channels',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    $doc = new \DOMDocument();
                    $html = $doc->createElement('html');
                    $body = $doc->createElement('body');

                    // Create input box
                    $input = $doc->createElement('input');
                    $input->setAttribute('type', 'text');
                    $input->setAttribute('placeholder', 'Enter message');
                    $input->setAttribute('style', 'margin-left: 10px;');
                    $input->setAttribute('id', 'message-input');
                    $body->appendChild($input);
                    
                    $h2 = $doc->createElement('h2', 'Guilds');
                    $body->appendChild($h2);
                    // CSS for .guild class
                    $guildStyle = $doc->createElement('style', '.guild { margin-bottom: 20px; }');
                    $html->appendChild($guildStyle);

                    /** @var \Discord\Parts\Guild\Guild $guild An instance of a Discord guild. */
                    foreach ($this->discord->guilds as $guild) {
                        $guildDiv = $doc->createElement('div');
                        $guildDiv->setAttribute('class', 'guild');
                        $guildName = $doc->createElement('h3');
                        $a = $doc->createElement('a', $guild->name);
                        $a->setAttribute('href', 'https://discord.com/channels/'.$guild->id);
                        $a->setAttribute('target', '_blank');
                        $guildName->appendChild($a);
                        $guildDiv->appendChild($guildName);

                        // CSS for .channel class
                        $channelStyle = $doc->createElement('style', '.channel { margin-left: 20px; }');
                        $guildDiv->appendChild($channelStyle);
                        
                        $channels = $guild->channels
                            ->filter(static fn ($channel) => $channel->isTextBased())
                            ->sort(static fn ($a, $b) => $a->position <=> $b->position);

                        foreach ($channels as $channel) {
                            $channelDiv = $doc->createElement('div');
                            $channelDiv->setAttribute('class', 'channel');

                            $channelName = $doc->createElement('div');
                            $channelSpan = $doc->createElement('span');
                            $a = $doc->createElement('a', $channel->name);
                            $a->setAttribute('href', 'https://discord.com/channels/'.$guild->id.'/'.$channel->id);
                            $a->setAttribute('target', '_blank');
                            $channelSpan->appendChild($a);
                            $channelName->appendChild($channelSpan);

                            // Create button and input box
                            $button = $doc->createElement('button', 'Send Message');
                            $button->setAttribute('onclick', "sendMessage('{$channel->id}')");
                            $button2 = $doc->createElement('button', 'Send Embed');
                            $button2->setAttribute('onclick', "sendEmbed('{$channel->id}')");
                            $channelName->appendChild($doc->createTextNode(' ')); // Add space here
                            $channelName->appendChild($button);
                            $channelName->appendChild($button2);

                            $channelDiv->appendChild($channelName);
                            $guildDiv->appendChild($channelDiv);
                        }

                        $body->appendChild($guildDiv);
                    }

                    // Create javascript function for /send-message
                    $script = $doc->createElement('script', '
                        function sendMessage(channelId) {
                            var input = document.querySelector(`#message-input`);
                            var message = input.value;
                            input.value = \'\';
                            fetch("/send-message?channel=" + encodeURIComponent(channelId) + "&message=" + encodeURIComponent(message))
                                .then(response => response.json())
                                .then(data => console.log(data))
                                .catch(error => console.error(error));
                        }
                    ');
                    $body->appendChild($script);
                    // Create javascript function for /send-embed
                    $script = $doc->createElement('script', '
                        function sendEmbed(channelId) {
                            var input = document.querySelector(`#message-input`);
                            var message = input.value;
                            input.value = \'\';
                            fetch("/send-embed?channel=" + encodeURIComponent(channelId) + "&message=" + encodeURIComponent(message))
                                .then(response => response.json())
                                .then(data => console.log(data))
                                .catch(error => console.error(error));
                        }
                    ');
                    $body->appendChild($script);
                    
                    $html->appendChild($body);
                    $doc->appendChild($html);

                    return HttpResponse::html($doc->saveHTML());
                },
                true
            )
            ->offsetSet(
                '/send-message',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    $params = $request->getQueryParams();

                    isset($params['channel']) ? $channelId = $params['channel'] : $channelId = null;
                    if (! $channelId || ! $channel = $this->discord->getChannel($channelId)) {
                        return HttpResponse::json(['error' => "Channel `$channelId` not found"]);
                    }
                    if (! $channel->isTextBased()) {
                        return HttpResponse::json(['error' => "Cannot send messages to channel `$channelId`"]);
                    }

                    isset($params['message']) ? $message = $params['message'] : $message = null;
                    if (! $message) {
                        return HttpResponse::json(['error' => 'Message not found']);
                    }

                    $channel->sendMessage($message);

                    return HttpResponse::json(['success' => true]);
                },
                true
            )
            ->offsetSet(
                '/send-embed',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    $params = $request->getQueryParams();

                    isset($params['channel']) ? $channelId = $params['channel'] : $channelId = null;
                    if (! $channel = $this->discord->getChannel($channelId)) {
                        return HttpResponse::json(['error' => "Channel `$channelId` not found"]);
                    }
                    if (! $channel->isTextBased()) {
                        return HttpResponse::json(['error' => "Cannot send messages to channel `$channelId`"]);
                    }

                    isset($params['message']) ? $content = $params['message'] : $content = '';
                    if (! $content) {
                        return HttpResponse::json(['error' => 'Message not found']);
                    }

                    $builder = Civ13::createBuilder();
                    if (isset($this->dwa_discord_ids[$request->getServerParams()['REMOTE_ADDR']]) && $user = $this->discord->users->get('id', $this->dwa_discord_ids[$request->getServerParams()['REMOTE_ADDR']])) { // This will not work if the user didn't login with oauth2 during this runtime session (i.e. the bot was restarted)
                        $builder->addEmbed(
                            $this->civ13->createEmbed()
                            ->setAuthor("{$user->username} ({$user->id})", $user->avatar)
                            ->addField('Message', $content)
                            ->setFooter($this->civ13->embed_footer)
                        );
                    } else {
                        $builder->setContent($content);
                        $this->logger->info('Either the IP was not associated with a user or no user could be found.');
                        $this->logger->info("IP: {$request->getServerParams()['REMOTE_ADDR']}");
                        if (isset($this->dwa_discord_ids[$request->getServerParams()['REMOTE_ADDR']])) {
                            $this->logger->info("Discord ID: {$this->dwa_discord_ids[$request->getServerParams()['REMOTE_ADDR']]}");
                        }
                    }
                    
                    $channel->sendMessage($builder);

                    return HttpResponse::json(['success' => true]);
                },
                true
            )
            // HttpHandler website endpoints
            ->offsetSets(
                ['/', '/index.html', '/index.php'],
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => ($whitelisted && $method = $this->httpHandler->offsetGet('/botlog', 'handlers'))
                        ? ($method($request, $endpoint, $whitelisted))
                        : (($method = $this->httpHandler->offsetGet('/home.html', 'handlers'))
                            ? ($method($request, $endpoint, $whitelisted))
                            : (new HttpResponse(HttpResponse::STATUS_FOUND, ['Location' => 'https://www.valzargaming.com/?login'])))
            )
            ->offsetSet(
                '/robots.txt',
                static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => HttpResponse::plaintext('User-agent: *'.PHP_EOL.'Disallow: /')
            )
            ->offsetSet(
                '/github',
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => new HttpResponse(HttpResponse::STATUS_MOVED_PERMANENTLY, ['Location' => $this->civ13->github])
            )
            ->offsetSet(
                $endpoint = '/.well-known/security.txt',
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => HttpResponse::plaintext(//'Contact: mailto:valithor@valzargaming.com' . PHP_EOL .
                    "Contact: {$this->civ13->github}".PHP_EOL.
                    'Acknowledgments: https://github.com/orgs/discord-php/teams/contributors'.PHP_EOL.
                    'Preferred-Languages: en'.PHP_EOL.
                    "Canonical: http://{$this->httpHandler->external_ip}:{$this->http_port}/.well-known/security.txt".PHP_EOL.
                    'Policy: http://valzargaming.com/legal'
                )
            )
                ->setRateLimit($endpoint, 1, 10) // 1 request per 10 seconds
            ->offsetSet(
                '/ping',
                static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => HttpResponse::plaintext('Hello wörld!')
            )
            ->offsetSet(
                '/favicon.ico',
                static fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => ($favicon = @file_get_contents('favicon.ico'))
                        ? new HttpResponse(HttpResponse::STATUS_OK, ['Content-Type' => 'image/x-icon', 'Cache-Control' => 'public, max-age=2592000'], $favicon)
                        : new HttpResponse(HttpResponse::STATUS_NOT_FOUND, ['Content-Type' => 'text/plain'], 'Unable to access `favicon.ico`')
            )
            // HttpHandler management endpoints
            ->offsetSet(
                '/reset',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    if (!OSFunctions::legacyShellAvailable()) {
                        return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                    }
                    OSFunctions::execInBackground('git reset --hard origin/main');
                    $message = 'Forcefully moving the HEAD back to origin/main...';
                    if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                        $this->civ13->sendMessage($channel, $message);
                    }

                    return HttpResponse::plaintext($message);
                },
                true
            )
            ->offsetSet(
                '/githubupdated',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    if (!OSFunctions::legacyShellAvailable()) {
                        return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                    }
                    $secret = (string) getenv('github_secret');
                    $body = strval($request->getBody());
                    // Prefer the SHA-256 signature GitHub sends; fall back to SHA-1.
                    $sig256 = $request->getHeaderLine('X-Hub-Signature-256');
                    $sig1 = $request->getHeaderLine('X-Hub-Signature');

                    $valid = $secret !== '' && (
                        ($sig256 !== '' && hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $sig256))
                        || ($sig1 !== '' && hash_equals('sha1='.hash_hmac('sha1', $body, $secret), $sig1))
                    );

                    if (! $valid) {
                        // Log only non-sensitive request metadata, never the raw headers.
                        $meta = json_encode([
                            'delivery' => $request->getHeaderLine('X-GitHub-Delivery'),
                            'event' => $request->getHeaderLine('X-GitHub-Event'),
                            'ua' => $request->getHeaderLine('User-Agent'),
                            'has_sig' => $sig256 !== '' || $sig1 !== '',
                            'secret_configured' => $secret !== '',
                        ]);
                        $this->logger->warning("Rejected unsigned/invalid webhook on `$endpoint`: $meta");
                        $tech_ping = isset($this->civ13->technician_id) ? "<@{$this->civ13->technician_id}>, " : '';
                        if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                            $this->civ13->sendMessage($channel, $tech_ping."Rejected unsigned/invalid webhook on `$endpoint` endpoint.");
                        }

                        return new HttpResponse(HttpResponse::STATUS_UNAUTHORIZED);
                    }
                    if (! $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                        return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                    }
                    $promise = isset($this->civ13->restart_message) && $this->civ13->restart_message instanceof Message
                        ? $this->civ13->restart_message->edit(Civ13::createBuilder()->setContent('Updating code from GitHub... (1/2)'))
                        : $this->civ13->sendMessage($channel, 'Updating code from GitHub... (1/2)');
                    $promise->then(fn (Message $message) => OSFunctions::execInBackground('git pull'));
                    $this->discord->getLoop()->addTimer(
                        5,
                        fn (): PromiseInterface => $promise
                        ->then(static fn (Message $message): PromiseInterface => $message->edit(Civ13::createBuilder()->setContent('Forcefully moving the HEAD back to origin/main... (2/2)')))
                        ->then(fn (Message $message) => $this->civ13->restart_message = $message)
                        ->then(static fn () => OSFunctions::execInBackground('git reset --hard origin/main'))
                        /*if (isset($this->civ13->timers['restart_pending']) && $this->civ13->timers['restart_pending'] instanceof TimerInterface) $this->discord->getLoop()->cancelTimer($this->civ13->timers['restart_pending']);
                        $this->civ13->timers['restart_pending'] = $this->discord->getLoop()->addTimer(300, fn() =>
                            (isset($this->civ13->restart_message) && $this->civ13->restart_message instanceof Message)
                                ? $this->civ13->restart_message->edit(Civ13::createBuilder()->setContent('Restarting...'))->then(fn() => $this->civ13->restart())
                                : $this->civ13->sendMessage($channel, 'Restarting...')->then(fn() => $this->civ13->restart())
                        );*/
                    );

                    return new HttpResponse(HttpResponse::STATUS_OK);
                }
            )
            ->offsetSet(
                '/cancelupdaterestart',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    if (!OSFunctions::legacyShellAvailable()) {
                        return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                    }
                    if (isset($this->civ13->timers['restart_pending']) && $this->civ13->timers['restart_pending'] instanceof TimerInterface) {
                        $this->discord->getLoop()->cancelTimer($this->civ13->timers['restart_pending']);
                        unset($this->civ13->timers['restart_pending']);
                        if (isset($this->civ13->restart_message) && $this->civ13->restart_message instanceof Message) {
                            $this->civ13->restart_message->edit(Civ13::createBuilder()->setContent('Restart cancelled.'));
                        }

                        return HttpResponse::plaintext('Restart cancelled.');
                    }

                    return HttpResponse::plaintext('No restart pending.');
                }
            )
            ->offsetSet(
                '/pull',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    if (!OSFunctions::legacyShellAvailable()) {
                        return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                    }
                    OSFunctions::execInBackground('git pull');
                    $message = 'Updating code from GitHub...';
                    if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                        $this->civ13->sendMessage($channel, $message);
                    }

                    return HttpResponse::plaintext($message);
                },
                true
            )
            ->offsetSet(
                '/update',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    if (!OSFunctions::legacyShellAvailable()) {
                        return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                    }
                    OSFunctions::execInBackground('composer update');
                    $message = 'Updating dependencies...';
                    if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                        $this->civ13->sendMessage($channel, $message);
                    }

                    return HttpResponse::plaintext($message);
                },
                true
            )
            ->offsetSet(
                '/restart',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    if (!OSFunctions::legacyShellAvailable()) {
                        return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                    }
                    $message = 'Manually Restarting...';
                    if (isset($this->civ13->restart_message) && $this->civ13->restart_message instanceof Message) {
                        $this->civ13->restart_message->edit(Civ13::createBuilder()->setContent('Manually Restarting...'))->then(fn () => $this->civ13->restart());

                        return HttpResponse::plaintext($message);
                    }
                    if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                        $this->civ13->sendMessage($channel, $message)->then(fn () => $this->civ13->restart());
                    }

                    return HttpResponse::plaintext($message);
                },
                true
            )
            ->offsetSet(
                '/kill',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    if (!OSFunctions::legacyShellAvailable()) {
                        return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                    }
                    $message = 'Shutting down...';
                    $this->discord->getLoop()->addTimer(3, fn () => $this->civ13->restart());

                    return HttpResponse::plaintext($message);
                },
                true
            )
            ->offsetSet(
                '/clearenv',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    if (!OSFunctions::legacyShellAvailable()) {
                        return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
                    }
                    $message = 'Clearing .env...';
                    if (file_exists($env = getcwd().'/.env')) {
                        file_put_contents($env, '');
                    }

                    return HttpResponse::plaintext($message);
                },
                true
            )
            ->offsetSet(
                '/updateadmins',
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->queueAdminListUpdate(),
                true
            )
            ->offsetSet(
                '/bancheck_centcom',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use (&$gameserver): HttpResponse {
                    $params = $request->getQueryParams();
                    if (! isset($params['ckey'])) {
                        return HttpResponse::plaintext('`ckey` must be included as a query parameter')->withStatus(HttpResponse::STATUS_BAD_REQUEST);
                    }
                    if (is_numeric($ckey = $params['ckey'])) {
                        if (! $item = $this->civ13->verifier->get('discord', $ckey)) {
                            return HttpResponse::plaintext("Unable to locate Byond username for Discord ID `$ckey`")->withStatus(HttpResponse::STATUS_BAD_REQUEST);
                        }
                        $ckey = $item['ss13'];
                    }
                    if (! $json = Byond::bansearch_centcom($ckey, false)) {
                        return HttpResponse::plaintext("Unable to locate bans for `$ckey` on CentCom")->withStatus(HttpResponse::STATUS_OK);
                    }

                    return new HttpResponse(HttpResponse::STATUS_OK, ['Content-Type' => 'application/json'], $json);
                }
            )
            // HttpHandler log endpoints
            ->offsetSets(
                ['/botlog', '/botlog2'],
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    $webpage_content = function (string $return) use ($endpoint) {
                        return '<meta name="color-scheme" content="light dark"> 
                                <div class="button-container">
                                    <button style="width:8%" onclick="sendGetRequest(\'pull\')">Pull</button>
                                    <button style="width:8%" onclick="sendGetRequest(\'reset\')">Reset</button>
                                    <button style="width:8%" onclick="sendGetRequest(\'update\')">Update</button>
                                    <button style="width:8%" onclick="sendGetRequest(\'restart\')">Restart</button>
                                    <button style="background-color: black; color:white; display:flex; justify-content:center; align-items:center; height:100%; width:68%; flex-grow: 1;" onclick="window.open(\''.$this->civ13->github.'\')">'.$this->discord->username.'</button>
                                </div>
                                <div class="alert-container"></div>
                                <div class="checkpoint">'.
                                    str_replace(
                                        '['.date('Y'),
                                        '</div><div> ['.date('Y'),
                                        str_replace([PHP_EOL, '[] []', ' [] '], '</div><div>', $return)
                                    ).
                                "</div>
                                <div class='reload-container'>
                                    <button onclick='location.reload()'>Reload</button>
                                </div>
                                <div class='loading-container'>
                                    <div class='loading-bar'></div>
                                </div>
                                <script>
                                    var mainScrollArea=document.getElementsByClassName('checkpoint')[0];
                                    var scrollTimeout;
                                    window.onload=function(){
                                        if (window.location.href==localStorage.getItem('lastUrl')){
                                            mainScrollArea.scrollTop=localStorage.getItem('scrollTop');
                                        } else {
                                            localStorage.setItem('lastUrl',window.location.href);
                                            localStorage.setItem('scrollTop',0);
                                        }
                                    };
                                    mainScrollArea.addEventListener('scroll',function(){
                                        clearTimeout(scrollTimeout);
                                        scrollTimeout=setTimeout(function(){
                                            localStorage.setItem('scrollTop',mainScrollArea.scrollTop);
                                        },100);
                                    });
                                    function sendGetRequest(endpoint) {
                                        var xhr = new XMLHttpRequest();
                                        xhr.open('GET', window.location.protocol + '//' + window.location.hostname + ':{$this->http_port}/' + endpoint, true);
                                        xhr.onload = function () {
                                            var response = xhr.responseText.replace(/(<([^>]+)>)/gi, '');
                                            var alertContainer = document.querySelector('.alert-container');
                                            var alert = document.createElement('div');
                                            alert.innerHTML = response;
                                            alertContainer.appendChild(alert);
                                            setTimeout(function() {
                                                alert.remove();
                                            }, 80000);
                                            if (endpoint === 'restart') {
                                                var loadingBar = document.querySelector('.loading-bar');
                                                var loadingContainer = document.querySelector('.loading-container');
                                                loadingContainer.style.display = 'block';
                                                var width = 0;
                                                var interval = setInterval(function() {
                                                    if (width >= 100) {
                                                        clearInterval(interval);
                                                        location.reload();
                                                    } else {
                                                        width += 1.25;
                                                        loadingBar.style.width = width + '%';
                                                    }
                                                }, 800);
                                                loadingBar.style.backgroundColor = 'white';
                                                loadingBar.style.height = '20px';
                                                loadingBar.style.position = 'fixed';
                                                loadingBar.style.top = '50%';
                                                loadingBar.style.left = '50%';
                                                loadingBar.style.transform = 'translate(-50%, -50%)';
                                                loadingBar.style.zIndex = '9999';
                                                loadingBar.style.borderRadius = '5px';
                                                loadingBar.style.boxShadow = '0 0 10px rgba(0, 0, 0, 0.5)';
                                                var backdrop = document.createElement('div');
                                                backdrop.style.position = 'fixed';
                                                backdrop.style.top = '0';
                                                backdrop.style.left = '0';
                                                backdrop.style.width = '100%';
                                                backdrop.style.height = '100%';
                                                backdrop.style.backgroundColor = 'rgba(0, 0, 0, 0.5)';
                                                backdrop.style.zIndex = '9998';
                                                document.body.appendChild(backdrop);
                                                setTimeout(function() {
                                                    clearInterval(interval);
                                                    if (!document.readyState || document.readyState === 'complete') {
                                                        location.reload();
                                                    } else {
                                                        setTimeout(function() {
                                                            location.reload();
                                                        }, 80000);
                                                    }
                                                }, 80000);
                                            }
                                        };
                                        xhr.send();
                                    }
                                    </script>
                                    <style>
                                        .button-container {
                                            position: fixed;
                                            top: 0;
                                            left: 0;
                                            right: 0;
                                            background-color: #f1f1f1;
                                            overflow: hidden;
                                        }
                                        .button-container button {
                                            float: left;
                                            display: block;
                                            color: black;
                                            text-align: center;
                                            padding: 14px 16px;
                                            text-decoration: none;
                                            font-size: 17px;
                                            border: none;
                                            cursor: pointer;
                                            color: white;
                                            background-color: black;
                                        }
                                        .button-container button:hover {
                                            background-color: #ddd;
                                        }
                                        .checkpoint {
                                            margin-top: 100px;
                                        }
                                        .alert-container {
                                            position: fixed;
                                            top: 0;
                                            right: 0;
                                            width: 300px;
                                            height: 100%;
                                            overflow-y: scroll;
                                            padding: 20px;
                                            color: black;
                                            background-color: black;
                                        }
                                        .alert-container div {
                                            margin-bottom: 10px;
                                            padding: 10px;
                                            background-color: #fff;
                                            border: 1px solid #ddd;
                                        }
                                        .reload-container {
                                            position: fixed;
                                            bottom: 0;
                                            left: 50%;
                                            transform: translateX(-50%);
                                            margin-bottom: 20px;
                                        }
                                        .reload-container button {
                                            display: block;
                                            color: black;
                                            text-align: center;
                                            padding: 14px 16px;
                                            text-decoration: none;
                                            font-size: 17px;
                                            border: none;
                                            cursor: pointer;
                                        }
                                        .reload-container button:hover {
                                            background-color: #ddd;
                                        }
                                        .loading-container {
                                            position: fixed;
                                            top: 0;
                                            left: 0;
                                            right: 0;
                                            bottom: 0;
                                            background-color: rgba(0, 0, 0, 0.5);
                                            display: none;
                                        }
                                        .loading-bar {
                                            position: absolute;
                                            top: 50%;
                                            left: 50%;
                                            transform: translate(-50%, -50%);
                                            width: 0%;
                                            height: 20px;
                                            background-color: white;
                                        }
                                        .nav-container {
                                            position: fixed;
                                            bottom: 0;
                                            right: 0;
                                            margin-bottom: 20px;
                                        }
                                        .nav-container button {
                                            display: block;
                                            color: black;
                                            text-align: center;
                                            padding: 14px 16px;
                                            text-decoration: none;
                                            font-size: 17px;
                                            border: none;
                                            cursor: pointer;
                                            color: white;
                                            background-color: black;
                                            margin-right: 10px;
                                        }
                                        .nav-container button:hover {
                                            background-color: #ddd;
                                        }
                                        .checkbox-container {
                                            display: inline-block;
                                            margin-right: 10px;
                                        }
                                        .checkbox-container input[type=checkbox] {
                                            display: none;
                                        }
                                        .checkbox-container label {
                                            display: inline-block;
                                            background-color: #ddd;
                                            padding: 5px 10px;
                                            cursor: pointer;
                                        }
                                        .checkbox-container input[type=checkbox]:checked + label {
                                            background-color: #bbb;
                                        }
                                    </style>
                                    <div class='nav-container'>"
                                        .($endpoint === '/botlog' ? "<button onclick=\"location.href='/botlog2'\">Botlog 2</button>" : "<button onclick=\"location.href='/botlog'\">Botlog 1</button>")
                                    ."</div>
                                    <div class='reload-container'>
                                        <div class='checkbox-container'>
                                            <input type='checkbox' id='auto-reload-checkbox' ".(isset($_COOKIE['auto-reload']) && $_COOKIE['auto-reload'] === 'true' ? 'checked' : '').">
                                            <label for='auto-reload-checkbox'>Auto Reload</label>
                                        </div>
                                        <button id='reload-button'>Reload</button>
                                    </div>
                                    <script>
                                        var reloadButton = document.getElementById('reload-button');
                                        var autoReloadCheckbox = document.getElementById('auto-reload-checkbox');
                                        var interval;
                
                                        reloadButton.addEventListener('click', function () {
                                            clearInterval(interval);
                                            location.reload();
                                        });
                
                                        autoReloadCheckbox.addEventListener('change', function () {
                                            if (this.checked) {
                                                interval = setInterval(function() {
                                                    location.reload();
                                                }, 15000);
                                                localStorage.setItem('auto-reload', 'true');
                                            } else {
                                                clearInterval(interval);
                                                localStorage.setItem('auto-reload', 'false');
                                            }
                                        });
                
                                        if (localStorage.getItem('auto-reload') == 'true') {
                                            autoReloadCheckbox.checked = true;
                                            interval = setInterval(function() {
                                                location.reload();
                                            }, 15000);
                                        }
                                    </script>";
                    };
                    if (! $return = @file_get_contents($fp = 'output.log')) {
                        return $this->httpHandler->__throwError("Unable to access `$fp`", HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                    }

                    return HttpResponse::html($webpage_content($return));
                },
                true
            )
            ->offsetSet(
                '/verified',
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse =>
                    (isset($this->civ13->verifier->readOnly) && $this->civ13->verifier->readOnly && !$this->civ13->verifier->hostedStatus()['available'])
                    ? HttpResponse::json(['error' => 'Hosted verification unavailable', 'source' => $this->civ13->verifier->hostedStatus()])->withStatus(503)
                    : HttpResponse::json($this->civ13->verifier->verified
                        ->filter(fn ($item) => $item['ss13'] && $item['discord'])
                        ->toArray()
                ),
                false
            )
            ->offsetSet(
                '/verified/ingame', // Desktop bots relay in-game verification here (INGAME_VERIFY_TOKEN)
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleInGameVerifyRelay($request),
                false
            )
            ->offsetSet(
                '/verified/discord_entry', // Desktop bots relay Discord-only play entry checks here (INGAME_VERIFY_TOKEN)
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleDiscordEntryRelay($request),
                false
            )
            ->offsetSet(
                '/verified/profiles', // Desktop bots send the characters players chose to show on civ13.com (sealed, INGAME_VERIFY_TOKEN)
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleWebProfileRelay($request),
                false
            )
            ->setRateLimit('/verified/profiles', 120, 60)
            ->offsetSet(
                '/profiles/', // The civ13.com profile page asks for a player's shown characters (this machine only)
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleWebProfileRead($request, $whitelisted),
                true,
                'str_starts_with'
            )
            ->offsetSet(
                '/voice/token', // Launcher voice: sealed Discord token for a voice key (VoiceLobbies)
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleVoiceToken($request),
                false
            )
            ->setRateLimit('/voice/token', 30, 60)
            ->offsetSet(
                '/ss14verified',
                fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => ($this->civ13->ss14verifier === null ? HttpResponse::json(['error' => 'SS14 verification unavailable'])->withStatus(503) : HttpResponse::json($this->civ13->ss14verifier->toArray())),
                false
            )
            ->offsetSet(
                $endpoint = '/contact',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                    $parsedBody = $request->getParsedBody();
                    $ip = $request->getServerParams()['REMOTE_ADDR'];
                    $ckey = htmlspecialchars($parsedBody['ckey'] ?? 'Anonymous');
                    $email = htmlspecialchars($parsedBody['email'] ?? 'No email provided');
                    $messageContent = htmlspecialchars($parsedBody['message'] ?? 'No message provided');
                    
                    $embed = $this->civ13->createEmbed()
                        ->addFieldValues('IP', $ip)
                        ->addFieldValues('Byond Username', $ckey)
                        ->addFieldValues('Email', $email)
                        ->addFieldValues('Message', $messageContent)
                        ->setAuthor('Anonymous', $this->discord->avatar);
                    if ($item = $this->civ13->verifier->getVerifiedItem(Civ13::sanitizeInput($ckey))) {
                        if (isset($item['discord']) && $user = $this->discord->users->get('id', $item['discord'])) {
                            $embed->setAuthor("{$user->username} ({$user->id})", $user->avatar ?? $this->discord->avatar);
                        }
                    }
                    // Do not log the submitter's email or message body — they go
                    // to the private #email channel embed above, not the logs.
                    $this->logger->info(sprintf('[CONTACT FORM] IP: %s, Byond Username: %s, message %d chars', $ip, $ckey, strlen((string) $messageContent)));
                    if (isset($this->civ13->channel_ids['email']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['email'])) {
                        $channel->sendMessage(Civ13::createBuilder()->addEmbed($embed));
                    }

                    return HttpResponse::plaintext('Form submitted successfully');
                }
            )
                ->setRateLimit($endpoint, 1, 43200) // 1 form every 12 hours

            // HttpHandler data endpoints
            /*
            ->offsetSet('/endpoint',
                function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse
                {
                    return HttpResponse::plaintext("Hello wörld!\n");
                    return HttpResponse::html("<!doctype html><html><body>Hello wörld!</body></html>");
                    return new HttpResponse(
                        HttpResponse::STATUS_OK,
                        ['Content-Type' => 'application/json'],
                        json_encode($json ?? '')
                    );
                })
            */;
        // HttpHandler whitelisting with DiscordWebAuth
        if ($dwa_client_id = getenv('dwa_client_id')) {
            if ($dwa_client_secret = getenv('dwa_client_secret')) {
                $this->httpHandler
                    ->offsetSet(
                        '/dwa',
                        function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use ($dwa_client_id, $dwa_client_secret): HttpResponse {
                            if (! isset($this->civ13->technician_id)) {
                                return new HttpResponse(HttpResponse::STATUS_INTERNAL_SERVER_ERROR, [], 'Technician ID not set in configuration.');
                            }

                            //return new HttpResponse(HttpResponse::STATUS_FORBIDDEN); // Moved to verifier server
                            $ip = $request->getServerParams()['REMOTE_ADDR'];
                            $this->startSession($ip);
                            if (isset($this->dwa_sessions[$ip]['oauth_steam_url'])) {
                                $this->logger->info("[DWA] Steam URL for `$ip`: {$this->dwa_sessions[$ip]['oauth_steam_url']}");
                            }

                            $DiscordWebAuth = new DiscordWebAuth($this->civ13, $this->dwa_sessions, $dwa_client_id, $dwa_client_secret, $this->web_address, $this->http_port, gethostbyname('www.civ13.com'), $request);

                            $params = $request->getQueryParams();
                            if (isset($params['code'], $params['state'])) {
                                // Never log the authorization code (it is an
                                // exchangeable credential).
                                $this->logger->info('[DWA] OAuth callback received; exchanging code.');

                                return $DiscordWebAuth->getToken((string) $params['state']);
                            }
                            if (isset($params['login'])) {
                                $this->logger->info('[DWA] Login requested');

                                return $DiscordWebAuth->login();
                            }
                            if (isset($params['logout'])) {
                                $this->logger->info('[DWA] Logout requested');

                                return $DiscordWebAuth->logout();
                            }
                            if (isset($params['remove']) && $DiscordWebAuth->isAuthed()) {
                                $this->logger->info('[DWA] Remove token requested');

                                return $DiscordWebAuth->removeToken();
                            }
                    
                            $tech_ping = "<@{$this->civ13->technician_id}>, ";
                            if (isset($DiscordWebAuth->user, $DiscordWebAuth->user->id) && $DiscordWebAuth->user->id == $this->civ13->technician_id) {
                                $this->dwa_discord_ids[$ip] = $DiscordWebAuth->user->id;
                                if (! $this->civ13->verifier->get('discord', $DiscordWebAuth->user->id)) {
                                    $this->logger->info("[DWA] Unauthorized Discord ID: {$DiscordWebAuth->user->id}");
                                    if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                                        $this->civ13->sendMessage($channel, $tech_ping."<@&$DiscordWebAuth->user->id> tried to log in with Discord but does not have permission to! Please check the logs.");
                                    }

                                    return new HttpResponse(HttpResponse::STATUS_UNAUTHORIZED);
                                }
                                if ($this->httpHandler->whitelist($ip) && isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                                    $this->logger->info("[DWA] Authorized Discord ID: {$DiscordWebAuth->user->id}");
                                    $this->civ13->sendMessage($channel, $tech_ping."<@{$DiscordWebAuth->user->id}> has logged in with Discord.");
                                }
                            }

                            return new HttpResponse(HttpResponse::STATUS_FOUND, ['Location' => "http://{$this->httpHandler->external_ip}:{$this->http_port}/botlog"]);
                        }
                    );
            }
        }
        // HttpHandler redirect endpoints
        if ($this->civ13->github) {
            $this->httpHandler
                ->offsetSet(
                    '/github',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => new HttpResponse(HttpResponse::STATUS_FOUND, ['Location' => $this->civ13->github])
                );
        }

        if ($this->civ13->discord_invite) {
            $this->httpHandler
                ->offsetSet(
                    '/discord',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => new HttpResponse(HttpResponse::STATUS_FOUND, ['Location' => $this->civ13->discord_invite])
                );
        }

        $this->__generateServerEndpoints();
        $this->__generateWebsiteEndpoints();
    }

    /** Registers per-game-server web-API routes (`/{key}/bans`, etc.) for every enabled game server. */
    protected function __generateServerEndpoints()
    {
        foreach ($this->civ13->enabled_gameservers as &$gameserver) {
            // General usage server endpoints
            $server_endpoint = '/'.$gameserver->key;
            $this->httpHandler
                ->offsetSet(
                    $server_endpoint.'/bans',
                    function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use (&$gameserver): HttpResponse {
                        if (! file_exists($bans = $gameserver->basedir.Civ13::bans)) {
                            return HttpResponse::plaintext("Unable to access `$bans`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        if (! $content = @file_get_contents($bans)) {
                            return HttpResponse::plaintext("Unable to read `$bans`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        // Current format: type;job;uid;reason;admin;date;timestamp;expires;ckey;cid;ip|||
                        $rows = explode('|||', trim($content));
                        $json = [];
                        $id = 0;
                        foreach ($rows as $data) {
                            if (! $ban = explode(';', $data)) {
                                continue;
                            }
                            if (! isset($ban[10])) {
                                continue;
                            } // Must be missing some data
                            /*$old_json[] = [
                                'type' => $ban[0],
                                'job' => $ban[1],
                                'uid' => $ban[2],
                                'reason' => $ban[3],
                                'admin' => $ban[4],
                                'date' => $ban[5],
                                'timestamp' => $ban[6],
                                'expires' => $ban[7],
                                'ckey' => $ban[8],
                                'cid' => $ban[9],
                                'ip' => $ban[10]
                            ];
                            */
                            
                            $ban_type = str_replace(PHP_EOL, '', $ban[0]);

                            $date = str_replace('.', ':', $ban[5]);
                            $dateTime = new \DateTime($date);
                            $banned_on_timestamp = $dateTime->getTimestamp();
                            $banned_on = date('c', $banned_on_timestamp);

                            $d = explode(' ', $ban[7]);
                            $dur['int'] = intval($d[2]);
                            $dur['unit'] = $d[3];
                            $expires_in = strtotime('+'.$dur['int'].' '.$dur['unit'], $banned_on_timestamp);
                            $expires_date = date('c', $expires_in);

                            $json[] = [
                                'id' => $id,
                                'banType' => $ban_type,
                                'ckey' => $ban[8],
                                'bannedOn' => $banned_on,
                                'bannedBy' => $ban[4],
                                'reason' => $ban[3],
                                'expires' => $expires_date,
                                'unbannedBy' => null,
                                'jobBans' => null,
                            ];
                            $id++;
                        }
                        $response = new HttpResponse(HttpResponse::STATUS_OK, ['Content-Type' => 'application/json'], json_encode($json ?? ''));
                        $response = $response->withHeader('Cache-Control', 'public, max-age=3600');

                        return $response;
                    }
                )

                ->offsetSet(
                    $server_endpoint.'/playerlogs',
                    function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use (&$gameserver): HttpResponse {
                        if (! file_exists($playerlogs = $gameserver->basedir.Civ13::playerlogs)) {
                            return HttpResponse::plaintext("Unable to access `$playerlogs`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        if (! $return = @file_get_contents($playerlogs)) {
                            return HttpResponse::plaintext("Unable to read `$playerlogs`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }

                        return HttpResponse::plaintext($return);
                    },
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/ooclogs',
                    function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use (&$gameserver): HttpResponse {
                        if (! file_exists($ooclogs = $gameserver->basedir.Civ13::ooc_path)) {
                            return HttpResponse::plaintext("Unable to access `$ooclogs`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        if (! $return = @file_get_contents($ooclogs)) {
                            return HttpResponse::plaintext("Unable to read `$ooclogs`")->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }

                        return HttpResponse::plaintext($return);
                    },
                    true
                );
            // Webhooks received from the game server
            $server_endpoint = '/webhook/'.$gameserver->key; // If no parameters are passed to a server_endpoint, try to find it using the query parameters
            $this->httpHandler
                ->offsetSet(
                    $server_endpoint,
                    function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
                        $params = $request->getQueryParams();
                        //if ($params['method']) $this->logger->info("[METHOD] `{$params['method']}`");
                        if ($method = $this->httpHandler->offsetGet($endpoint.'/'.($params['method'] ?? ''), 'handlers')) {
                            return $method($request, $endpoint, $whitelisted);
                        }

                        return HttpResponse::plaintext("Method not found for `{$endpoint}/".($params['method'] ?? '').'`')->withStatus(HttpResponse::STATUS_NOT_FOUND);
                    },
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/ahelpmessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleStaffWebhook($request, $gameserver, 'ahelp'),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/asaymessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleStaffWebhook($request, $gameserver, 'asay'),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/urgentasaymessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleStaffWebhook($request, $gameserver, 'urgent'),
                    true
                )

                ->offsetSet(
                    $server_endpoint.'/lobbymessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleLobbyWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/teammessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleTeamWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/oocmessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleOocWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/icmessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleStructuredChatWebhook($request, $gameserver, 'ic'),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/memessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleStructuredChatWebhook($request, $gameserver, 'me'),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/garbage',
                    function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use (&$gameserver): HttpResponse {
                        if ($gameserver->legacy_relay) {
                            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
                        }
                        if (! isset($gameserver->adminlog)) {
                            return HttpResponse::plaintext('Webhook Channel Not Defined')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        if (! $this->discord->getChannel($channel_id = $gameserver->adminlog)) {
                            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }

                        $data = self::decodeParamData($request);
                        $time = '['.date('H:i:s', time()).']';
                        isset($data['ckey']) ? $ckey = Civ13::sanitizeInput($data['ckey']) : $ckey = '(NULL)';
                        isset($data['message']) ? $message = strip_tags(htmlspecialchars_decode(html_entity_decode($data['message']))) : $message = '(NULL)';
                        $message = "**__{$time} GARBAGE__ $ckey:** $message";

                        $gameserver->gameChatWebhookRelay($message, $channel_id, $ckey);

                        return new HttpResponse(HttpResponse::STATUS_OK);
                    },
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/game_ready',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleGameReadyWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/round_start',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleRoundStartWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/world_save',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleWorldSaveWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/player_notice',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handlePlayerNoticeWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/shutdown_notice',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleShutdownNoticeWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/discord_verify',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleDiscordVerifyWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/discord_entry',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleDiscordEntryWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/discord_link',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleDiscordLinkWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/ticket',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleTicketWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/mail_clip',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleMailClipWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/voice_roster',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleVoiceRosterWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/respawn_notice',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleRespawnNoticeWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/fortress_event',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleFortressEventWebhook($request, $gameserver),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/login',
                    function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use (&$gameserver): HttpResponse {
                        if ($gameserver->legacy_relay) {
                            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
                        }
                        if (! isset($gameserver->transit)) {
                            return HttpResponse::plaintext('Webhook Channel Not Defined')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        if (! $this->discord->getChannel($channel_id = $gameserver->transit)) {
                            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        $parole_notif_channel = isset($this->civ13->channel_ids['parole_notif'])
                            ? $this->discord->getChannel($this->civ13->channel_ids['parole_notif']) : null;

                        $data = self::decodeParamData($request);
                        if (!is_string($data['ckey'] ?? null) || !preg_match('/^[A-Za-z0-9_ ]{1,64}$/D', $data['ckey'])
                            || ($ckey = Civ13::sanitizeInput($data['ckey'])) === '') {
                            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
                        }
                        foreach (['ip', 'cid'] as $field) {
                            if (array_key_exists($field, $data) && (!is_string($data[$field]) || strlen($data[$field]) > 128 || str_contains($data[$field], "\0"))) {
                                return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
                            }
                        }
                        if ($gameserver = $this->civ13->enabled_gameservers[$gameserver->key]) {
                            if (!in_array($ckey, $gameserver->players, true)) {
                                $gameserver->players[] = $ckey;
                            }
                        }

                        $time = '['.date('H:i:s', time()).']';
                        $message = "$ckey connected to the server";
                        if (isset($data, $data['ip'])) {
                            $message .= " with IP of {$data['ip']}";
                        }
                        if (isset($data, $data['cid'])) {
                            $message .= " and CID of {$data['cid']}";
                        }
                        $message .= '.';
                        $gameserver->logPlayerLogin($ckey, $time, $data['ip'] ?? '', $data['cid'] ?? '')->then(null, fn (\Throwable $error) => $this->logger->error('Player login persistence failed', ['exception' => $error]));

                        if ($parole_notif_channel && isset($this->civ13->paroled[$ckey])) {
                            $message2 = '';
                            if (isset($this->civ13->role_ids['Parolemin'])) {
                                $message2 .= "<@&{$this->civ13->role_ids['Parolemin']}>, ";
                            }
                            $message2 .= "`$ckey` has logged into `{$gameserver->name}`";
                            $this->civ13->sendMessage($parole_notif_channel, $message2);
                        }

                        $gameserver->gameChatWebhookRelay($message, $channel_id, $ckey, true, false);
                        if ($ckey && $ckey !== '(NULL)') {
                            // The login is already recorded and relayed; a failed check must not turn it into a 500.
                            try { $this->civ13->moderator->scrutinizeCkey($ckey); }
                            catch (\Throwable $e) { $this->logger->warning("Login scrutiny for `$ckey` failed: {$e->getMessage()}"); }
                            try { $gameserver->panicCheck($ckey); }
                            catch (\Throwable $e) { $this->logger->warning("Panic bunker check for `$ckey` failed: {$e->getMessage()}"); }
                        }

                        return new HttpResponse(HttpResponse::STATUS_OK);
                    },
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/logout',
                    function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use (&$gameserver): HttpResponse {
                        if ($gameserver->legacy_relay) {
                            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
                        }
                        if (! isset($gameserver->transit)) {
                            return HttpResponse::plaintext('Webhook Channel Not Defined')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        if (! $this->discord->getChannel($channel_id = $gameserver->transit)) {
                            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                        }
                        $parole_notif_channel = isset($this->civ13->channel_ids['parole_notif'])
                            ? $this->discord->getChannel($this->civ13->channel_ids['parole_notif']) : null;

                        $data = self::decodeParamData($request);
                        if (!is_string($data['ckey'] ?? null) || !preg_match('/^[A-Za-z0-9_ ]{1,64}$/D', $data['ckey'])
                            || ($ckey = Civ13::sanitizeInput($data['ckey'])) === '') {
                            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
                        }
                        foreach (['ip', 'cid'] as $field) {
                            if (array_key_exists($field, $data) && (!is_string($data[$field]) || strlen($data[$field]) > 128 || str_contains($data[$field], "\0"))) {
                                return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
                            }
                        }
                        $time = '['.date('H:i:s', time()).']';
                        $message = "$ckey disconnected from the server.";
                        $gameserver->logPlayerLogout($ckey, $time)->then(null, fn (\Throwable $error) => $this->logger->error('Player logout persistence failed', ['exception' => $error]));

                        $gameserver->gameChatWebhookRelay($message, $channel_id, $ckey, true, false);
                        if ($parole_notif_channel && isset($this->civ13->paroled[$ckey])) {
                            $message2 = '';
                            if (isset($this->civ13->role_ids['Parolemin'])) {
                                $message2 .= "<@&{$this->civ13->role_ids['Parolemin']}>, ";
                            }
                            $message2 .= "`$ckey` has log out of `{$gameserver->name}`";
                            $this->civ13->sendMessage($parole_notif_channel, $message2);
                        }

                        return new HttpResponse(HttpResponse::STATUS_OK);
                    },
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/runtimemessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleLogWebhook($request, $gameserver, 'runtime'),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/alogmessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleLogWebhook($request, $gameserver, 'admin'),
                    true
                )
                ->offsetSet(
                    $server_endpoint.'/attacklogmessage',
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleLogWebhook($request, $gameserver, 'attack'),
                    true
                )
                ->offsetSets(
                    [$server_endpoint.'/roundstatus', $server_endpoint.'/status_update'],
                    fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => new HttpResponse(HttpResponse::STATUS_OK),
                    true
                )
                /*
                ->offsetSet($server_endpoint.'/', (function (ServerRequestInterface $request, string $endpoint, bool $whitelisted) use ($key, $server): HttpResponse
                {
                    return new HttpResponse(HttpResponse::STATUS_OK);
                }), true);
                */;
        }
    }

    /** The synchronous HTTP router acknowledges queueing; failures remain observable. */
    private function queueAdminListUpdate(): HttpResponse
    {
        $completed = false;
        $failed = false;
        try {
            $this->civ13->adminlistUpdate()->then(
                static function () use (&$completed): void { $completed = true; },
                function (\Throwable $error) use (&$failed): void {
                    $failed = true;
                    $this->logger->error('Admin list refresh failed; some destinations may already have changed: '.$error->getMessage());
                }
            );
        } catch (\Throwable $error) {
            $this->logger->error('Admin list refresh could not be queued: '.$error->getMessage());
            return HttpResponse::plaintext('Unable to queue admin list refresh')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        if ($failed) {
            return HttpResponse::plaintext('Admin list refresh failed; some destinations may already have changed.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        if ($completed) {
            return HttpResponse::plaintext('Admin lists updated.')->withStatus(HttpResponse::STATUS_OK);
        }
        return HttpResponse::plaintext('Admin list refresh queued; completion has not been observed.')->withStatus(HttpResponse::STATUS_ACCEPTED);
    }

    /** Opt-in public status only. No endpoint input can select a probe address or port. */
    private function __generateLauncherDirectoryEndpoint(): void
    {
        $providers = $this->civ13->options['launcher_directory'] ?? [];
        $statusTargets = $this->civ13->options['launcher_directory_status_targets'] ?? [];
        if (!$providers && !$statusTargets) {
            return;
        }
        try {
            $this->launcherDirectory = new Directory(
                $providers,
                $this->civ13->enabled_gameservers,
                ByondStatusProbe::create($this->civ13->loop),
                statusTargets: $statusTargets
            );
        } catch (\InvalidArgumentException $error) {
            $this->logger->warning('Launcher directory disabled: '.$error->getMessage());
            return;
        }
        $endpoint = new DirectoryEndpoint($this->launcherDirectory);
        $this->httpHandler->offsetSet(
            Directory::PATH,
            static fn (ServerRequestInterface $request, string $path, bool $whitelisted): HttpResponse => $endpoint->handle($request),
            false,
            'exact',
            'Read-only, online-only launcher server directory'
        )->setRateLimit(Directory::PATH, 600, 60);
    }

    /** Serves every `*.html` file under the `/html` directory as its own web-API route, creating the directory if missing. */
    protected function __generateWebsiteEndpoints()
    {
        if (! is_dir($dirPath = $this->basedir.self::HTMLDIR) && ! mkdir($dirPath, 0664, true)) {
            return $this->logger->error('Failed to create `/html` directory');
        }
        $files = [];
        foreach (new \DirectoryIterator($dirPath) as $file) {
            if ($file->isDot() || ! $file->isFile() || $file->getExtension() !== 'html') {
                continue;
            }
            $files[] = substr($file->getPathname(), strlen($dirPath));
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'. /*<?xml-stylesheet type="text/xsl" href="sitemap.xsl"?> .*/ '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($files as &$file) {
            if (! $fileContent = @file_get_contents(substr(self::HTMLDIR, 1).$file)) {
                $this->logger->error("Failed to read file: `$file`");
                unset($file);
                continue;
            }
            $this->httpHandler->offsetSet($file, fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted) => HttpResponse::html($fileContent));
            $xml .= "<url><loc>$file</loc></url>";
            $this->logger->info("[HTTP FILE ENDPOINT] `$file`");
        }
        $xml .= '</urlset>';
        $this->httpHandler->offsetSet($endpoint = '/sitemap.xml', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted) => HttpResponse::xml($xml))->setRateLimit($endpoint, 1, 10);

        $sitemalxsl = (function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse {
            $xml = '<?xml version="1.0" encoding="UTF-8"?>
                <xsl:stylesheet version="1.0" xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
                <xsl:output method="html" indent="yes"/>

                <xsl:template match="/">
                    <html>
                    <head>
                    <title>Sitemap</title>
                    <meta http-equiv="Cache-Control" content="max-age=31536000, public"/>
                    <style>
                        body { font-family: Arial, sans-serif; }
                        table { width: 100%; border-collapse: collapse; }
                        th, td { border: 1px solid #ccc; padding: 8px; text-align: left; }
                        th { background-color: #f2f2f2; }
                    </style>
                    </head>
                    <body>
                    <h1>Sitemap</h1>
                    <table>
                        <tr>
                        <th>URL</th>
                        </tr>
                        <xsl:for-each select="urlset/url">
                        <tr>
                            <td><a href="{loc}"><xsl:value-of select="loc"/></a></td>
                        </tr>
                        </xsl:for-each>
                    </table>
                    </body>
                    </html>
                </xsl:template>
                </xsl:stylesheet>';

            return HttpResponse::xml($xml);
        });
        //->offsetSet('/sitemap.xsl', $sitemalxsl);
        //$this->httpHandler->setRateLimit('/sitemap.xsl', 1, 10); // 1 request per 10 seconds
    }

    /**
     * Magic method to dynamically call methods on the HttpHandler object.
     *
     * @param  string                  $name      The name of the method being called.
     * @param  array                   $arguments The arguments passed to the method.
     * @return mixed                   The result of the method call.
     * @throws \BadMethodCallException If the method does not exist.
     */
    public function __call(string $name, array $arguments)
    { // Forward calls to the HttpHandler object (offsetSet, setRateLimit, etc.)
        if (method_exists($this->httpHandler, $name)) {
            return call_user_func_array([$this->httpHandler, $name], $arguments);
        }
        throw new \BadMethodCallException("Method {$name} does not exist.");
    }
}
