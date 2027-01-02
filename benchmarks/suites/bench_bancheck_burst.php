<?php

declare(strict_types=1);

use Civ13\Benchmarks\BenchmarkHarness;
use Civ13\Civ13;

return static function (): array {
    $tempDir = BenchmarkHarness::createTempDir('civ13-bench-bancheck');
    try {
        $civ13 = BenchmarkHarness::createBaseCiv13($tempDir);
        $serverDir = $tempDir . DIRECTORY_SEPARATOR . 'server1';
        $gs = BenchmarkHarness::createGameServer($civ13, 'nomads', 'Nomads', $serverDir);

        $banRows = [];
        $permabannedCkeys = [];
        $bannedCkeys = [];

        // 1,500 ban records: 150 permabanned, 350 regular bans, 1,000 additional records
        for ($i = 0; $i < 1500; $i++) {
            $ckey = "banuser{$i}";
            $ip = '198.51.' . (($i >> 8) & 255) . '.' . ($i & 255);
            $cid = (string) (3000000 + $i);
            if ($i < 150) {
                $banRows[] = "Server;NONE;{$i};Permaban reason;admin;2026-01-01 12.00.00;1767268800;999 years;{$ckey};{$cid};{$ip}|||";
                $permabannedCkeys[$ckey] = true;
                $bannedCkeys[$ckey] = true;
            } elseif ($i < 500) {
                $banRows[] = "Server;NONE;{$i};Temp ban reason;admin;2026-01-01 12.00.00;1767268800;1440 minutes;{$ckey};{$cid};{$ip}|||";
                $bannedCkeys[$ckey] = true;
            } else {
                $banRows[] = "Job Ban;Captain;{$i};Job ban reason;admin;2026-01-01 12.00.00;1767268800;1440 minutes;{$ckey};{$cid};{$ip}|||";
                $bannedCkeys[$ckey] = true;
            }
        }
        file_put_contents($serverDir . Civ13::bans, implode(PHP_EOL, $banRows) . PHP_EOL);

        // 500 member ckeys: 50 permabanned, 150 regular banned, 300 clean
        $members = [];
        for ($i = 0; $i < 50; $i++) {
            $members[] = "banuser{$i}";
        }
        for ($i = 150; $i < 300; $i++) {
            $members[] = "banuser{$i}";
        }
        for ($i = 0; $i < 300; $i++) {
            $members[] = "cleanmember{$i}";
        }

        // Parity verification
        BenchmarkHarness::assertTrue($gs->legacyBancheck('banuser0', false) === true, 'banuser0 must be banned');
        BenchmarkHarness::assertTrue($gs->legacyPermabancheck('banuser0') === true, 'banuser0 must be permabanned');
        BenchmarkHarness::assertTrue($gs->legacyBancheck('banuser150', false) === true, 'banuser150 must be banned');
        BenchmarkHarness::assertTrue($gs->legacyPermabancheck('banuser150') === false, 'banuser150 must not be permabanned');
        BenchmarkHarness::assertTrue($gs->legacyBancheck('cleanmember0', false) === false, 'cleanmember0 must be clean');

        $bannedFound = 0;
        $permabannedFound = 0;
        $memberCount = count($members);

        $result = BenchmarkHarness::measure(
            name: 'bench_bancheck_burst',
            iterations: $memberCount,
            opsPerCall: 2,
            fn: static function (int $i) use ($gs, $members, &$bannedFound, &$permabannedFound): void {
                $ckey = $members[$i];
                if ($gs->legacyBancheck($ckey, false)) {
                    $bannedFound++;
                }
                if ($gs->legacyPermabancheck($ckey)) {
                    $permabannedFound++;
                }
            },
            warmup: 0
        );

        BenchmarkHarness::assertTrue($bannedFound === 200, "Expected 200 banned members, got {$bannedFound}");
        BenchmarkHarness::assertTrue($permabannedFound === 50, "Expected 50 permabanned members, got {$permabannedFound}");
        $result['assertions'] = [
            'member_count' => $memberCount,
            'banned_found' => $bannedFound,
            'permabanned_found' => $permabannedFound,
        ];

        return $result;
    } finally {
        BenchmarkHarness::removeDir($tempDir);
    }
};
