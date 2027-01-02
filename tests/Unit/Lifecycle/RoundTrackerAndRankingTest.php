<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Lifecycle;

use Civ13\Civ13;
use Civ13\Core\JsonStateStore;
use Civ13\Exceptions\FileNotFoundException;
use Civ13\Lifecycle\RankingService;
use Civ13\Lifecycle\RoundTracker;
use Discord\Discord;
use Discord\Parts\Channel\Channel;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

final class RoundTrackerAndRankingTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/civ13-lifecycle-test-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir . '/SQL', 0700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempDir);
    }

    public function testRoundTrackerLifecycleRewindGuardAndLoginLogout(): void
    {
        $store = new JsonStateStore($this->tempDir, null, new Logger('test', [new NullHandler()]));
        $discord = new class extends Discord {
            public function __construct() {}
            public function __destruct() {}
            public function getChannel($channel_id): ?Channel
            {
                return (new \ReflectionClass(Channel::class))->newInstanceWithoutConstructor();
            }
        };

        $sentMessages = [];
        $vpnCounts = [];
        $ipMap = [
            '198.51.100.1' => ['proxy' => false, 'hosting' => false],
            '198.51.100.9' => ['proxy' => true, 'hosting' => false],
        ];
        $tracker = new RoundTracker(
            key: 'tdm',
            discord: $discord,
            logger: new Logger('test', [new NullHandler()]),
            varLoadFn: static fn (string $file): ?array => $store->load($file),
            varSaveFn: static fn (string $file, array $data): bool => $store->save($file, $data, true),
            isPermittedFn: static fn (string $ckey): bool => $ckey === 'trusted',
            getIpDataFn: static fn (string $ip): array => $ipMap[$ip] ?? [],
            staffBotChannelIdFn: static fn (): string => '100000000000000001',
            banVpnFn: static fn (string $ckey, string $duration): string => "VPN banned $ckey for $duration",
            sendMessageFn: static function (mixed $channel, string $content) use (&$sentMessages): PromiseInterface {
                $sentMessages[] = $content;

                return resolve(null);
            },
            nextVpnBanCountFn: static function (string $ckey) use (&$vpnCounts): int {
                $vpnCounts[$ckey] = ($vpnCounts[$ckey] ?? 0) + 1;

                return $vpnCounts[$ckey];
            },
        );

        $rounds = [];
        $currentRound = '';
        $tracker->loadInitial($rounds, $currentRound);
        self::assertSame([], $rounds);
        self::assertSame('', $currentRound);

        // Start round 1, then duplicate call for round 1 is idempotent.
        $tracker->logNewRound($rounds, $currentRound, 'round-1', '[12:00:00]');
        $tracker->logNewRound($rounds, $currentRound, 'round-1', '[12:01:00]');
        self::assertSame('round-1', $currentRound);
        self::assertNull($rounds['round-1']['end']);

        // Start round 2 -> closes round 1's end time.
        $tracker->logNewRound($rounds, $currentRound, 'round-2', '[13:00:00]');
        self::assertSame('round-2', $currentRound);
        self::assertNotNull($rounds['round-1']['end']);

        // Rewinding to historical round-1 must throw LogicException.
        try {
            $tracker->logNewRound($rounds, $currentRound, 'round-1', '[13:05:00]');
            self::fail('Expected LogicException on historical round rewind');
        } catch (\LogicException $e) {
            self::assertStringContainsString('Historical round', $e->getMessage());
        }

        // Player login & logout tracking + VPN check.
        $players = [];
        $tracker->logPlayerLogin(true, $players, $rounds, $currentRound, 'alice', '[13:10:00]', '198.51.100.1', 'cid1');
        $tracker->logPlayerLogin(true, $players, $rounds, $currentRound, 'vpner', '[13:11:00]', '198.51.100.9', 'cid2');
        $tracker->logPlayerLogin(true, $players, $rounds, $currentRound, 'trusted', '[13:12:00]', '198.51.100.9', 'cid3');

        self::assertSame(['alice', 'vpner', 'trusted'], array_values($players));
        self::assertSame(['VPN banned vpner for 2 minutes (Proxy)'], $sentMessages);

        // Escalate VPN ban after > 2 offenses.
        $tracker->logPlayerLogin(true, $players, $rounds, $currentRound, 'vpner', '[13:13:00]', '198.51.100.9', 'cid2');
        $tracker->logPlayerLogin(true, $players, $rounds, $currentRound, 'vpner', '[13:14:00]', '198.51.100.9', 'cid2');
        self::assertSame('VPN banned vpner for 3 days (Proxy)', end($sentMessages));

        $tracker->logPlayerLogout(true, $players, $rounds, $currentRound, 'alice', '[13:20:00]');
        self::assertNotContains('alice', $players);
        self::assertSame('[13:20:00]', $rounds[$currentRound]['players']['alice']['logout']);

        // Reload initial state sees active round as interrupted.
        $reloadedRounds = [];
        $reloadedCurrent = '';
        $tracker->loadInitial($reloadedRounds, $reloadedCurrent);
        self::assertSame('round-2', $reloadedCurrent);
        self::assertTrue($reloadedRounds['round-2']['interrupted']);

        self::assertCount(1, $tracker->getRounds($rounds, ['alice']));
        self::assertArrayHasKey('round-2', $tracker->getRounds($rounds, ['alice']));
        self::assertSame([], $tracker->getRound($rounds, 'nonexistent'));
    }

    public function testRankingServiceSortingAndEmptyRevocation(): void
    {
        $logger = new Logger('test', [new NullHandler()]);

        file_put_contents($this->tempDir . Civ13::awards, implode("\n", [
            'alice;2026-01-01;long service medal',
            'alice;2026-01-02;iron cross 2nd class',
            'bob;2026-01-02;iron cross 1st class',
            'charlie;2026-01-03;unknown medal',
        ]));

        $recalc = null;
        RankingService::recalculateRanking($this->tempDir)->then(static function () use (&$recalc): void {
            $recalc = true;
        });
        self::assertTrue($recalc);

        $rankingText = '';
        RankingService::getRanking($this->tempDir)->then(static function (string $text) use (&$rankingText): void {
            $rankingText = $text;
        });
        $lines = explode(PHP_EOL, $rankingText);
        self::assertStringContainsString('(1): `alice` with `5.5` points.', $lines[0]);
        self::assertStringContainsString('(2): `bob` with `3` points.', $lines[1]);
        self::assertStringContainsString('(3): `charlie` with `0` points.', $lines[2]);

        self::assertSame('`alice` has a total rank of `5.5`', RankingService::getRank($this->tempDir . Civ13::ranking_path, 'alice', $logger));
        self::assertSame('No medals found for ckey `nobody`.', RankingService::getRank($this->tempDir . Civ13::ranking_path, 'nobody', $logger));

        // Empty awards revokes/clears ranking output cleanly.
        file_put_contents($this->tempDir . Civ13::awards, '');
        RankingService::recalculateRanking($this->tempDir);
        $emptyRanking = null;
        RankingService::getRanking($this->tempDir)->then(static function (string $text) use (&$emptyRanking): void {
            $emptyRanking = $text;
        });
        self::assertSame('', $emptyRanking);

        // Sportsteam missing -> FileNotFoundException rejection.
        $rejected = null;
        RankingService::sportsteam($this->tempDir, $logger)->then(
            null,
            static function (\Throwable $e) use (&$rejected): void {
                $rejected = $e;
            }
        );
        self::assertInstanceOf(FileNotFoundException::class, $rejected);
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
