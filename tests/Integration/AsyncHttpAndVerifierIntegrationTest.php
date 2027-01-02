<?php

declare(strict_types=1);

namespace Civ13\Tests\Integration;

use Civ13\Civ13;
use Civ13\Core\JsonStateStore;
use Civ13\HttpHandler;
use Civ13\Player\IpLookupService;
use Civ13\Player\VerifierTransport;
use Discord\Discord;
use Discord\DiscordWebAuth;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Http\Browser;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Http\Message\ServerRequest;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectorInterface;
use React\Socket\SocketServer;
use React\Socket\TcpConnector;

final class AsyncHttpAndVerifierIntegrationTest extends TestCase
{
    private string $tempDir;
    private ?SocketServer $socket = null;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/civ13-async-int-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->socket?->close();
        $this->socket = null;
        $this->removeDir($this->tempDir);
    }

    public function testVerifierTransportFetchAndVerifyAsyncOverLoopback(): void
    {
        $loop = new StreamSelectLoop();
        $requests = [];
        [$baseUrl, $browser] = $this->startLoopbackServer($loop, function (ServerRequestInterface $req) use ($loop, &$requests): PromiseInterface {
            $path = $req->getUri()->getPath();
            $body = (string) $req->getBody();
            $requests[] = [$req->getMethod(), $path, $body];

            $deferred = new Deferred();
            $loop->addTimer(0.015, static function () use ($deferred, $path, $body): void {
                if ($path === '/verified') {
                    $deferred->resolve(new Response(
                        200,
                        ['Content-Type' => 'application/json', 'Connection' => 'close'],
                        json_encode([['ss13' => 'alice', 'discord' => '100000000000000001']], JSON_THROW_ON_ERROR)
                    ));

                    return;
                }
                parse_str($body, $parsed);
                $deferred->resolve(new Response(
                    200,
                    ['Content-Type' => 'application/json', 'Connection' => 'close'],
                    json_encode(['ok' => true, 'received' => $parsed], JSON_THROW_ON_ERROR)
                ));
            });

            return $deferred->promise();
        });

        $fetched = $this->awaitWithTimeout($loop, VerifierTransport::fetchVerifiedDataAsync(
            $baseUrl . '/verified',
            null,
            $browser,
            $loop
        ));
        self::assertSame(200, $fetched['http_status']);
        $decoded = json_decode($fetched['json'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame('alice', $decoded[0]['ss13']);

        $posted = $this->awaitWithTimeout($loop, VerifierTransport::verifyRequestAsync(
            $baseUrl . '/verify',
            ['ckey' => 'alice', 'discord' => '100000000000000001'],
            null,
            $browser,
            $loop
        ));
        self::assertSame(200, $posted['http_status']);
        $postJson = json_decode($posted['response'], true, 16, JSON_THROW_ON_ERROR);
        self::assertTrue($postJson['ok']);
        self::assertSame('alice', $postJson['received']['ckey']);
        self::assertCount(2, $requests);
    }

    public function testIpLookupServiceDeduplicatesInFlightAndUsesTtlCache(): void
    {
        $loop = new StreamSelectLoop();
        $hitCount = 0;
        [, $browser] = $this->startLoopbackServer($loop, function (ServerRequestInterface $req) use ($loop, &$hitCount): PromiseInterface {
            $hitCount++;
            $deferred = new Deferred();
            $loop->addTimer(0.015, static function () use ($deferred): void {
                $deferred->resolve(new Response(
                    200,
                    ['Content-Type' => 'application/json', 'Connection' => 'close'],
                    json_encode([
                        'status' => 'success',
                        'countryCode' => 'US',
                        'proxy' => false,
                        'hosting' => false,
                    ], JSON_THROW_ON_ERROR)
                ));
            });

            return $deferred->promise();
        });

        $store = new JsonStateStore($this->tempDir, $loop, new Logger('test', [new NullHandler()]), 0.01);
        $service = new IpLookupService($browser, $store, 600);
        $cache = [];

        // Launch two concurrent lookups for the same IP before either completes.
        $p1 = $service->resolveAsync('8.8.8.8', $cache);
        $p2 = $service->resolveAsync('8.8.8.8', $cache);
        self::assertSame(1, $service->inFlightCount());

        [$r1, $r2] = $this->awaitWithTimeout($loop, \React\Promise\all([$p1, $p2]));
        self::assertSame(1, $hitCount);
        self::assertSame(0, $service->inFlightCount());
        self::assertSame('US', $r1['countryCode']);
        self::assertSame($r1, $r2);

        // Third lookup hits TTL cache without hitting the loopback server.
        $r3 = $this->awaitWithTimeout($loop, $service->resolveAsync('8.8.8.8', $cache));
        self::assertSame('US', $r3['countryCode']);
        self::assertSame(1, $hitCount);

        // Invalid IP resolves immediately to empty array without network I/O.
        $invalid = $this->awaitWithTimeout($loop, $service->resolveAsync('not-an-ip', $cache));
        self::assertSame([], $invalid);
        self::assertSame(1, $hitCount);

        $store->flushAll();
        self::assertFileExists($this->tempDir . '/ip_data.json');
    }

    public function testDiscordWebAuthAsyncOAuthTokenUserAndConnections(): void
    {
        $loop = new StreamSelectLoop();
        [, $browser] = $this->startLoopbackServer($loop, static function (ServerRequestInterface $req): Response {
            $path = $req->getUri()->getPath();
            if ($path === '/api/v10/oauth2/token') {
                return new Response(
                    200,
                    ['Content-Type' => 'application/json', 'Connection' => 'close'],
                    json_encode(['access_token' => 'tok-12345'], JSON_THROW_ON_ERROR)
                );
            }
            if ($path === '/api/v10/users/@me') {
                return new Response(
                    200,
                    ['Content-Type' => 'application/json', 'Connection' => 'close'],
                    json_encode(['id' => '42', 'username' => 'tester', 'avatar' => 'abc'], JSON_THROW_ON_ERROR)
                );
            }
            if ($path === '/api/v10/users/@me/guilds') {
                return new Response(
                    200,
                    ['Content-Type' => 'application/json', 'Connection' => 'close'],
                    json_encode([['id' => '468979034571931648', 'name' => 'Civ13', 'icon' => 'ic1']], JSON_THROW_ON_ERROR)
                );
            }
            if ($path === '/api/v10/users/@me/connections') {
                return new Response(
                    200,
                    ['Content-Type' => 'application/json', 'Connection' => 'close'],
                    json_encode([['type' => 'steam', 'id' => '76561198000000000', 'name' => 'urist']], JSON_THROW_ON_ERROR)
                );
            }

            return new Response(404, ['Connection' => 'close'], 'Not Found');
        });

        $civ = (new \ReflectionClass(Civ13::class))->newInstanceWithoutConstructor();
        $civ->logger = new Logger('test', [new NullHandler()]);
        $civ->loop = $loop;
        $civ->browser = $browser;

        $sessions = [];
        $req1 = new ServerRequest(
            'GET',
            'http://localhost/dwa?code=auth-code-1',
            [],
            '',
            '1.1',
            ['REMOTE_ADDR' => '198.51.100.77']
        );
        $dwa1 = new DiscordWebAuth($civ, $sessions, 'cid', 'csec', 'localhost', 8080, '127.0.0.1', $req1, $browser);
        $state = $sessions['198.51.100.77']['discord_state'];

        $tokenResp = $this->awaitWithTimeout($loop, $dwa1->getTokenAsync($state));
        self::assertSame(302, $tokenResp->getStatusCode());
        self::assertSame('tok-12345', $sessions['198.51.100.77']['discord_access_token']);
        // Single-use CSRF state was burned.
        self::assertArrayNotHasKey('discord_state', $sessions['198.51.100.77']);

        // Hydrate session in a new request using stored access token.
        $req2 = new ServerRequest(
            'GET',
            'http://localhost/dwa',
            [],
            '',
            '1.1',
            ['REMOTE_ADDR' => '198.51.100.77']
        );
        $dwa2 = new DiscordWebAuth($civ, $sessions, 'cid', 'csec', 'localhost', 8080, '127.0.0.1', $req2, $browser);
        $this->awaitWithTimeout($loop, $dwa2->hydrateSessionAsync());

        self::assertTrue($dwa2->isAuthed());
        self::assertSame('https://cdn.discordapp.com/avatars/42/abc.png', $dwa2->user->avatar_url);
        self::assertNotFalse($dwa2->getGuild('468979034571931648'));
        self::assertSame('https://steamcommunity.com/profiles/76561198000000000/', $sessions['198.51.100.77']['oauth_steam_url']);
    }

    public function testHttpHandlerAsyncControllerRunsConcurrentlyWithFiveMsLoopTimer(): void
    {
        $loop = new StreamSelectLoop();
        $civ = (new \ReflectionClass(Civ13::class))->newInstanceWithoutConstructor();
        $civ->discord = new class extends Discord {
            public function __construct() {}
            public function __destruct() {}
        };
        $civ->logger = new Logger('test', [new NullHandler()]);
        $civ->options = ['discover_external_ip' => false];

        $handler = new HttpHandler($civ);
        $handler->offsetSet('/async-slow', static function (ServerRequestInterface $req, string $ep, bool $wl) use ($loop): PromiseInterface {
            $deferred = new Deferred();
            $loop->addTimer(0.045, static function () use ($deferred, $ep): void {
                $deferred->resolve(Response::json(['endpoint' => $ep, 'async' => true]));
            });

            return $deferred->promise();
        });

        $ticks = 0;
        $periodic = $loop->addPeriodicTimer(0.005, static function () use (&$ticks): void {
            $ticks++;
        });

        $result = $handler->handleAsync(new ServerRequest(
            'GET',
            'http://127.0.0.1/async-slow',
            [],
            '',
            '1.1',
            ['REMOTE_ADDR' => '127.0.0.1']
        ));
        self::assertInstanceOf(PromiseInterface::class, $result);

        $response = $this->awaitWithTimeout($loop, $result->finally(static function () use ($loop, $periodic): void {
            $loop->cancelTimer($periodic);
        }));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['endpoint' => '/async-slow', 'async' => true], json_decode((string) $response->getBody(), true, 16, JSON_THROW_ON_ERROR));
        // The 5ms timer must have fired multiple times while the 45ms async controller promise was pending.
        self::assertGreaterThanOrEqual(3, $ticks);
    }

    /**
     * Starts a bounded loopback SocketServer + HttpServer on 127.0.0.1:0 and returns [baseUrl, Browser]
     * where Browser routes both 127.0.0.1 and external test hosts (ip-api.com, discord.com) to the loopback socket.
     *
     * @return array{0: string, 1: Browser}
     */
    private function startLoopbackServer(LoopInterface $loop, callable $handler): array
    {
        $this->socket?->close();
        $this->socket = new SocketServer('127.0.0.1:0', [], $loop);
        $http = new HttpServer($loop, $handler);
        $http->listen($this->socket);

        $address = $this->socket->getAddress();
        self::assertIsString($address);
        $baseUrl = str_replace('tcp://', 'http://', $address);

        $tcpConnector = new TcpConnector($loop);
        $connector = new class($tcpConnector, $address) implements ConnectorInterface {
            public function __construct(
                private readonly TcpConnector $inner,
                private readonly string $targetAddress,
            ) {
            }

            public function connect($uri): PromiseInterface
            {
                return $this->inner->connect($this->targetAddress);
            }
        };

        return [$baseUrl, new Browser($connector, $loop)];
    }

    private function awaitWithTimeout(LoopInterface $loop, PromiseInterface $promise, float $timeoutSeconds = 2.0): mixed
    {
        $done = false;
        $value = null;
        $error = null;
        $timer = $loop->addTimer($timeoutSeconds, static function () use (&$done, &$error, $loop, $timeoutSeconds): void {
            if (! $done) {
                $error = new \RuntimeException("Async test timed out after {$timeoutSeconds}s");
                $done = true;
                $loop->stop();
            }
        });

        $promise->then(
            static function (mixed $v) use (&$done, &$value, $loop, $timer): void {
                $loop->cancelTimer($timer);
                $value = $v;
                $done = true;
                $loop->stop();
            },
            static function (\Throwable $e) use (&$done, &$error, $loop, $timer): void {
                $loop->cancelTimer($timer);
                $error = $e;
                $done = true;
                $loop->stop();
            }
        );

        if (! $done) {
            $loop->run();
        }
        if ($error !== null) {
            throw $error;
        }
        self::assertTrue($done);

        return $value;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
