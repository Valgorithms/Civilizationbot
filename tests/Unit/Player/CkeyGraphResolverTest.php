<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Player;

use Civ13\Player\CkeyGraphResolver;
use Civ13\Player\LogIndex;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CkeyGraphResolverTest extends TestCase
{
    private string $tempDir;
    private string $serverDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/civ13-ckeygraph-test-' . bin2hex(random_bytes(8));
        $this->serverDir = $this->tempDir . '/tdm';
        mkdir($this->serverDir . '/SQL', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testResolvesMultiHopAltClusterAndFiltersLoopbackIps(): void
    {
        // Graph:
        // alice --(IP1)--> bob --(CID2)--> carol --(IP3)--> dave (banned)
        // frank shares 127.0.0.1 with alice (must NOT link)
        // eve is completely disconnected
        file_put_contents($this->serverDir . LogIndex::PLAYERLOGS_REL, implode('|', [
            'alice;203.0.113.1;cid1;u1;2026-01-01',
            'alice;127.0.0.1;cid1;u1;2026-01-01',
            'frank;127.0.0.1;cid99;u99;2026-01-01',
            'bob;203.0.113.1;cid2;u2;2026-01-02',
            'carol;203.0.113.3;cid2;u3;2026-01-03',
            'dave;203.0.113.3;cid4;u4;2026-01-04',
            'eve;198.51.100.99;cid9;u9;2026-01-05',
        ]));
        file_put_contents($this->serverDir . LogIndex::BANS_REL, implode('|||', [
            'Server;None;b1;Alt evasion;admin;2026-01-04;1700000000;30 days;dave;cid4;203.0.113.3',
        ]));

        $logIndex = new LogIndex(new NullLogger());
        $resolver = new CkeyGraphResolver($logIndex);
        $merged = $logIndex->getMergedIndex([$this->serverDir]);

        $bancheck = static fn (string $ckey): bool => $ckey === 'dave';

        $info = $resolver->resolve('Alice_One', $merged, null, $bancheck);
        // sanitizeInput strips '_' -> 'aliceone'; test exact 'alice' next.
        self::assertSame(['aliceone'], $info['ckeys']);

        $cluster = $resolver->resolve('alice', $merged, null, $bancheck);
        sort($cluster['ckeys']);
        self::assertSame(['alice', 'bob', 'carol', 'dave'], $cluster['ckeys']);
        self::assertNotContains('127.0.0.1', $cluster['ips']);
        self::assertContains('203.0.113.1', $cluster['ips']);
        self::assertContains('203.0.113.3', $cluster['ips']);
        self::assertContains('cid1', $cluster['cids']);
        self::assertContains('cid4', $cluster['cids']);
        self::assertFalse($cluster['banned']);
        self::assertTrue($cluster['altbanned']);
        self::assertFalse($cluster['verified']);
        self::assertFalse($cluster['verification_unavailable']);

        $daveCluster = $resolver->resolve('dave', $merged, null, $bancheck);
        self::assertTrue($daveCluster['banned']);
        self::assertFalse($daveCluster['altbanned']);
    }

    public function testEmptyAndMissingLogsReturnCleanDefaults(): void
    {
        $logIndex = new LogIndex(new NullLogger());
        $resolver = new CkeyGraphResolver($logIndex);
        $merged = $logIndex->getMergedIndex([$this->tempDir . '/missing']);

        $res = $resolver->resolve('nobody', $merged, null, static fn (): bool => false);
        self::assertSame(['nobody'], $res['ckeys']);
        self::assertSame([], $res['ips']);
        self::assertSame([], $res['cids']);
        self::assertFalse($res['banned']);
        self::assertFalse($res['altbanned']);

        $blank = $resolver->resolve('   ', $merged, null, static fn (): bool => false);
        self::assertSame([], $blank['ckeys']);
    }

    public function testInitialCollectionsDeduplicateBanRows(): void
    {
        $banRow = [
            'uid' => 'b1', 'ckey' => 'alice', 'cid' => 'cid1', 'ip' => '203.0.113.1',
            'date' => '2026-01-01', 'timestamp' => '1700000000', 'reason' => 'Test',
        ];
        $index = LogIndex::indexFromIterables(
            [['ckey' => 'alice', 'ip' => '203.0.113.1', 'cid' => 'cid1', 'uid' => 'u1', 'date' => '2026-01-01']],
            [$banRow]
        );

        $resolver = new CkeyGraphResolver(new LogIndex(new NullLogger()));
        $cols = $resolver->initialCollections('alice', $index);

        // Matched by ckey, ip, AND cid -> must appear only once in bans collection.
        self::assertSame(1, $cols['playerlogs']->count());
        self::assertSame(1, $cols['bans']->count());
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
