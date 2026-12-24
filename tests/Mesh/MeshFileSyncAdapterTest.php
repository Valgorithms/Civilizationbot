<?php

declare(strict_types=1);

namespace Civ13\Tests\Mesh;

use Civ13\Mesh\MeshFileSyncAdapter;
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

final class MeshFileSyncAdapterTest extends TestCase
{
    private const TOKEN = 'cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().'/civ13-mesh-sync-'.bin2hex(random_bytes(8));
        mkdir($this->tempDir.'/root/front-door/SQL', 0700, true);
        mkdir($this->tempDir.'/outside', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testSyncsAdminsVerifiedAccessAndRecordsWithoutLeakingContent(): void
    {
        $loop = new StreamSelectLoop();
        $received = [];
        $client = $this->makeClient($loop, function (string $workloadId, array $body) use (&$received): array {
            $received[] = ['workload' => $workloadId, 'body' => $body];

            return ['ok' => 1, 'state' => 'updated', 'sha256' => $body['sha256']];
        });

        $adapter = new MeshFileSyncAdapter($client, $this->tempDir.'/root', 4096);

        $adminsBody = "exampleuser = Admin\n";
        $adminsReceipt = $this->await($loop, $adapter->syncAdmins($adminsBody));
        self::assertTrue($adminsReceipt['ok']);
        self::assertSame('updated', $adminsReceipt['state']);
        self::assertSame(MeshFileSyncAdapter::TARGET_ADMINS, $adminsReceipt['target']);
        self::assertSame(hash('sha256', $adminsBody), $adminsReceipt['sha256']);
        self::assertStringNotContainsString('exampleuser', json_encode($adminsReceipt, JSON_THROW_ON_ERROR));

        $accessBody = '{"records":[{"ss13":"exampleckey","discord":"100000000000000001"}]}';
        $accessReceipt = $this->await($loop, $adapter->syncVerifiedAccess($accessBody));
        self::assertTrue($accessReceipt['ok']);
        self::assertSame(MeshFileSyncAdapter::TARGET_VERIFIED_ACCESS, $accessReceipt['target']);
        self::assertStringNotContainsString('exampleckey', json_encode($accessReceipt, JSON_THROW_ON_ERROR));

        $recordBody = '{"karma":10}';
        $recordReceipt = $this->await($loop, $adapter->syncRecord('karma/exampleckey.json', $recordBody));
        self::assertTrue($recordReceipt['ok']);
        self::assertSame('records/karma/exampleckey.json', $recordReceipt['target']);

        self::assertSame('bsm.storage.sync', $received[0]['workload']);
        self::assertSame('front_door', $received[0]['body']['scope']);
        self::assertSame($adminsBody, base64_decode($received[0]['body']['content_base64'], true));
        self::assertSame('front_door', $received[1]['body']['scope']);
        self::assertSame('records', $received[2]['body']['scope']);
    }

    public function testSyncFileEnforcesRootAndSymlinkConfinement(): void
    {
        $loop = new StreamSelectLoop();
        $client = $this->makeClient($loop, static fn (string $w, array $body): array => [
            'ok' => true,
            'state' => 'synced',
            'sha256' => $body['sha256'],
        ]);

        // No allowedRoot -> refuses disk reads
        $noRoot = new MeshFileSyncAdapter($client, null, 4096);
        $validFile = $this->tempDir.'/root/front-door/SQL/admins.txt';
        file_put_contents($validFile, "tester = Moderator\n");
        try {
            $noRoot->syncFile(MeshFileSyncAdapter::TARGET_ADMINS, $validFile);
            self::fail('Expected allowedRoot requirement');
        } catch (\LogicException) {
            self::addToAssertionCount(1);
        }

        $adapter = new MeshFileSyncAdapter($client, $this->tempDir.'/root', 64);
        $ok = $this->await($loop, $adapter->syncFile(MeshFileSyncAdapter::TARGET_ADMINS, $validFile));
        self::assertTrue($ok['ok']);

        // Outside root rejected
        $outsideFile = $this->tempDir.'/outside/admins.txt';
        file_put_contents($outsideFile, "nope\n");
        try {
            $adapter->syncFile(MeshFileSyncAdapter::TARGET_ADMINS, $outsideFile);
            self::fail('Expected outside-root rejection');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }

        // Oversized file rejected
        $bigFile = $this->tempDir.'/root/front-door/SQL/big.txt';
        file_put_contents($bigFile, str_repeat('x', 128));
        try {
            $adapter->syncFile(MeshFileSyncAdapter::TARGET_ADMINS, $bigFile);
            self::fail('Expected oversized file rejection');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }

        // Symlinks rejected
        if (PHP_OS_FAMILY !== 'Windows') {
            $linkFile = $this->tempDir.'/root/front-door/SQL/link.txt';
            symlink($outsideFile, $linkFile);
            try {
                $adapter->syncFile(MeshFileSyncAdapter::TARGET_ADMINS, $linkFile);
                self::fail('Expected symlink file rejection');
            } catch (\RuntimeException) {
                self::addToAssertionCount(1);
            }

            $linkDir = $this->tempDir.'/root/linked-dir';
            symlink($this->tempDir.'/outside', $linkDir);
            try {
                $adapter->syncFile('records/linked.txt', $linkDir.'/admins.txt');
                self::fail('Expected symlink directory rejection');
            } catch (\RuntimeException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testRejectsDisallowedTargetsBadContentAndGuardSuperseded(): void
    {
        $loop = new StreamSelectLoop();
        $calls = 0;
        $client = $this->makeClient($loop, function (string $w, array $body) use (&$calls): array {
            ++$calls;

            return ['ok' => true, 'sha256' => $body['sha256']];
        });
        $adapter = new MeshFileSyncAdapter($client, $this->tempDir.'/root', 1024);

        foreach ([
            '',
            'other/SQL/admins.txt',
            'front_door/SQL/other.txt',
            'records/',
            'records/../front_door/SQL/admins.txt',
            'records/a\\b.json',
            'records/a/b/c/d/e.json',
            'records/.hidden',
        ] as $badTarget) {
            try {
                $adapter->syncBytes($badTarget, 'abc');
                self::fail('Expected target rejection for '.$badTarget);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        foreach (['{broken', '"scalar"', '123'] as $badJson) {
            try {
                $adapter->syncVerifiedAccess($badJson);
                self::fail('Expected JSON rejection for '.$badJson);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            $adapter->syncAdmins("bad\0bytes");
            self::fail('Expected NUL rejection');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $superseded = $this->await($loop, $adapter->syncAdmins("a\n", static fn (): bool => false));
        self::assertFalse($superseded['ok']);
        self::assertSame('superseded', $superseded['state']);
        self::assertSame(0, $calls);

        $throwingGuard = $this->await($loop, $adapter->syncAdmins("a\n", static function (): bool {
            throw new \RuntimeException('guard boom');
        }));
        self::assertSame('superseded', $throwingGuard['state']);
        self::assertSame(0, $calls);
    }

    public function testOfflineFallbackDigestMismatchAndRefusal(): void
    {
        $loop = new StreamSelectLoop();

        $unconfigured = new MeshFileSyncAdapter(null);
        $off = $this->await($loop, $unconfigured->syncAdmins("line\n"));
        self::assertFalse($off['ok']);
        self::assertTrue($off['fallback']);
        self::assertSame('offline', $off['state']);
        self::assertSame('mesh_unconfigured', $off['reason']);

        $offlineConnector = new class implements ConnectorInterface {
            public function connect($uri): PromiseInterface
            {
                return reject(new \RuntimeException('refused'));
            }
        };
        $offlineAdapter = new MeshFileSyncAdapter(new RigmeshIpcClient('127.0.0.1', 45125, self::TOKEN, $loop, $offlineConnector));
        $off2 = $this->await($loop, $offlineAdapter->syncRecord('karma/a.json', '{}'));
        self::assertTrue($off2['fallback']);
        self::assertSame('mesh_offline', $off2['reason']);

        $refusedAdapter = new MeshFileSyncAdapter($this->makeClient($loop, static fn (): array => [
            'ok' => 0,
            'error' => 'quota_exceeded',
        ]));
        $refused = $this->await($loop, $refusedAdapter->syncRecord('karma/a.json', '{}'));
        self::assertFalse($refused['ok']);
        self::assertFalse($refused['fallback']);
        self::assertSame('blocked', $refused['state']);
        self::assertSame('quota_exceeded', $refused['reason']);

        $badDigestAdapter = new MeshFileSyncAdapter($this->makeClient($loop, static fn (): array => [
            'ok' => true,
            'sha256' => str_repeat('0', 64),
        ]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(RigmeshIpcClient::ERROR_PROTOCOL);
        $this->await($loop, $badDigestAdapter->syncRecord('karma/a.json', '{}'));
    }

    /** @param \Closure(string, array): array $handler */
    private function makeClient(LoopInterface $loop, \Closure $handler): RigmeshIpcClient
    {
        $connector = new class($loop, $handler) implements ConnectorInterface {
            public function __construct(private readonly LoopInterface $loop, private readonly \Closure $handler) {}

            public function connect($uri): PromiseInterface
            {
                $conn = new class($this->loop, $this->handler) extends EventEmitter implements ConnectionInterface {
                    public function __construct(private readonly LoopInterface $loop, private readonly \Closure $handler) {}

                    public function write($data): bool
                    {
                        $buf = (string) $data;
                        $frame = RigmeshIpcClient::decodeFrames($buf)[0];
                        $body = json_decode($frame['payload'], true, 16, JSON_THROW_ON_ERROR);
                        $replyBody = json_encode(($this->handler)((string) $frame['header']['workload_id'], $body), JSON_THROW_ON_ERROR);
                        $reply = RigmeshIpcClient::encodeFrame(['ok' => true, 'executed_on' => 'rigmesh'], $replyBody);
                        $this->loop->futureTick(function () use ($reply): void {
                            $this->emit('data', [$reply]);
                        });

                        return true;
                    }
                    public function close(): void {}
                    public function end($data = null): void {}
                    public function isReadable(): bool { return true; }
                    public function isWritable(): bool { return true; }
                    public function pause(): void {}
                    public function resume(): void {}
                    public function pipe(WritableStreamInterface $dest, array $options = []) { return $dest; }
                    public function getRemoteAddress(): ?string { return null; }
                    public function getLocalAddress(): ?string { return null; }
                };

                return resolve($conn);
            }
        };

        return new RigmeshIpcClient('127.0.0.1', 45125, self::TOKEN, $loop, $connector, 2.0);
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
        self::assertTrue($done);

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
