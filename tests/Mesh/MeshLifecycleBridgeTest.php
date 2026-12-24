<?php

declare(strict_types=1);

namespace Civ13\Tests\Mesh;

use Civ13\Mesh\MeshLifecycleBridge;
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

final class MeshLifecycleBridgeTest extends TestCase
{
    private const TOKEN = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    public function testUnconfiguredBridgeReturnsCleanOfflineFallbackSignal(): void
    {
        $loop = new StreamSelectLoop();
        $emptyDir = sys_get_temp_dir().'/civ13-mesh-lc-'.bin2hex(random_bytes(8));
        mkdir($emptyDir, 0700, true);
        try {
            $bridge = MeshLifecycleBridge::fromStateDir($emptyDir, 'nomads_main', $loop);
            self::assertFalse($bridge->isConfigured());

            $snap = $this->await($loop, $bridge->panelSnapshot());
            self::assertFalse($snap['ok']);
            self::assertFalse($snap['available']);
            self::assertTrue($snap['fallback']);
            self::assertSame('mesh_unconfigured', $snap['reason']);
            self::assertSame('bsm.panel.snapshot', $snap['op']);

            $res = $this->await($loop, $bridge->wake('nomads_main'));
            self::assertFalse($res['ok']);
            self::assertTrue($res['fallback']);
            self::assertSame('mesh_unconfigured', $res['reason']);
            self::assertSame('bsm.panel.action', $res['op']);
            self::assertSame('wake', $res['action']);
            self::assertSame('nomads_main', $res['region_id']);
        } finally {
            @rmdir($emptyDir);
        }
    }

    public function testRoutesAllAllowlistedVerbsAndPreservesAcceptedVsReady(): void
    {
        $loop = new StreamSelectLoop();
        $sent = [];
        $client = $this->makeClient($loop, function (string $workloadId, array $body) use (&$sent): array {
            $sent[] = ['workload' => $workloadId, 'body' => $body];
            if ($workloadId === 'bsm.panel.snapshot') {
                return ['ok' => 1, 'regions' => ['nomads_main' => ['state' => 'asleep']]];
            }

            return [
                'ok' => 1, // BYOND numeric truthy
                'accepted' => 1,
                'ready' => 0,
                'operation' => 'op-001',
                'state' => 'starting',
            ];
        });

        $bridge = new MeshLifecycleBridge($client, 'nomads_main');
        self::assertTrue($bridge->isConfigured());

        $snap = $this->await($loop, $bridge->panelSnapshot());
        self::assertTrue($snap['ok']);
        self::assertFalse($snap['fallback']);
        self::assertSame('asleep', $snap['snapshot']['regions']['nomads_main']['state']);

        $status = $this->await($loop, $bridge->status());
        self::assertTrue($status['ok']);
        self::assertSame('bsm.panel.snapshot', $status['op']);

        foreach (['start', 'stop', 'restart', 'wake'] as $verb) {
            $res = $this->await($loop, $bridge->{$verb}('tdm_1'));
            self::assertTrue($res['ok']);
            self::assertTrue($res['available']);
            self::assertFalse($res['fallback']);
            self::assertTrue($res['accepted']);
            self::assertFalse($res['ready']);
            self::assertSame($verb, $res['action']);
            self::assertSame('tdm_1', $res['region_id']);
            self::assertSame('op-001', $res['operation']);
        }

        self::assertSame('bsm.panel.snapshot', $sent[0]['workload']);
        self::assertSame('bsm.panel.snapshot', $sent[1]['workload']);
        self::assertSame('bsm.panel.action', $sent[2]['workload']);
        self::assertSame('start', $sent[2]['body']['action']);
        self::assertSame('tdm_1', $sent[2]['body']['region_id']);
        self::assertSame('wake', $sent[5]['body']['action']);
    }

    public function testRejectsDisallowedVerbsAndInvalidRegionIds(): void
    {
        $loop = new StreamSelectLoop();
        $bridge = new MeshLifecycleBridge(null);

        foreach (['kill', 'update', 'shell', 'exec', 'rm -rf /', ''] as $badVerb) {
            try {
                $bridge->action($badVerb, 'nomads_main');
                self::fail('Expected verb rejection for '.$badVerb);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        foreach (['../evil', 'UPPER', 'bad region', 'a;id', '', str_repeat('a', 33)] as $badRegion) {
            try {
                $bridge->start($badRegion);
                self::fail('Expected region_id rejection for '.$badRegion);
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }

        $this->expectException(\InvalidArgumentException::class);
        $bridge->status();
    }

    public function testHandlesOfflineFallbackRefusalAndRemoteProtocolErrors(): void
    {
        $loop = new StreamSelectLoop();

        $offlineConnector = new class implements ConnectorInterface {
            public function connect($uri): PromiseInterface
            {
                return reject(new \RuntimeException('ECONNREFUSED'));
            }
        };
        $offlineBridge = new MeshLifecycleBridge(new RigmeshIpcClient('127.0.0.1', 45124, self::TOKEN, $loop, $offlineConnector));
        $fallback = $this->await($loop, $offlineBridge->restart('nomads_main'));
        self::assertFalse($fallback['ok']);
        self::assertFalse($fallback['available']);
        self::assertTrue($fallback['fallback']);
        self::assertSame('mesh_offline', $fallback['reason']);

        $refusedBridge = new MeshLifecycleBridge($this->makeClient($loop, static fn (): array => [
            'ok' => 0,
            'refused' => 'region busy',
        ]));
        $refused = $this->await($loop, $refusedBridge->stop('nomads_main'));
        self::assertFalse($refused['ok']);
        self::assertTrue($refused['available']);
        self::assertFalse($refused['fallback']);
        self::assertSame('remote_refused', $refused['reason']);
        self::assertSame('region busy', $refused['error']);

        // Remote IPC error is NOT masked as offline fallback.
        $errConnector = new class($loop) implements ConnectorInterface {
            public function __construct(private readonly LoopInterface $loop) {}

            public function connect($uri): PromiseInterface
            {
                $conn = new class($this->loop) extends EventEmitter implements ConnectionInterface {
                    public function __construct(private readonly LoopInterface $loop) {}
                    public function write($data): bool
                    {
                        $this->loop->futureTick(function (): void {
                            $this->emit('data', [RigmeshIpcClient::encodeFrame(['error' => 'unauthorized'])]);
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
        $errBridge = new MeshLifecycleBridge(new RigmeshIpcClient('127.0.0.1', 45124, self::TOKEN, $loop, $errConnector));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(RigmeshIpcClient::ERROR_REMOTE);
        $this->await($loop, $errBridge->start('nomads_main'));
    }

    public function testSourceContainsNoShellExecutionCalls(): void
    {
        $source = (string) file_get_contents(__DIR__.'/../../src/Civ13/Mesh/MeshLifecycleBridge.php');
        self::assertSame(0, preg_match('/\b(exec|shell_exec|proc_open|passthru|system|popen)\s*\(/', $source));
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

        return new RigmeshIpcClient('127.0.0.1', 45124, self::TOKEN, $loop, $connector, 2.0);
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
}
