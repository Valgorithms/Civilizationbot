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

use Civ13\Http\AdminRouteController;
use Civ13\Http\HttpControllerFactory;
use Civ13\Http\RequestContext;
use Civ13\Http\SiteRouteController;
use Civ13\Http\Webhook\ChatWebhookController;
use Civ13\Http\Webhook\NoticeWebhookController;
use Civ13\Http\Webhook\StaffLogWebhookController;
use Civ13\Http\Webhook\TicketWebhookController;
use Civ13\Http\Webhook\VerificationWebhookController;
use Civ13\Http\Webhook\VoiceWebhookController;
use Civ13\ServerDirectory\Directory;
use Discord\Discord;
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
    public const string HTMLDIR = '/html';
    public const int CHRONICLE_GATHER_SECONDS = NoticeWebhookController::CHRONICLE_GATHER_SECONDS;
    public const int CHRONICLE_MAX_LINES = NoticeWebhookController::CHRONICLE_MAX_LINES;
    public const int ALTAR_NOTICE_SECONDS = NoticeWebhookController::ALTAR_NOTICE_SECONDS;
    public const int DISCORD_ENTRY_RELAY_MAX_BYTES = VerificationWebhookController::DISCORD_ENTRY_RELAY_MAX_BYTES;
    public const int WEB_PROFILE_MAX_BYTES = VerificationWebhookController::WEB_PROFILE_MAX_BYTES;

    public readonly string $basedir;
    public Discord $discord;
    public Logger $logger;
    public HttpHandler $httpHandler;
    public HttpServer $webapi;
    public SocketServer $socket;
    public string $web_address;
    public int $http_port;
    /** Runs a callback after some seconds; tests replace it. Defaults to the Discord loop. */
    public ?\Closure $defer = null;

    private ?Directory $launcherDirectory = null;
    private ?TimerInterface $launcherDirectoryTimer = null;
    private ?GameReady $gameReady = null;
    private ?HttpControllerFactory $controllers = null;

    public function __construct(public Civ13 $civ13)
    {
        $this->discord = $civ13->discord;
        $this->logger = $civ13->logger;
        $this->httpHandler = new HttpHandler($this->civ13, [], $this->civ13->options['http_whitelist'] ?? [], $this->civ13->options['http_key'] ?? '');
        $this->basedir = (string) getcwd();
        $this->__afterConstruct();
    }

    public function __destruct()
    {
        if ($this->launcherDirectoryTimer !== null) {
            $this->civ13->loop->cancelTimer($this->launcherDirectoryTimer);
        }
        if (isset($this->socket)) {
            $this->socket->close();
        }
    }

    protected function __afterConstruct(): void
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
        $fn = function (): void {
            $this->ticketController()->listenForTickets();
            $this->webapi->listen($this->socket);
            $this->httpHandler->discoverExternalIpAsync($this->civ13->browser ?? null);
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
            : $this->discord->once('init', static fn () => $fn());
    }

    public function handle(ServerRequestInterface $request): HttpResponse
    {
        if (! $this->civ13->ready) {
            $this->logger->warning('Civ13 service is not ready.');

            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/plain'], 'Service Unavailable');
        }
        $response = $this->httpHandler->handle($request);
        if ($response->getStatusCode() === HttpResponse::STATUS_INTERNAL_SERVER_ERROR) {
            $this->logger->warning('Internal Server Error on '.$request->getUri()->getPath());
        }

        return $response;
    }

    /**
     * @return ResponseInterface|PromiseInterface<ResponseInterface>
     */
    public function handleAsync(ServerRequestInterface $request): ResponseInterface|PromiseInterface
    {
        if (! $this->civ13->ready) {
            $this->logger->warning('Civ13 service is not ready.');

            return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/plain'], 'Service Unavailable');
        }

        $result = $this->httpHandler->handleAsync($request);
        if ($result instanceof PromiseInterface) {
            return $result->then(function (ResponseInterface $response) use ($request): ResponseInterface {
                if ($response->getStatusCode() === HttpResponse::STATUS_INTERNAL_SERVER_ERROR) {
                    $this->logger->warning('Internal Server Error on '.$request->getUri()->getPath());
                }

                return $response;
            });
        }

        if ($result->getStatusCode() === HttpResponse::STATUS_INTERNAL_SERVER_ERROR) {
            $this->logger->warning('Internal Server Error on '.$request->getUri()->getPath());
        }

        return $result;
    }

    public static function decodeParamData(ServerRequestInterface $request): array
    {
        return RequestContext::decodeParamData($request);
    }

    public function handleOocWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->chatController()->handleOocWebhook($request, $gameserver);
    }

    public function handleStructuredChatWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind): HttpResponse
    {
        return $this->chatController()->handleStructuredChatWebhook($request, $gameserver, $kind);
    }

    public function handleLobbyWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->chatController()->handleLobbyWebhook($request, $gameserver);
    }

    public static function lobbyMarkdownName(string $key): string
    {
        return ChatWebhookController::lobbyMarkdownName($key);
    }

    public function handleGameReadyWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->noticeController()->handleGameReadyWebhook($request, $gameserver, $this->gameReady);
    }

    public static function plainGameText(string $text, int $limit): string
    {
        return NoticeWebhookController::plainGameText($text, $limit);
    }

    public function handleFortressEventWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->noticeController()->handleFortressEventWebhook($request, $gameserver);
    }

    public function flushChronicle(string $bucket): void
    {
        $this->noticeController()->flushChronicle($bucket);
    }

    public function handleRespawnNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver, ?int $now = null): HttpResponse
    {
        return $this->noticeController()->handleRespawnNoticeWebhook($request, $gameserver, $now);
    }

    public function handleRoundStartWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->noticeController()->handleRoundStartWebhook($request, $gameserver);
    }

    public static function noticeServerName(GameServer $gameserver, array $data): string
    {
        return NoticeWebhookController::noticeServerName($gameserver, $data);
    }

    public static function noticeMapName(array $data): string
    {
        return NoticeWebhookController::noticeMapName($data);
    }

    public function handleWorldSaveWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->noticeController()->handleWorldSaveWebhook($request, $gameserver);
    }

    public function handlePlayerNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver, ?\Civ13\World\Notices $notices = null): HttpResponse
    {
        return $this->noticeController()->handlePlayerNoticeWebhook($request, $gameserver, $notices);
    }

    public function handleShutdownNoticeWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->noticeController()->handleShutdownNoticeWebhook($request, $gameserver);
    }

    public function handleVoiceRosterWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->voiceController()->handleVoiceRosterWebhook($request, $gameserver);
    }

    public function handleVoiceToken(ServerRequestInterface $request): HttpResponse
    {
        return $this->voiceController()->handleVoiceToken($request);
    }

    public function handleTicketWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->ticketController()->handleTicketWebhook($request, $gameserver);
    }

    public static function ticketCard(string $handle, string $kind, ?string $ckey = null, ?string $statusLine = null, string $state = 'open', string $commandRoot = \Civ13\Command\Registry::ROOT): array
    {
        return TicketWebhookController::ticketCard($handle, $kind, $ckey, $statusLine, $state, $commandRoot);
    }

    public function handleTeamWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->chatController()->handleTeamWebhook($request, $gameserver);
    }

    public function handleDiscordEventsWebhook(ServerRequestInterface $request): HttpResponse
    {
        return $this->voiceController()->handleDiscordEventsWebhook($request);
    }

    public static function validDiscordSignature(string $publicKeyHex, string $signatureHex, string $timestamp, string $body): bool
    {
        return VoiceWebhookController::validDiscordSignature($publicKeyHex, $signatureHex, $timestamp, $body);
    }

    public function handleDiscordVerifyWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->verificationController()->handleDiscordVerifyWebhook($request, $gameserver);
    }

    /**
     * @return PromiseInterface<HttpResponse>
     */
    public function handleDiscordVerifyWebhookAsync(ServerRequestInterface $request, GameServer $gameserver): PromiseInterface
    {
        return $this->verificationController()->handleDiscordVerifyWebhookAsync($request, $gameserver);
    }

    public function handleDiscordEntryWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->verificationController()->handleDiscordEntryWebhook($request, $gameserver);
    }

    /**
     * @return PromiseInterface<HttpResponse>
     */
    public function handleDiscordEntryWebhookAsync(ServerRequestInterface $request, GameServer $gameserver): PromiseInterface
    {
        return $this->verificationController()->handleDiscordEntryWebhookAsync($request, $gameserver);
    }

    public function handleDiscordLinkWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return $this->verificationController()->handleDiscordLinkWebhook($request, $gameserver);
    }

    /**
     * @return PromiseInterface<HttpResponse>
     */
    public function handleDiscordLinkWebhookAsync(ServerRequestInterface $request, GameServer $gameserver): PromiseInterface
    {
        return $this->verificationController()->handleDiscordLinkWebhookAsync($request, $gameserver);
    }

    public function handleInGameVerifyRelay(ServerRequestInterface $request): HttpResponse
    {
        return $this->verificationController()->handleInGameVerifyRelay($request);
    }

    public function handleDiscordEntryRelay(ServerRequestInterface $request): HttpResponse
    {
        return $this->verificationController()->handleDiscordEntryRelay($request);
    }

    /**
     * @return PromiseInterface<HttpResponse>
     */
    public function handleDiscordEntryRelayAsync(ServerRequestInterface $request): PromiseInterface
    {
        return $this->verificationController()->handleDiscordEntryRelayAsync($request);
    }

    public function handleWebProfileRelay(ServerRequestInterface $request): HttpResponse
    {
        return $this->verificationController()->handleWebProfileRelay($request);
    }

    public function handleWebProfileRead(ServerRequestInterface $request, bool $whitelisted): HttpResponse
    {
        return $this->verificationController()->handleWebProfileRead($request, $whitelisted);
    }

    public function relayWebProfile(array $profile): PromiseInterface
    {
        return $this->verificationController()->relayWebProfile($profile);
    }

    public function relayDiscordEntry(string $discordId, bool $ask = false, array $sameDevice = []): PromiseInterface
    {
        return $this->verificationController()->relayDiscordEntry($discordId, $ask, $sameDevice);
    }

    public function relayInGameVerification(string $ckey, string $code): PromiseInterface
    {
        return $this->verificationController()->relayInGameVerification($ckey, $code);
    }

    public static function inGameVerifyRequest(array $data): ?array
    {
        return VerificationWebhookController::inGameVerifyRequest($data);
    }

    public static function pageLinkRequest(mixed $data): ?array
    {
        return VerificationWebhookController::pageLinkRequest($data);
    }

    public static function shutdownNoticeDuration(int $seconds): string
    {
        return NoticeWebhookController::shutdownNoticeDuration($seconds);
    }

    public static function staffWebhookNeedsPing(array $data): ?bool
    {
        return StaffLogWebhookController::staffWebhookNeedsPing($data);
    }

    public function handleStaffWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind = 'asay'): HttpResponse
    {
        return $this->staffLogController()->handleStaffWebhook($request, $gameserver, $kind);
    }

    public function handleLogWebhook(ServerRequestInterface $request, GameServer $gameserver, string $kind): HttpResponse
    {
        return $this->staffLogController()->handleLogWebhook($request, $gameserver, $kind);
    }

    protected function __generateEndpoints(): void
    {
        $this->__generateLauncherDirectoryEndpoint();
        $this->siteController()->registerPublicRoutes();
        $this->adminController()->registerRoutes();
        $this->httpHandler
            ->offsetSet('/discord/events', fn (ServerRequestInterface $request, string $path, bool $whitelisted): HttpResponse => $this->handleDiscordEventsWebhook($request), false, 'exact', 'Discord webhook events (signed): lobby messages for game chat')
            ->offsetSet('/verified/ingame', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleInGameVerifyRelay($request), false)
            ->offsetSet('/verified/discord_entry', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): PromiseInterface => \React\Async\async(fn (): HttpResponse => $this->handleDiscordEntryRelay($request))(), false)
            ->offsetSet('/verified/profiles', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleWebProfileRelay($request), false)
            ->setRateLimit('/verified/profiles', 120, 60)
            ->offsetSet('/profiles/', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleWebProfileRead($request, $whitelisted), true, 'str_starts_with')
            ->offsetSet('/voice/token', fn (ServerRequestInterface $request, string $endpoint, bool $whitelisted): HttpResponse => $this->handleVoiceToken($request), false)
            ->setRateLimit('/voice/token', 30, 60);

        $this->__generateServerEndpoints();
        $this->__generateWebsiteEndpoints();
    }

    protected function __generateServerEndpoints(): void
    {
        foreach ($this->civ13->enabled_gameservers as $gameserver) {
            $this->siteController()->registerServerLogRoutes($gameserver);
            $serverEndpoint = '/webhook/'.$gameserver->key;
            $this->httpHandler
                ->offsetSet(
                    $serverEndpoint,
                    function (ServerRequestInterface $request, string $endpoint, bool $whitelisted): ResponseInterface|PromiseInterface {
                        $params = $request->getQueryParams();
                        if ($method = $this->httpHandler->offsetGet($endpoint.'/'.($params['method'] ?? ''), 'handlers')) {
                            return $method instanceof HttpHandlerCallback
                                ? $method->invokeAsync($request, $endpoint, $whitelisted)
                                : $method($request, $endpoint, $whitelisted);
                        }

                        return HttpResponse::plaintext("Method not found for `{$endpoint}/".($params['method'] ?? '').'`')->withStatus(HttpResponse::STATUS_NOT_FOUND);
                    },
                    true
                )
                ->offsetSet($serverEndpoint.'/ahelpmessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleStaffWebhook($r, $gameserver, 'ahelp'), true)
                ->offsetSet($serverEndpoint.'/asaymessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleStaffWebhook($r, $gameserver, 'asay'), true)
                ->offsetSet($serverEndpoint.'/urgentasaymessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleStaffWebhook($r, $gameserver, 'urgent'), true)
                ->offsetSet($serverEndpoint.'/lobbymessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleLobbyWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/teammessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleTeamWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/oocmessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleOocWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/icmessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleStructuredChatWebhook($r, $gameserver, 'ic'), true)
                ->offsetSet($serverEndpoint.'/memessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleStructuredChatWebhook($r, $gameserver, 'me'), true)
                ->offsetSet($serverEndpoint.'/garbage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->chatController()->handleGarbageWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/game_ready', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleGameReadyWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/round_start', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleRoundStartWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/world_save', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleWorldSaveWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/player_notice', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handlePlayerNoticeWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/shutdown_notice', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleShutdownNoticeWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/discord_verify', fn (ServerRequestInterface $r, string $e, bool $w): PromiseInterface => $this->handleDiscordVerifyWebhookAsync($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/discord_entry', fn (ServerRequestInterface $r, string $e, bool $w): PromiseInterface => $this->handleDiscordEntryWebhookAsync($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/discord_link', fn (ServerRequestInterface $r, string $e, bool $w): PromiseInterface => $this->handleDiscordLinkWebhookAsync($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/ticket', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleTicketWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/mail_clip', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->ticketController()->handleMailClipWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/voice_roster', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleVoiceRosterWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/respawn_notice', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleRespawnNoticeWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/fortress_event', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleFortressEventWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/login', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->chatController()->handleLoginWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/logout', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->chatController()->handleLogoutWebhook($r, $gameserver), true)
                ->offsetSet($serverEndpoint.'/runtimemessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleLogWebhook($r, $gameserver, 'runtime'), true)
                ->offsetSet($serverEndpoint.'/alogmessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleLogWebhook($r, $gameserver, 'admin'), true)
                ->offsetSet($serverEndpoint.'/attacklogmessage', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleLogWebhook($r, $gameserver, 'attack'), true)
                ->offsetSets([$serverEndpoint.'/roundstatus', $serverEndpoint.'/status_update'], static fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => new HttpResponse(HttpResponse::STATUS_OK), true);
        }
    }

    private function queueAdminListUpdate(): HttpResponse
    {
        return (new \ReflectionMethod(AdminRouteController::class, 'queueAdminListUpdate'))->invoke($this->adminController());
    }

    private function __generateLauncherDirectoryEndpoint(): void
    {
        $this->launcherDirectory = $this->siteController()->registerLauncherDirectoryEndpoint();
    }

    protected function __generateWebsiteEndpoints(): void
    {
        $this->siteController()->registerWebsiteEndpoints();
    }

    public function __call(string $name, array $arguments): mixed
    {
        if (method_exists($this->httpHandler, $name)) {
            return call_user_func_array([$this->httpHandler, $name], $arguments);
        }
        throw new \BadMethodCallException("Method {$name} does not exist.");
    }

    private function factory(): HttpControllerFactory
    {
        $this->controllers ??= new HttpControllerFactory();
        $this->controllers->sync(
            fn (): Civ13 => $this->civ13,
            $this->discord ?? null,
            $this->logger ?? null,
            $this->httpHandler ?? null,
        );

        return $this->controllers;
    }

    private function voiceController(): VoiceWebhookController
    {
        return $this->factory()->voice(fn (): Civ13 => $this->civ13, $this->discord ?? null, $this->logger ?? null);
    }

    private function chatController(): ChatWebhookController
    {
        return $this->factory()->chat(fn (): Civ13 => $this->civ13, $this->discord ?? null, $this->logger ?? null);
    }

    private function ticketController(): TicketWebhookController
    {
        return $this->factory()->ticket(fn (): Civ13 => $this->civ13, $this->discord ?? null, $this->logger ?? null);
    }

    private function noticeController(): NoticeWebhookController
    {
        return $this->factory()->notice(fn (): Civ13 => $this->civ13, $this->discord ?? null, $this->logger ?? null, fn (): ?\Closure => $this->defer);
    }

    private function staffLogController(): StaffLogWebhookController
    {
        return $this->factory()->staffLog(fn (): Civ13 => $this->civ13, $this->discord ?? null, $this->logger ?? null);
    }

    private function verificationController(): VerificationWebhookController
    {
        return $this->factory()->verification(fn (): Civ13 => $this->civ13, $this->logger ?? null);
    }

    private function adminController(): AdminRouteController
    {
        return $this->factory()->admin(
            fn (): Civ13 => $this->civ13,
            $this->discord ?? null,
            $this->logger ?? null,
            $this->httpHandler ?? (new \ReflectionClass(HttpHandler::class))->newInstanceWithoutConstructor(),
            $this->web_address ?? ($this->civ13->options['web_address'] ?? 'www.civ13.com'),
            $this->http_port ?? (int) ($this->civ13->options['http_port'] ?? 55555),
        );
    }

    private function siteController(): SiteRouteController
    {
        return $this->factory()->site(
            fn (): Civ13 => $this->civ13,
            $this->discord ?? null,
            $this->logger ?? null,
            $this->httpHandler ?? (new \ReflectionClass(HttpHandler::class))->newInstanceWithoutConstructor(),
            $this->basedir ?? (string) getcwd(),
            $this->http_port ?? (int) ($this->civ13->options['http_port'] ?? 55555),
        );
    }
}
