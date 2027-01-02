<?php

declare(strict_types=1);

use Civ13\Benchmarks\BenchmarkHarness;
use Civ13\Civ13;
use Civ13\Server\FileRelay;
use Civ13\Server\Ipc;

use function React\Promise\resolve;

return static function (): array {
    $tempDir = BenchmarkHarness::createTempDir('civ13-bench-relay');
    try {
        $civ13 = BenchmarkHarness::createBaseCiv13($tempDir);
        $serverDir = $tempDir . DIRECTORY_SEPARATOR . 'server1';
        $gs = BenchmarkHarness::createGameServer($civ13, 'nomads', 'Nomads', $serverDir);

        $stateDir = $tempDir . DIRECTORY_SEPARATOR . 'relay-state';
        mkdir($stateDir, 0700, true);
        $relayLog = $tempDir . DIRECTORY_SEPARATOR . 'game_ooc.log';
        $ipcPath = $serverDir . Civ13::discord2ooc;

        // Pre-generate 1,000 lines (200 bytes each) to tail in batches of 50 (20 batches)
        $linePayload = str_repeat('A', 180);
        $chatBatches = [];
        for ($b = 0; $b < 20; $b++) {
            $batch = '';
            for ($l = 0; $l < 50; $l++) {
                $idx = str_pad((string) ($b * 50 + $l), 4, '0', STR_PAD_LEFT);
                $batch .= "[12:00:00] OOC: player{$idx}: {$linePayload}\n";
            }
            $chatBatches[] = $batch;
        }

        // Pre-populate 500 bans (200 incomplete with 0;0) and 2,000 playerlogs for banlog_update()
        $banRows = [];
        for ($i = 0; $i < 500; $i++) {
            $ckey = "bantarget{$i}";
            if ($i < 200) {
                $banRows[] = "Server;NONE;{$i};Reason {$i};admin;2026-01-01 12.00.00;1767268800;1440 minutes;{$ckey};0;0|||";
            } else {
                $ip = '198.51.' . (($i >> 8) & 255) . '.' . ($i & 255);
                $cid = (string) (500000 + $i);
                $banRows[] = "Server;NONE;{$i};Reason {$i};admin;2026-01-01 12.00.00;1767268800;1440 minutes;{$ckey};{$cid};{$ip}|||";
            }
        }
        $playerRows = [];
        for ($i = 0; $i < 2000; $i++) {
            $ckey = $i < 500 ? "bantarget{$i}" : "otherplayer{$i}";
            $ip = '203.0.' . (($i >> 8) & 255) . '.' . ($i & 255);
            $cid = (string) (900000 + $i);
            $playerRows[] = "{$ckey};{$ip};{$cid};{$i};2026-01-01";
        }
        file_put_contents($serverDir . Civ13::bans, implode(PHP_EOL, $banRows) . PHP_EOL);
        file_put_contents($serverDir . Civ13::playerlogs, implode('|', $playerRows) . '|');

        // Sub-operation 1: FileRelay tailing 1,000 lines across 20 batches
        file_put_contents($relayLog, '');
        $relay = new FileRelay($stateDir);
        $relayedCount = 0;
        $send = static function (string $line) use (&$relayedCount): \React\Promise\PromiseInterface {
            $relayedCount++;

            return resolve(null);
        };

        $relayBatchLatencies = [];
        $ipcLatencies = [];
        $banlogLatencies = [];

        gc_collect_cycles();
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $memBefore = memory_get_usage(false);
        $peakBefore = memory_get_peak_usage(false);
        $totalStart = hrtime(true);

        // 1. 20 FileRelay batches (1,000 lines total, draining max 32 lines per relay() call)
        foreach ($chatBatches as $batch) {
            file_put_contents($relayLog, $batch, FILE_APPEND);
            $before = $relayedCount;
            $t0 = hrtime(true);
            $relay->relay($relayLog, $send);
            $relayBatchLatencies[] = hrtime(true) - $t0;
        }
        $drainGuard = 0;
        while ($relayedCount < 1000 && $drainGuard++ < 50) {
            $t0 = hrtime(true);
            $relay->relay($relayLog, $send);
            $relayBatchLatencies[] = hrtime(true) - $t0;
        }

        // 2. 200 Ipc::append calls
        for ($i = 0; $i < 200; $i++) {
            $t0 = hrtime(true);
            $ok = Ipc::append($ipcPath, ["sender{$i}", "Benchmark OOC message line {$i}"]);
            $ipcLatencies[] = hrtime(true) - $t0;
            BenchmarkHarness::assertTrue($ok === true, "Ipc::append failed on {$i}");
        }

        // 3. GameServer::banlog_update(null) over 500 bans x 2,000 playerlogs
        $t0 = hrtime(true);
        $banlogPromise = $gs->banlog_update();
        $banlogLatencies[] = hrtime(true) - $t0;
        $banlogResult = '';
        $banlogPromise->then(static function ($val) use (&$banlogResult): void {
            $banlogResult = (string) $val;
        });

        $totalNs = hrtime(true) - $totalStart;
        $memAfter = memory_get_usage(false);
        $peakAfter = memory_get_peak_usage(false);

        // Parity assertions
        BenchmarkHarness::assertTrue($relayedCount === 1000, "Expected 1000 relayed lines, got {$relayedCount}");
        $ipcLines = array_filter(explode("\n", (string) file_get_contents($ipcPath)), static fn (string $l): bool => $l !== '');
        BenchmarkHarness::assertTrue(count($ipcLines) === 200, 'Expected 200 IPC lines, got ' . count($ipcLines));
        BenchmarkHarness::assertTrue(! str_contains($banlogResult, ';0;0|||'), 'Incomplete 0;0 bans remained after banlog_update()');
        BenchmarkHarness::assertTrue(str_contains($banlogResult, 'bantarget0;900000;203.0.0.0|||'), 'bantarget0 was not backfilled with expected CID/IP');

        $allNs = array_merge($relayBatchLatencies, $ipcLatencies, $banlogLatencies);
        $allMs = array_map(static fn (int $ns): float => $ns / 1_000_000.0, $allNs);
        sort($allMs);
        $count = count($allMs);
        $pct = static function (array $sorted, float $p) use ($count): float {
            $idx = ($count - 1) * $p;
            $lo = (int) floor($idx);
            $hi = (int) ceil($idx);

            return $lo === $hi ? $sorted[$lo] : $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($idx - $lo);
        };
        $elapsedMs = $totalNs / 1_000_000.0;
        $totalOps = 1000 + 200 + 1;

        return [
            'name' => 'bench_file_relay_and_ipc',
            'iterations' => $count,
            'ops_per_call' => 1,
            'total_ops' => $totalOps,
            'elapsed_ms' => round($elapsedMs, 4),
            'throughput_ops_per_sec' => round($totalOps / ($elapsedMs / 1000.0), 2),
            'latency_ms' => [
                'mean' => round(array_sum($allMs) / $count, 4),
                'p50' => round($pct($allMs, 0.50), 4),
                'p95' => round($pct($allMs, 0.95), 4),
                'p99' => round($pct($allMs, 0.99), 4),
                'min' => round($allMs[0], 4),
                'max' => round($allMs[$count - 1], 4),
            ],
            'memory' => [
                'delta_bytes' => $memAfter - $memBefore,
                'peak_delta_bytes' => max(0, $peakAfter - $peakBefore),
                'peak_bytes' => $peakAfter,
            ],
            'assertions' => [
                'relayed_lines' => $relayedCount,
                'ipc_lines' => count($ipcLines),
                'banlog_backfilled' => true,
            ],
            'extra' => [
                'banlog_update_ms' => round($banlogLatencies[0] / 1_000_000.0, 4),
                'relay_20_batches_ms' => round(array_sum($relayBatchLatencies) / 1_000_000.0, 4),
                'ipc_200_appends_ms' => round(array_sum($ipcLatencies) / 1_000_000.0, 4),
            ],
        ];
    } finally {
        BenchmarkHarness::removeDir($tempDir);
    }
};
