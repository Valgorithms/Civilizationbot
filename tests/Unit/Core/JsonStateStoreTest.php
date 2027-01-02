<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Core;

use Civ13\Core\JsonStateStore;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use React\EventLoop\StreamSelectLoop;

final class JsonStateStoreTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/civ13-json-state-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testImmediateFlushWritesAtomicallyAndReloads(): void
    {
        $loop = new StreamSelectLoop();
        $store = new JsonStateStore($this->tempDir, $loop, new NullLogger(), 0.5);

        $payload = ['alice' => ['warnings' => 2, 'reason' => 'toxic']];
        self::assertTrue($store->save('warnings.json', $payload, true));
        self::assertSame(0, $store->pendingCount());
        self::assertFileExists($this->tempDir . '/warnings.json');

        $reloaded = new JsonStateStore($this->tempDir, null, new NullLogger());
        self::assertSame($payload, $reloaded->load('warnings.json'));
    }

    public function testCoalescedTimerFlushDefersDiskWriteUntilLoopRuns(): void
    {
        $loop = new StreamSelectLoop();
        $store = new JsonStateStore($this->tempDir, $loop, new NullLogger(), 0.02);

        self::assertTrue($store->save('ages.json', ['alice' => '2020-01-01'], false));
        self::assertSame(1, $store->pendingCount());
        self::assertFileDoesNotExist($this->tempDir . '/ages.json');

        // Second write to the same key coalesces in memory before the timer fires.
        self::assertTrue($store->save('ages.json', ['alice' => '2020-01-01', 'bob' => '2021-05-06'], false));
        self::assertSame(1, $store->pendingCount());
        self::assertSame(['alice' => '2020-01-01', 'bob' => '2021-05-06'], $store->load('ages.json'));

        $loop->run();

        self::assertSame(0, $store->pendingCount());
        self::assertFileExists($this->tempDir . '/ages.json');

        $reloaded = new JsonStateStore($this->tempDir, null, new NullLogger());
        self::assertSame(['alice' => '2020-01-01', 'bob' => '2021-05-06'], $reloaded->load('ages.json'));
    }

    public function testFlushSingleAndFlushAllPersistPendingEntries(): void
    {
        $loop = new StreamSelectLoop();
        $store = new JsonStateStore($this->tempDir, $loop, new NullLogger(), 5.0);

        $store->save('one.json', ['k' => 1], false);
        $store->save('two.json', ['k' => 2], false);
        self::assertSame(2, $store->pendingCount());

        self::assertTrue($store->flush('one.json'));
        self::assertSame(1, $store->pendingCount());
        self::assertFileExists($this->tempDir . '/one.json');
        self::assertFileDoesNotExist($this->tempDir . '/two.json');

        $store->flushAll();
        self::assertSame(0, $store->pendingCount());
        self::assertFileExists($this->tempDir . '/two.json');
        // Timer was cancelled by flushAll(), so loop->run() returns immediately without blocking 5s.
        $start = hrtime(true);
        $loop->run();
        self::assertLessThan(500_000_000, hrtime(true) - $start);
    }

    public function testLoadAllInitializesMissingFilesWithoutOverwritingCorruptJson(): void
    {
        file_put_contents($this->tempDir . '/corrupt.json', '{not-valid-json');
        $store = new JsonStateStore($this->tempDir, null, new NullLogger());

        $loaded = $store->loadAll([
            'fresh' => 'fresh.json',
            'corrupt' => 'corrupt.json',
        ]);

        self::assertSame([], $loaded['fresh']);
        self::assertSame([], $loaded['corrupt']);
        self::assertFileExists($this->tempDir . '/fresh.json');
        self::assertSame('{not-valid-json', file_get_contents($this->tempDir . '/corrupt.json'));
    }

    public function testEmptyFilenameReturnsFalseAndNullSafely(): void
    {
        $store = new JsonStateStore($this->tempDir, null, new NullLogger());

        self::assertFalse($store->save('', ['a' => 1], true));
        self::assertNull($store->load(''));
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
