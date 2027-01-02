<?php

declare(strict_types=1);

/**
 * Compares two benchmark JSON outputs and emits a Markdown report + regression exit status.
 *
 * Usage:
 *   php benchmarks/compare.php <baseline.json> <updated.json> [--regression-threshold=0.05]
 */

$positional = [];
$threshold = 0.05; // 5% tolerance before flagging a regression
$failOnRegression = false;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--regression-threshold=')) {
        $threshold = max(0.0, (float) substr($arg, strlen('--regression-threshold=')));
    } elseif ($arg === '--strict') {
        $failOnRegression = true;
    } elseif (! str_starts_with($arg, '--')) {
        $positional[] = $arg;
    }
}

if (count($positional) < 2) {
    fwrite(STDERR, "Usage: php benchmarks/compare.php <baseline.json> <updated.json> [--regression-threshold=0.05] [--strict]\n");
    exit(1);
}

[$baselinePath, $updatedPath] = $positional;
if (! is_file($baselinePath) || ! is_file($updatedPath)) {
    fwrite(STDERR, "Error: Input file(s) not found.\n");
    exit(1);
}

$baseline = json_decode((string) file_get_contents($baselinePath), true, 64, JSON_THROW_ON_ERROR);
$updated = json_decode((string) file_get_contents($updatedPath), true, 64, JSON_THROW_ON_ERROR);

$formatDelta = static function (float $baseVal, float $updVal, bool $higherIsBetter) use ($threshold): array {
    if ($baseVal == 0.0) {
        return ['pct' => 0.0, 'label' => 'N/A', 'regressed' => false];
    }
    $pct = (($updVal - $baseVal) / $baseVal) * 100.0;
    $sign = $pct > 0 ? '+' : '';
    $regressed = $higherIsBetter
        ? (($updVal - $baseVal) / $baseVal) < -$threshold
        : (($updVal - $baseVal) / $baseVal) > $threshold;

    return [
        'pct' => $pct,
        'label' => sprintf('%s%.1f%%', $sign, $pct),
        'regressed' => $regressed,
    ];
};

$formatBytes = static function (int|float $bytes): string {
    $kb = $bytes / 1024.0;
    if (abs($kb) < 1024.0) {
        return sprintf('%.1f KB', $kb);
    }

    return sprintf('%.2f MB', $kb / 1024.0);
};

$baseSuites = $baseline['suites'] ?? [];
$updSuites = $updated['suites'] ?? [];
$allNames = array_values(array_unique(array_merge(array_keys($baseSuites), array_keys($updSuites))));

echo "# Synthetic Benchmark Comparison\n\n";
echo sprintf("- **Baseline:** `%s` (PHP `%s`, `%s`)\n", $baseline['commit_sha'] ?? 'unknown', $baseline['php_version'] ?? '?', $baseline['timestamp'] ?? '');
echo sprintf("- **Updated:** `%s` (PHP `%s`, `%s`)\n", $updated['commit_sha'] ?? 'unknown', $updated['php_version'] ?? '?', $updated['timestamp'] ?? '');
echo sprintf("- **Regression Threshold:** %.1f%%\n\n", $threshold * 100.0);

echo "| Scenario | Throughput (Base → New) | Mean Latency (Base → New) | p95 Latency (Base → New) | p99 Latency (Base → New) | Peak Memory Delta (Base → New) | Status |\n";
echo "|---|---:|---:|---:|---:|---:|:---:|\n";

$anyRegression = false;

foreach ($allNames as $name) {
    $b = $baseSuites[$name] ?? null;
    $u = $updSuites[$name] ?? null;
    if ($b === null || $u === null) {
        echo "| `{$name}` | missing | missing | missing | missing | missing | ⚠️ MISSING |\n";
        $anyRegression = true;
        continue;
    }

    $bOps = (float) $b['throughput_ops_per_sec'];
    $uOps = (float) $u['throughput_ops_per_sec'];
    $dOps = $formatDelta($bOps, $uOps, true);

    $bMean = (float) $b['latency_ms']['mean'];
    $uMean = (float) $u['latency_ms']['mean'];
    $dMean = $formatDelta($bMean, $uMean, false);

    $bP95 = (float) $b['latency_ms']['p95'];
    $uP95 = (float) $u['latency_ms']['p95'];
    $dP95 = $formatDelta($bP95, $uP95, false);

    $bP99 = (float) $b['latency_ms']['p99'];
    $uP99 = (float) $u['latency_ms']['p99'];
    $dP99 = $formatDelta($bP99, $uP99, false);

    $bMem = (float) $b['memory']['peak_delta_bytes'];
    $uMem = (float) $u['memory']['peak_delta_bytes'];
    $dMem = $formatDelta($bMem, $uMem, false);

    $regressed = $dOps['regressed'] || $dMean['regressed'];
    if ($name === 'bench_event_loop_tick_jitter') {
        // For event loop jitter, primary check is p99/max tick lag not regressing
        $regressed = $dMean['regressed'] || $dP99['regressed'];
    }
    if ($regressed) {
        $anyRegression = true;
    }

    $improved = ($name === 'bench_event_loop_tick_jitter')
        ? $dP99['pct'] < -5.0
        : $dOps['pct'] > 5.0 || $dMean['pct'] < -5.0;

    $status = $regressed ? '❌ REGRESSION' : ($improved ? '✅ IMPROVED' : '✅ PASS');

    echo sprintf(
        "| `%s` | %.1f → %.1f (%s) | %.3f → %.3f ms (%s) | %.3f → %.3f ms (%s) | %.3f → %.3f ms (%s) | %s → %s (%s) | %s |\n",
        $name,
        $bOps,
        $uOps,
        $dOps['label'],
        $bMean,
        $uMean,
        $dMean['label'],
        $bP95,
        $uP95,
        $dP95['label'],
        $bP99,
        $uP99,
        $dP99['label'],
        $formatBytes($bMem),
        $formatBytes($uMem),
        $dMem['label'],
        $status
    );
}

echo "\n**Overall Regression Check:** " . ($anyRegression ? 'FAIL (regression detected)' : 'PASS (no regressions)') . "\n";

if ($failOnRegression && $anyRegression) {
    exit(2);
}
