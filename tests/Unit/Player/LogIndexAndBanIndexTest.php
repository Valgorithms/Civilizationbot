<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Player;

use Civ13\Player\BanIndex;
use Civ13\Player\LogIndex;
use Discord\Helpers\Collection;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class LogIndexAndBanIndexTest extends TestCase
{
    private string $tempDir;
    private string $serverDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/civ13-logban-test-' . bin2hex(random_bytes(8));
        $this->serverDir = $this->tempDir . '/tdm';
        mkdir($this->serverDir . '/SQL', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testLogIndexSinglePassParseCollectionsAndCkeyMap(): void
    {
        $playerlogsPath = $this->serverDir . LogIndex::PLAYERLOGS_REL;
        $bansPath = $this->serverDir . LogIndex::BANS_REL;

        file_put_contents($playerlogsPath, implode('|', [
            'alice;203.0.113.10;1001;u1;2026-01-01',
            'bob;127.0.0.1;1002;u2;2026-01-02',
            'malformed;onlythree;fields',
            'alice;203.0.113.11;1003;u3;2026-01-03',
        ]));
        file_put_contents($bansPath, implode('|||', [
            'Server;None;b1;Griefing;admin1;2026-01-02;1700000000;999 years;badguy;2001;198.51.100.5',
            'Job;Medic;b2;Bad medic;admin1;2026-01-03;1700000100;7 days;jobguy;2002;198.51.100.6',
            'incomplete;row',
        ]));

        $index = new LogIndex(new NullLogger());

        self::assertTrue($index->hasCkey([$this->serverDir], 'alice'));
        self::assertTrue($index->hasCkey([$this->serverDir], 'bob'));
        self::assertFalse($index->hasCkey([$this->serverDir], 'unknown'));
        self::assertFalse($index->hasCkey([$this->serverDir], ''));

        $map = $index->playerlogMapByCkey($playerlogsPath);
        self::assertSame(['cid' => '1003', 'ip' => '203.0.113.11'], $map['alice']);
        self::assertSame(['cid' => '1002', 'ip' => '127.0.0.1'], $map['bob']);

        $playerCol = new Collection([], 'increment');
        $increment = 0;
        $index->playerlogsToCollection([$this->serverDir], $playerCol, $increment);
        self::assertSame(3, $increment);
        self::assertSame(3, $playerCol->count());

        $banCol = new Collection([], 'increment');
        $index->bansToCollection([$this->serverDir], $banCol);
        self::assertSame(2, $banCol->count());

        $merged = $index->getMergedIndex([$this->serverDir]);
        self::assertArrayHasKey('badguy', $merged['permabannedCkeys']);
        self::assertArrayNotHasKey('jobguy', $merged['permabannedCkeys']);
        self::assertArrayHasKey('jobguy', $merged['bannedCkeys']);
        // Loopback IP must not be indexed under playerByIp.
        self::assertArrayNotHasKey('127.0.0.1', $merged['playerByIp']);
        self::assertArrayHasKey('203.0.113.10', $merged['playerByIp']);
    }

    public function testLogIndexCacheHitAndInvalidationOnSizeOrMtimeChange(): void
    {
        $playerlogsPath = $this->serverDir . LogIndex::PLAYERLOGS_REL;
        file_put_contents($playerlogsPath, "alice;203.0.113.10;1001;u1;2026-01-01\n");

        $index = new LogIndex(new NullLogger());
        self::assertTrue($index->hasCkey([$this->serverDir], 'alice'));
        self::assertFalse($index->hasCkey([$this->serverDir], 'charlie'));

        // Append new entry -> size changes, triggering cache invalidation automatically.
        file_put_contents($playerlogsPath, "alice;203.0.113.10;1001;u1;2026-01-01|charlie;203.0.113.20;1009;u9;2026-01-04\n");
        self::assertTrue($index->hasCkey([$this->serverDir], 'charlie'));

        // Same-length replacement with explicitly bumped mtime must also invalidate.
        $sameLen = "diana__;203.0.113.10;1001;u1;2026-01-01|charlie;203.0.113.20;1009;u9;2026-01-04\n";
        $oldMtime = (int) filemtime($playerlogsPath);
        file_put_contents($playerlogsPath, $sameLen);
        touch($playerlogsPath, $oldMtime + 5);
        self::assertTrue($index->hasCkey([$this->serverDir], 'diana__'));
        self::assertFalse($index->hasCkey([$this->serverDir], 'alice'));

        // Missing directory returns safely without throwing.
        self::assertFalse($index->hasCkey([$this->tempDir . '/missing'], 'diana__'));
    }

    public function testIsCkeyinfoIpFiltering(): void
    {
        self::assertFalse(LogIndex::isCkeyinfoIp(null));
        self::assertFalse(LogIndex::isCkeyinfoIp(''));
        self::assertFalse(LogIndex::isCkeyinfoIp('not-an-ip'));
        self::assertFalse(LogIndex::isCkeyinfoIp('127.0.0.1'));
        self::assertFalse(LogIndex::isCkeyinfoIp('127.10.20.30'));
        self::assertFalse(LogIndex::isCkeyinfoIp('::1'));
        self::assertFalse(LogIndex::isCkeyinfoIp('::ffff:127.0.0.1'));
        self::assertTrue(LogIndex::isCkeyinfoIp('8.8.8.8'));
        self::assertTrue(LogIndex::isCkeyinfoIp('2001:db8::1'));
    }

    public function testBanIndexLookupPermabanCacheAndRemoveCkey(): void
    {
        $bansPath = $this->serverDir . LogIndex::BANS_REL;
        file_put_contents($bansPath, implode("\n", [
            'Server;None;1;Perma;admin;2026-01-01;1700000000;999 years;permabanuser;111;198.51.100.1|||',
            'Server;None;2;Temp;admin;2026-01-01;1700000000;3 days;tempbanuser;222;198.51.100.2|||',
            'Job;Security;3;Jobban;admin;2026-01-01;1700000000;999 years;jobonlyuser;333;198.51.100.3|||',
        ]));

        $banIndex = new BanIndex(new NullLogger());

        self::assertTrue($banIndex->isBanned($bansPath, 'permabanuser'));
        self::assertTrue($banIndex->isPermabanned($bansPath, 'permabanuser'));

        self::assertTrue($banIndex->isBanned($bansPath, 'tempbanuser'));
        self::assertFalse($banIndex->isPermabanned($bansPath, 'tempbanuser'));

        self::assertTrue($banIndex->isBanned($bansPath, 'jobonlyuser'));
        self::assertFalse($banIndex->isPermabanned($bansPath, 'jobonlyuser'));

        self::assertFalse($banIndex->isBanned($bansPath, 'cleanuser'));
        self::assertFalse($banIndex->isBanned($bansPath, ''));

        // Removing a ckey evicts it from the in-memory cache immediately.
        $banIndex->removeCkey($bansPath, 'permabanuser');
        self::assertFalse($banIndex->isBanned($bansPath, 'permabanuser', true));
        self::assertFalse($banIndex->isPermabanned($bansPath, 'permabanuser', true));

        // Invalidate forces re-read from disk.
        $banIndex->invalidate($bansPath);
        self::assertTrue($banIndex->isPermabanned($bansPath, 'permabanuser', true));

        self::assertFalse($banIndex->isBanned($this->tempDir . '/missing.txt', 'permabanuser'));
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
