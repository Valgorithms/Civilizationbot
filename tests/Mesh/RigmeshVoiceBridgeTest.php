<?php

declare(strict_types=1);

namespace Civ13\Tests\Mesh;

use Civ13\Mesh\RigmeshIpcClient;
use Civ13\Mesh\RigmeshVoiceBridge;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Socket\ConnectionInterface;
use React\Socket\SocketServer;

final class RigmeshVoiceBridgeTest extends TestCase
{
    public function testUnconfiguredBridgeReportsFallbackWithoutBlocking(): void
    {
        $bridge = new RigmeshVoiceBridge(null);
        self::assertFalse($bridge->isConfigured());
        self::assertNull($bridge->voiceUrl());

        $result = null;
        $bridge->syncRoster('tdm', [], [], 1)->then(static function (array $r) use (&$result): void {
            $result = $r;
        });

        self::assertIsArray($result);
        self::assertFalse($result['ok']);
        self::assertTrue($result['fallback']);
        self::assertSame('mesh_unconfigured', $result['reason']);
    }

    public function testRejectsInvalidTransportMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RigmeshVoiceBridge(null, null, 'invalid');
    }

    public function testBridgeSendsVoiceRouterIpcOpsAndParsesReplies(): void
    {
        $loop = new StreamSelectLoop();
        $token = str_repeat('a', 64);
        $receivedOps = [];

        $server = new SocketServer('127.0.0.1:0', [], $loop);
        $uri = (string) $server->getAddress();
        $port = (int) parse_url($uri, PHP_URL_PORT);

        $server->on('connection', static function (ConnectionInterface $conn) use (&$receivedOps): void {
            $buf = '';
            $conn->on('data', static function (string $chunk) use (&$buf, &$receivedOps, $conn): void {
                $buf .= $chunk;
                if (strlen($buf) < 12) {
                    return;
                }
                $hdr = unpack('a4magic/Nhline/Nplen', substr($buf, 0, 12));
                $hline = (int) $hdr['hline'];
                $plen = (int) $hdr['plen'];
                if (strlen($buf) < 12 + $hline + $plen) {
                    return;
                }
                $req = json_decode(substr($buf, 12, $hline), true, 16, JSON_THROW_ON_ERROR);
                $receivedOps[] = $req['op'];
                $replyHeader = json_encode(['ok' => true, 'op' => $req['op'], 'revoked' => true], JSON_THROW_ON_ERROR);
                $conn->end('RM01'.pack('NN', strlen($replyHeader), 0).$replyHeader);
            });
        });

        $client = new RigmeshIpcClient('127.0.0.1', $port, $token, $loop);
        $bridge = new RigmeshVoiceBridge($client, 'tcp://127.0.0.1:49200', RigmeshVoiceBridge::TRANSPORT_HYBRID);

        self::assertTrue($bridge->isConfigured());
        self::assertSame('tcp://127.0.0.1:49200', $bridge->voiceUrl());
        self::assertSame('hybrid', $bridge->transportMode());

        $outcomes = [];
        $bridge->syncRoster('tdm', [['ckey' => 'alice', 'user_id' => '1001']], [], 1)->then(static function (array $r) use (&$outcomes): void {
            $outcomes['roster'] = $r;
        });
        $bridge->grantSession('tdm', 'alice', '1001', str_repeat('s', 32), 120)->then(static function (array $r) use (&$outcomes): void {
            $outcomes['grant'] = $r;
        });
        $bridge->revokeMember('tdm', '1001')->then(static function (array $r) use (&$outcomes): void {
            $outcomes['revoke'] = $r;
        });
        $bridge->status()->then(static function (array $r) use (&$outcomes): void {
            $outcomes['status'] = $r;
        });

        $loop->addTimer(0.4, static function () use ($loop, $server): void {
            $server->close();
            $loop->stop();
        });
        $loop->run();

        self::assertCount(4, $outcomes);
        foreach (['roster', 'grant', 'revoke', 'status'] as $k) {
            self::assertTrue($outcomes[$k]['ok'] ?? false, "Expected {$k} ok=true");
        }
        sort($receivedOps);
        self::assertSame([
            'voice_router_grant',
            'voice_router_revoke',
            'voice_router_roster',
            'voice_router_status',
        ], $receivedOps);
    }
}
