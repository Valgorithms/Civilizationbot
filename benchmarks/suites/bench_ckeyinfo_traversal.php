<?php

declare(strict_types=1);

use Civ13\Benchmarks\BenchmarkHarness;
use Civ13\Civ13;

return static function (): array {
    $tempDir = BenchmarkHarness::createTempDir('civ13-bench-ckeyinfo');
    try {
        $civ13 = BenchmarkHarness::createBaseCiv13($tempDir);
        $serverDir = $tempDir . DIRECTORY_SEPARATOR . 'server1';
        $gs = BenchmarkHarness::createGameServer($civ13, 'nomads', 'Nomads', $serverDir);

        $seed = 104729;
        $playerRows = [];
        $banRows = [];

        // Build deterministic alt clusters and clean singletons across 1,200 ckeys (5,000 playerlog rows).
        // Cluster 0..9: 10 multi-hop 4-node alt chains (40 ckeys) with shared IPs & CIDs, one alt banned in each even cluster.
        $targets = [];
        for ($c = 0; $c < 10; $c++) {
            $base = "chain{$c}";
            $ip1 = '198.51.100.' . (10 + $c);
            $ip2 = '198.51.101.' . (10 + $c);
            $cid1 = (string) (900000 + $c * 10 + 1);
            $cid2 = (string) (900000 + $c * 10 + 2);
            $cid3 = (string) (900000 + $c * 10 + 3);

            $playerRows[] = "{$base}a;{$ip1};{$cid1};100{$c};2026-01-01";
            $playerRows[] = "{$base}b;{$ip1};{$cid2};101{$c};2026-01-02";
            $playerRows[] = "{$base}c;{$ip2};{$cid2};102{$c};2026-01-03";
            $playerRows[] = "{$base}d;{$ip2};{$cid3};103{$c};2026-01-04";
            // Add loopback noise that must NEVER link unrelated players
            $playerRows[] = "{$base}a;127.0.0.1;{$cid1};100{$c};2026-01-05";

            if ($c % 2 === 0) {
                $banRows[] = "Server;NONE;1;Griefing;admin;2026-01-01 12.00.00;1767268800;1440 minutes;{$base}d;{$cid3};{$ip2}|||";
            }
            $targets[] = "{$base}a";
        }

        // Cluster 10..24: 15 single-alt pairs (30 ckeys)
        for ($p = 0; $p < 15; $p++) {
            $ip = '203.0.113.' . (20 + $p);
            $cidA = (string) (800000 + $p * 2);
            $cidB = (string) (800000 + $p * 2 + 1);
            $playerRows[] = "pair{$p}main;{$ip};{$cidA};200{$p};2026-01-10";
            $playerRows[] = "pair{$p}alt;{$ip};{$cidB};201{$p};2026-01-11";
            $targets[] = "pair{$p}main";
        }

        // 15 clean singletons + 10 unknown targets (total 50 target ckeys)
        for ($s = 0; $s < 15; $s++) {
            $ip = '192.0.2.' . (50 + $s);
            $cid = (string) (700000 + $s);
            $ckey = "clean{$s}";
            $playerRows[] = "{$ckey};{$ip};{$cid};300{$s};2026-01-15";
            $civ13->verifier->seed($ckey, (string) (500000000000000000 + $s));
            $targets[] = $ckey;
        }
        for ($u = 0; $u < 10; $u++) {
            $targets[] = "unknownplayer{$u}";
        }

        // Populate remaining rows up to 5,000 rows across 1,200 distinct ckeys
        $ckeyPoolSize = 1200;
        while (count($playerRows) < 5000) {
            $idx = BenchmarkHarness::nextInt($seed, 100, $ckeyPoolSize - 1);
            $ckey = "player{$idx}";
            $ip = '10.' . (($idx >> 8) & 255) . '.' . ($idx & 255) . '.' . BenchmarkHarness::nextInt($seed, 1, 250);
            $cid = (string) (100000 + $idx);
            $playerRows[] = "{$ckey};{$ip};{$cid};{$idx};2026-01-20";
        }

        // Populate remaining bans up to 800 rows
        while (count($banRows) < 800) {
            $idx = BenchmarkHarness::nextInt($seed, 500, $ckeyPoolSize - 1);
            $ckey = "player{$idx}";
            $ip = '10.' . (($idx >> 8) & 255) . '.' . ($idx & 255) . '.99';
            $cid = (string) (100000 + $idx);
            $banRows[] = "Server;NONE;{$idx};Rule violation;admin;2026-01-01 10.00.00;1767261600;1440 minutes;{$ckey};{$cid};{$ip}|||";
        }

        file_put_contents($serverDir . Civ13::playerlogs, implode('|', $playerRows) . '|');
        file_put_contents($serverDir . Civ13::bans, implode(PHP_EOL, $banRows) . PHP_EOL);

        // Pre-verify parity on representative cases before timing
        $chain0 = $civ13->ckeyinfo('chain0a');
        sort($chain0['ckeys']);
        BenchmarkHarness::assertTrue(
            $chain0['ckeys'] === ['chain0a', 'chain0b', 'chain0c', 'chain0d'],
            'chain0a alt cluster mismatch: ' . json_encode($chain0['ckeys'])
        );
        BenchmarkHarness::assertTrue($chain0['altbanned'] === true && $chain0['banned'] === false, 'chain0a ban flags mismatch');
        BenchmarkHarness::assertTrue(! in_array('127.0.0.1', $chain0['ips'], true), 'Loopback IP leaked into chain0a');

        $clean0 = $civ13->ckeyinfo('clean0');
        BenchmarkHarness::assertTrue(
            $clean0['ckeys'] === ['clean0'] && $clean0['verified'] === true && ! $clean0['banned'],
            'clean0 parity mismatch'
        );

        $unknown0 = $civ13->ckeyinfo('unknownplayer0');
        BenchmarkHarness::assertTrue(
            $unknown0['ckeys'] === ['unknownplayer0'] && $unknown0['ips'] === [] && $unknown0['cids'] === [] && ! $unknown0['banned'] && ! $unknown0['altbanned'],
            'unknownplayer0 parity mismatch: ' . json_encode($unknown0)
        );

        $resultsSummary = ['altbanned' => 0, 'verified' => 0, 'total_linked_ckeys' => 0];
        $targetCount = count($targets);

        $result = BenchmarkHarness::measure(
            name: 'bench_ckeyinfo_traversal',
            iterations: $targetCount,
            opsPerCall: 1,
            fn: static function (int $i) use ($civ13, $targets, &$resultsSummary): void {
                $info = $civ13->ckeyinfo($targets[$i]);
                if ($info['altbanned']) {
                    $resultsSummary['altbanned']++;
                }
                if ($info['verified']) {
                    $resultsSummary['verified']++;
                }
                $resultsSummary['total_linked_ckeys'] += count($info['ckeys']);
            },
            warmup: 0
        );

        BenchmarkHarness::assertTrue($resultsSummary['altbanned'] === 5, 'Expected 5 altbanned targets, got ' . $resultsSummary['altbanned']);
        BenchmarkHarness::assertTrue($resultsSummary['verified'] === 15, 'Expected 15 verified targets, got ' . $resultsSummary['verified']);
        $result['assertions'] = [
            'target_ckeys' => $targetCount,
            'altbanned_count' => $resultsSummary['altbanned'],
            'verified_count' => $resultsSummary['verified'],
            'total_linked_ckeys' => $resultsSummary['total_linked_ckeys'],
        ];

        return $result;
    } finally {
        BenchmarkHarness::removeDir($tempDir);
    }
};
