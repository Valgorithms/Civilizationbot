<?php

declare(strict_types=1);

use Civ13\Benchmarks\BenchmarkHarness;
use Civ13\Verifier;
use React\EventLoop\StreamSelectLoop;

return static function (string $targetDir): array {
    $tempDir = BenchmarkHarness::createTempDir('civ13-bench-loop');
    $responderScript = __DIR__ . '/../support/loopback_responder.php';
    $autoloadPath = $targetDir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

    $proc = proc_open(
        [PHP_BINARY, $responderScript, $autoloadPath, '50'],
        [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes,
        $targetDir,
        null,
        ['bypass_shell' => true]
    );
    if (! is_resource($proc)) {
        throw new \RuntimeException('Failed to start loopback responder');
    }

    try {
        $line = fgets($pipes[1]);
        if (! is_string($line) || ! preg_match('/^PORT:(\d+)/', trim($line), $m)) {
            $err = stream_get_contents($pipes[2]);
            throw new \RuntimeException('Loopback responder failed to bind: ' . $err);
        }
        $port = (int) $m[1];
        $url = "http://127.0.0.1:{$port}/verified";

        $loop = new StreamSelectLoop();
        $civ13 = BenchmarkHarness::createBaseCiv13($tempDir);
        $civ13->loop = $loop;

        $verifier = BenchmarkHarness::inert(Verifier::class);
        $verifier->civ13 = $civ13;
        $verifier->discord = $civ13->discord;
        $verifier->logger = $civ13->logger;
        (new \ReflectionProperty(Verifier::class, 'verify_url'))->setValue($verifier, $url);
        (new \ReflectionProperty(Verifier::class, 'readOnly'))->setValue($verifier, false);
        if (property_exists($verifier, 'loop')) {
            $verifier->loop = $loop;
        }
        // Inject Browser if updated Verifier accepts/uses one
        if (property_exists($verifier, 'browser')) {
            $verifier->browser = new \React\Http\Browser($loop);
        }

        $isAsync = method_exists($verifier, 'fetchVerifiedDataAsync');
        $lookupCount = 10;
        $completed = 0;
        $validResponses = 0;

        // 5ms periodic timer measuring loop tick drift (lag beyond expected 5ms interval)
        $intervalSec = 0.005;
        $tickLagsMs = [];
        $expectedNextNs = hrtime(true) + (int) ($intervalSec * 1_000_000_000);
        $probeTimer = $loop->addPeriodicTimer($intervalSec, static function () use (&$expectedNextNs, &$tickLagsMs, $intervalSec): void {
            $nowNs = hrtime(true);
            $lagNs = max(0, $nowNs - $expectedNextNs);
            $tickLagsMs[] = $lagNs / 1_000_000.0;
            $expectedNextNs = $nowNs + (int) ($intervalSec * 1_000_000_000);
        });

        $checkStop = static function () use ($loop, &$completed, $lookupCount, &$probeTimer): void {
            if ($completed >= $lookupCount && $probeTimer !== null) {
                $loop->cancelTimer($probeTimer);
                $probeTimer = null;
                $loop->stop();
            }
        };

        gc_collect_cycles();
        if (function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }
        $memBefore = memory_get_usage(false);
        $peakBefore = memory_get_peak_usage(false);
        $totalStart = hrtime(true);

        if ($isAsync) {
            for ($i = 0; $i < $lookupCount; $i++) {
                $verifier->fetchVerifiedDataAsync()->then(
                    static function (array $res) use (&$completed, &$validResponses, $checkStop): void {
                        $completed++;
                        if (($res['http_status'] ?? 0) === 200 && str_contains((string) ($res['json'] ?? ''), 'benchckey')) {
                            $validResponses++;
                        }
                        $checkStop();
                    },
                    static function (\Throwable $e) use (&$completed, $checkStop): void {
                        $completed++;
                        $checkStop();
                    }
                );
            }
            // Run at least 500ms or until all 10 lookups complete
            $minWindowDone = false;
            $lookupsDone = false;
            $checkStop = static function () use ($loop, &$completed, $lookupCount, &$probeTimer, &$minWindowDone, &$lookupsDone): void {
                if ($completed >= $lookupCount) {
                    $lookupsDone = true;
                }
                if ($lookupsDone && $minWindowDone && $probeTimer !== null) {
                    $loop->cancelTimer($probeTimer);
                    $probeTimer = null;
                    $loop->stop();
                }
            };
            $loop->addTimer(0.50, static function () use (&$minWindowDone, $checkStop): void {
                $minWindowDone = true;
                $checkStop();
            });
        } else {
            // Baseline synchronous curl_exec inside event loop callbacks (one per tick so the 5ms probe measures each stall)
            $runNext = null;
            $runNext = static function (int $idx) use ($loop, $verifier, $lookupCount, &$completed, &$validResponses, &$runNext, $checkStop): void {
                $res = $verifier->fetchVerifiedData();
                $completed++;
                if (($res['http_status'] ?? 0) === 200 && str_contains((string) ($res['json'] ?? ''), 'benchckey')) {
                    $validResponses++;
                }
                if ($idx + 1 < $lookupCount) {
                    $loop->addTimer(0.001, static function () use ($idx, &$runNext): void {
                        $runNext($idx + 1);
                    });
                } else {
                    $checkStop();
                }
            };
            $loop->addTimer(0.010, static function () use (&$runNext): void {
                $runNext(0);
            });
        }

        // Hard safety timeout 5s
        $loop->addTimer(5.0, static function () use ($loop, &$probeTimer): void {
            if ($probeTimer !== null) {
                $loop->cancelTimer($probeTimer);
                $probeTimer = null;
            }
            $loop->stop();
        });

        $loop->run();

        $totalNs = hrtime(true) - $totalStart;
        $memAfter = memory_get_usage(false);
        $peakAfter = memory_get_peak_usage(false);

        BenchmarkHarness::assertTrue($completed === $lookupCount, "Expected {$lookupCount} completed lookups, got {$completed}");
        BenchmarkHarness::assertTrue($validResponses === $lookupCount, "Expected {$lookupCount} valid HTTP 200 responses, got {$validResponses}");
        BenchmarkHarness::assertTrue(count($tickLagsMs) > 0, 'Tick probe timer recorded zero ticks');

        sort($tickLagsMs);
        $count = count($tickLagsMs);
        $pct = static function (array $sorted, float $p) use ($count): float {
            $idx = ($count - 1) * $p;
            $lo = (int) floor($idx);
            $hi = (int) ceil($idx);

            return $lo === $hi ? $sorted[$lo] : $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($idx - $lo);
        };
        $elapsedMs = $totalNs / 1_000_000.0;

        return [
            'name' => 'bench_event_loop_tick_jitter',
            'iterations' => $count,
            'ops_per_call' => 1,
            'total_ops' => $lookupCount,
            'elapsed_ms' => round($elapsedMs, 4),
            'throughput_ops_per_sec' => round($lookupCount / ($elapsedMs / 1000.0), 2),
            // Primary latency metric here is event-loop 5ms timer lag (jitter) in ms!
            'latency_ms' => [
                'mean' => round(array_sum($tickLagsMs) / $count, 4),
                'p50' => round($pct($tickLagsMs, 0.50), 4),
                'p95' => round($pct($tickLagsMs, 0.95), 4),
                'p99' => round($pct($tickLagsMs, 0.99), 4),
                'min' => round($tickLagsMs[0], 4),
                'max' => round($tickLagsMs[$count - 1], 4),
            ],
            'memory' => [
                'delta_bytes' => $memAfter - $memBefore,
                'peak_delta_bytes' => max(0, $peakAfter - $peakBefore),
                'peak_bytes' => $peakAfter,
            ],
            'assertions' => [
                'mode' => $isAsync ? 'async_browser' : 'blocking_curl',
                'concurrent_lookups' => $lookupCount,
                'valid_http_200' => $validResponses,
                'timer_ticks_observed' => $count,
            ],
            'extra' => [
                'metric_note' => 'latency_ms reflects 5ms StreamSelectLoop timer lag (jitter) during 10 x 50ms HTTP lookups',
                'lookup_wall_ms' => round($elapsedMs, 4),
            ],
        ];
    } finally {
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        @proc_terminate($proc);
        @proc_close($proc);
        BenchmarkHarness::removeDir($tempDir);
    }
};
