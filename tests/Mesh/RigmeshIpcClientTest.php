<?php

declare(strict_types=1);

namespace Civ13\Tests\Mesh;

use Civ13\Mesh\RigmeshIpcClient;
use Evenement\EventEmitter;
use PHPUnit\Framework\TestCase;
use React\EventLoop\LoopInterface;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\ConnectorInterface;
use React\Stream\WritableStreamInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

final class RigmeshIpcClientTest extends TestCase
{
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/civ13-mesh-ipc-'.bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testFromStateDirReturnsNullWhenMissing(): void
    {
        self::assertNull(RigmeshIpcClient::fromStateDir($this->tempDir.'/does-not-exist'));
        self::assertNull(RigmeshIpcClient::fromStateDir($this->tempDir));
    }

    public function testFromStateDirLoadsValidDiscoveryAndRedactsToken(): void
    {
        $this->writeDiscovery([
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => 45123,
            'pid' => 4242,
            'php_version' => PHP_VERSION,
            'started_unix' => 1700000000,
            'token_file' => 'ipc-token',
        ], self::TOKEN."\n");

        $info = RigmeshIpcClient::readInfo($this->tempDir);
        self::assertNotNull($info);
        self::assertSame('rigmesh.ipc.v1', $info['schema']);
        self::assertSame('127.0.0.1', $info['host']);
        self::assertSame(45123, $info['port']);
        self::assertArrayNotHasKey('token', $info);

        $client = RigmeshIpcClient::fromStateDir($this->tempDir, new StreamSelectLoop());
        self::assertInstanceOf(RigmeshIpcClient::class, $client);
        self::assertSame('127.0.0.1', $client->host());
        self::assertSame(45123, $client->port());

        $debug = $client->__debugInfo();
        self::assertSame('[REDACTED]', $debug['token']);
        self::assertStringNotContainsString(self::TOKEN, var_export($debug, true));
    }

    public function testFromStateDirRejectsInvalidDiscoveryAndTokens(): void
    {
        $base = [
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => 45123,
            'pid' => 123,
            'token_file' => 'ipc-token',
        ];

        $badInfos = [
            ['schema' => 'rigmesh.ipc.v2'],
            ['host' => 'localhost'],
            ['host' => '::1'],
            ['host' => '0.0.0.0'],
            ['host' => '192.0.2.1'],
            ['port' => 0],
            ['port' => 65536],
            ['port' => '45123'],
            ['pid' => 0],
            ['token_file' => '../ipc-token'],
            ['token_file' => 'sub/ipc-token'],
            ['token_file' => '..'],
            ['token_file' => ''],
        ];

        foreach ($badInfos as $override) {
            $this->writeDiscovery(array_merge($base, $override), self::TOKEN);
            try {
                RigmeshIpcClient::fromStateDir($this->tempDir, new StreamSelectLoop());
                self::fail('Expected rejection for discovery override: '.json_encode($override));
            } catch (\RuntimeException) {
                self::addToAssertionCount(1);
            }
        }

        // Non-JSON and oversized ipc.json
        file_put_contents($this->tempDir.'/ipc.json', '{not-json');
        file_put_contents($this->tempDir.'/ipc-token', self::TOKEN);
        $this->expectException(\RuntimeException::class);
        RigmeshIpcClient::fromStateDir($this->tempDir, new StreamSelectLoop());
    }

    public function testFromStateDirRejectsOversizedInfoAndInvalidHexTokens(): void
    {
        file_put_contents($this->tempDir.'/ipc.json', str_repeat(' ', RigmeshIpcClient::MAX_INFO_BYTES + 1));
        file_put_contents($this->tempDir.'/ipc-token', self::TOKEN);
        try {
            RigmeshIpcClient::fromStateDir($this->tempDir, new StreamSelectLoop());
            self::fail('Expected oversized ipc.json rejection');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }

        $info = [
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => 45123,
            'pid' => 123,
            'token_file' => 'ipc-token',
        ];
        foreach (['short', str_repeat('A', 64), str_repeat('g', 64), self::TOKEN.'0', ''] as $badToken) {
            $this->writeDiscovery($info, $badToken);
            try {
                RigmeshIpcClient::fromStateDir($this->tempDir, new StreamSelectLoop());
                self::fail('Expected invalid token rejection');
            } catch (\RuntimeException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testFromStateDirRejectsSymlinks(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX symlink test');
        }

        $realDir = $this->tempDir.'/real';
        mkdir($realDir, 0700);
        file_put_contents($realDir.'/ipc.json', json_encode([
            'schema' => 'rigmesh.ipc.v1',
            'host' => '127.0.0.1',
            'port' => 45123,
            'pid' => 123,
            'token_file' => 'ipc-token',
        ]));
        file_put_contents($realDir.'/ipc-token', self::TOKEN);

        symlink($realDir, $this->tempDir.'/link-dir');
        try {
            RigmeshIpcClient::fromStateDir($this->tempDir.'/link-dir', new StreamSelectLoop());
            self::fail('Expected symlink dir rejection');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }

        $dir2 = $this->tempDir.'/link-info-dir';
        mkdir($dir2, 0700);
        symlink($realDir.'/ipc.json', $dir2.'/ipc.json');
        file_put_contents($dir2.'/ipc-token', self::TOKEN);
        try {
            RigmeshIpcClient::fromStateDir($dir2, new StreamSelectLoop());
            self::fail('Expected symlink ipc.json rejection');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }

        $dir3 = $this->tempDir.'/link-token-dir';
        mkdir($dir3, 0700);
        copy($realDir.'/ipc.json', $dir3.'/ipc.json');
        symlink($realDir.'/ipc-token', $dir3.'/ipc-token');
        try {
            RigmeshIpcClient::fromStateDir($dir3, new StreamSelectLoop());
            self::fail('Expected symlink ipc-token rejection');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }
    }

    public function testConstructorEnforcesLoopbackPortAndHexToken(): void
    {
        foreach (['localhost', '::1', '0.0.0.0', '192.0.2.1', ' 127.0.0.1'] as $badHost) {
            try {
                new RigmeshIpcClient($badHost, 45123, self::TOKEN, new StreamSelectLoop());
                self::fail('Expected host rejection for '.$badHost);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        new RigmeshIpcClient('127.0.0.1', 45123, 'not-64-hex', new StreamSelectLoop());
    }

    public function testRm01EncodeAndDecodeStreamingFrames(): void
    {
        $f1 = RigmeshIpcClient::encodeFrame(['op' => 'status', 'ok' => true], 'abc');
        $f2 = RigmeshIpcClient::encodeFrame(['op' => 'run', 'workload_id' => 'bsm.panel.snapshot'], '{"ok":1}');

        self::assertStringStartsWith('RM01', $f1);
        $lengths = unpack('N2', substr($f1, 4, 8));
        self::assertSame(strlen('{"op":"status","ok":true}'), $lengths[1]);
        self::assertSame(3, $lengths[2]);

        $combined = $f1.$f2;
        $buf = '';
        $decoded = [];
        foreach (str_split($combined, 5) as $chunk) {
            $buf .= $chunk;
            $batch = RigmeshIpcClient::decodeFrames($buf);
            foreach ($batch as $frame) {
                $decoded[] = $frame;
            }
        }

        self::assertSame('', $buf);
        self::assertCount(2, $decoded);
        self::assertSame(['op' => 'status', 'ok' => true], $decoded[0]['header']);
        self::assertSame('abc', $decoded[0]['payload']);
        self::assertSame('{"ok":1}', $decoded[1]['payload']);
    }

    public function testRm01DecodeRejectsMalformedAndOversizedFrames(): void
    {
        $cases = [
            'NOPE'.pack('NN', 2, 0).'{}',
            'RM01'.pack('NN', 0, 0),
            'RM01'.pack('NN', 300, 0).str_repeat('a', 300),
            'RM01'.pack('NN', 2, 9999).'{}',
            'RM01'.pack('NN', 2, 0).'[]',
            'RM01'.pack('NN', 4, 0).'{bad',
        ];

        foreach ($cases as $bad) {
            $buf = $bad;
            try {
                RigmeshIpcClient::decodeFrames($buf, 128, 128);
                self::fail('Expected decode failure for frame');
            } catch (\RuntimeException $e) {
                self::assertSame(RigmeshIpcClient::ERROR_PROTOCOL, $e->getCode());
            }
        }
    }

    public function testAsyncRunRoundTripWithChunkedReply(): void
    {
        $loop = new StreamSelectLoop();
        $captured = [];
        $connector = $this->makeFakeConnector($loop, function (array $req) use (&$captured): string {
            $captured[] = $req;

            return RigmeshIpcClient::encodeFrame(['ok' => true, 'executed_on' => 'rigmesh'], '{"ok":1,"state":"running"}');
        }, 7);

        $client = new RigmeshIpcClient('127.0.0.1', 45123, self::TOKEN, $loop, $connector, 2.0);
        $reply = $this->await($loop, $client->run('bsm.panel.snapshot', '{"schema":"bsm.panel.snapshot.v1"}'));

        self::assertCount(1, $captured);
        self::assertSame('tcp://127.0.0.1:45123', $captured[0]['uri']);
        self::assertSame('run', $captured[0]['header']['op']);
        self::assertSame(self::TOKEN, $captured[0]['header']['token']);
        self::assertSame('bsm.panel.snapshot', $captured[0]['header']['workload_id']);
        self::assertSame('{"schema":"bsm.panel.snapshot.v1"}', $captured[0]['payload']);
        self::assertTrue($reply['header']['ok']);
        self::assertSame('{"ok":1,"state":"running"}', $reply['payload']);
    }

    public function testAsyncRequestHandlesOfflineRemoteProtocolAndTokenRedaction(): void
    {
        $loop = new StreamSelectLoop();

        // Offline connect failure
        $offlineConnector = new class implements ConnectorInterface {
            public function connect($uri): PromiseInterface
            {
                return reject(new \RuntimeException('connection refused'));
            }
        };
        $offlineClient = new RigmeshIpcClient('127.0.0.1', 45123, self::TOKEN, $loop, $offlineConnector, 1.0);
        try {
            $this->await($loop, $offlineClient->request('status'));
            self::fail('Expected offline rejection');
        } catch (\RuntimeException $e) {
            self::assertSame(RigmeshIpcClient::ERROR_OFFLINE, $e->getCode());
        }

        // Remote error echoing token must be redacted
        $remoteErrConnector = $this->makeFakeConnector($loop, static function (): string {
            return RigmeshIpcClient::encodeFrame(['error' => 'bad token '.RigmeshIpcClientTest::TOKEN]);
        });
        $remoteClient = new RigmeshIpcClient('127.0.0.1', 45123, self::TOKEN, $loop, $remoteErrConnector, 1.0);
        try {
            $this->await($loop, $remoteClient->request('status'));
            self::fail('Expected remote error rejection');
        } catch (\RuntimeException $e) {
            self::assertSame(RigmeshIpcClient::ERROR_REMOTE, $e->getCode());
            self::assertStringNotContainsString(self::TOKEN, $e->getMessage());
            self::assertStringContainsString('[REDACTED]', $e->getMessage());
        }

        // Trailing garbage after frame triggers ERROR_PROTOCOL
        $garbageConnector = $this->makeFakeConnector($loop, static function (): string {
            return RigmeshIpcClient::encodeFrame(['ok' => true]).'EXTRA';
        });
        $garbageClient = new RigmeshIpcClient('127.0.0.1', 45123, self::TOKEN, $loop, $garbageConnector, 1.0);
        try {
            $this->await($loop, $garbageClient->request('status'));
            self::fail('Expected protocol error rejection');
        } catch (\RuntimeException $e) {
            self::assertSame(RigmeshIpcClient::ERROR_PROTOCOL, $e->getCode());
        }

        // Timeout triggers ERROR_OFFLINE
        $silentConnector = $this->makeFakeConnector($loop, static fn (): ?string => null);
        $timeoutClient = new RigmeshIpcClient('127.0.0.1', 45123, self::TOKEN, $loop, $silentConnector, 0.05);
        try {
            $this->await($loop, $timeoutClient->request('status'));
            self::fail('Expected timeout rejection');
        } catch (\RuntimeException $e) {
            self::assertSame(RigmeshIpcClient::ERROR_OFFLINE, $e->getCode());
        }

        // Reserved header keys cannot be overridden
        try {
            $this->await($loop, $remoteClient->request('status', ['token' => str_repeat('b', 64)]));
            self::fail('Expected reserved key rejection');
        } catch (\InvalidArgumentException $e) {
            self::assertSame(RigmeshIpcClient::ERROR_PROTOCOL, $e->getCode());
        }
    }

    private function writeDiscovery(array $info, string $token): void
    {
        file_put_contents($this->tempDir.'/ipc.json', json_encode($info, JSON_THROW_ON_ERROR));
        file_put_contents($this->tempDir.'/ipc-token', $token);
    }

    /** @param \Closure(array{uri:string,header:array,payload:string}):(?string) $handler */
    private function makeFakeConnector(LoopInterface $loop, \Closure $handler, int $chunkSize = 0): ConnectorInterface
    {
        return new class($loop, $handler, $chunkSize) implements ConnectorInterface {
            public function __construct(
                private readonly LoopInterface $loop,
                private readonly \Closure $handler,
                private readonly int $chunkSize,
            ) {}

            public function connect($uri): PromiseInterface
            {
                $conn = new class($this->loop, $uri, $this->handler, $this->chunkSize) extends EventEmitter implements ConnectionInterface {
                    private bool $closed = false;

                    public function __construct(
                        private readonly LoopInterface $loop,
                        private readonly string $uri,
                        private readonly \Closure $handler,
                        private readonly int $chunkSize,
                    ) {}

                    public function write($data): bool
                    {
                        $buf = (string) $data;
                        $frames = RigmeshIpcClient::decodeFrames($buf);
                        $reply = ($this->handler)(['uri' => $this->uri] + $frames[0]);
                        if ($reply === null) {
                            return true;
                        }
                        $this->loop->futureTick(function () use ($reply): void {
                            if ($this->closed) {
                                return;
                            }
                            $chunks = $this->chunkSize > 0 ? str_split($reply, $this->chunkSize) : [$reply];
                            foreach ($chunks as $chunk) {
                                if ($this->closed) {
                                    break;
                                }
                                $this->emit('data', [$chunk]);
                            }
                        });

                        return true;
                    }

                    public function close(): void
                    {
                        if ($this->closed) {
                            return;
                        }
                        $this->closed = true;
                        $this->emit('close');
                    }

                    public function end($data = null): void
                    {
                        $this->close();
                    }

                    public function isReadable(): bool { return ! $this->closed; }
                    public function isWritable(): bool { return ! $this->closed; }
                    public function pause(): void {}
                    public function resume(): void {}
                    public function pipe(WritableStreamInterface $dest, array $options = []) { return $dest; }
                    public function getRemoteAddress(): ?string { return 'tcp://127.0.0.1:45123'; }
                    public function getLocalAddress(): ?string { return 'tcp://127.0.0.1:50000'; }
                };

                return resolve($conn);
            }
        };
    }

    private function await(LoopInterface $loop, PromiseInterface $promise): mixed
    {
        $done = false;
        $value = null;
        $error = null;
        $promise->then(
            static function (mixed $v) use (&$done, &$value): void {
                $value = $v;
                $done = true;
            },
            static function (\Throwable $e) use (&$done, &$error): void {
                $error = $e;
                $done = true;
            },
        );
        if (! $done) {
            $loop->run();
        }
        if ($error !== null) {
            throw $error;
        }
        self::assertTrue($done, 'Promise remained pending after event loop stopped.');

        return $value;
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$item;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDir($path);
            }
        }
        @rmdir($dir);
    }
}
