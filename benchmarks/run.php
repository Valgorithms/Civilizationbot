<?php

declare(strict_types=1);

/**
 * Reproducible Synthetic Benchmark Runner for CivilizationBot.
 *
 * Usage:
 *   php benchmarks/run.php --target=<path> --output=<json_path> [--suite=<name>]
 */

$args = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--')) {
        $eq = strpos($arg, '=');
        if ($eq !== false) {
            $args[substr($arg, 2, $eq - 2)] = substr($arg, $eq + 1);
        } else {
            $args[substr($arg, 2)] = true;
        }
    }
}

$targetInput = (string) ($args['target'] ?? dirname(__DIR__));
$targetDir = realpath($targetInput);
if ($targetDir === false || ! is_dir($targetDir)) {
    fwrite(STDERR, "Error: Target directory not found: {$targetInput}\n");
    exit(1);
}

$autoload = $targetDir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "Error: Target vendor/autoload.php not found: {$autoload}\n");
    exit(1);
}

$suitesDir = __DIR__ . DIRECTORY_SEPARATOR . 'suites';
$allSuites = [
    'bench_ckeyinfo_traversal',
    'bench_bancheck_burst',
    'bench_message_command_and_ooc_dispatch',
    'bench_http_router_and_ratelimiter',
    'bench_cv2_status_and_command_hub',
    'bench_file_relay_and_ipc',
    'bench_event_loop_tick_jitter',
];

// Internal isolated child-process execution for a single suite
if (isset($args['internal-suite'])) {
    $suiteName = (string) $args['internal-suite'];
    $suiteFile = $suitesDir . DIRECTORY_SEPARATOR . $suiteName . '.php';
    if (! is_file($suiteFile)) {
        fwrite(STDERR, "Unknown suite: {$suiteName}\n");
        exit(1);
    }

    $loader = require $autoload;
    if (is_object($loader) && method_exists($loader, 'addPsr4')) {
        $loader->addPsr4('Civ13\\', $targetDir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Civ13', true);
        $loader->addPsr4('Civ14\\', $targetDir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Civ14', true);
    }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'support' . DIRECTORY_SEPARATOR . 'BenchmarkHarness.php';

    // Suppress third-party deprecation notices while keeping hard errors visible
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
            return true;
        }
        if (!(error_reporting() & $severity)) {
            return false;
        }
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    $fn = require $suiteFile;
    $result = $fn($targetDir);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

// Orchestrator mode: spawn one clean child PHP process per suite
$selectedSuites = $allSuites;
if (isset($args['suite']) && is_string($args['suite'])) {
    $requested = array_filter(array_map('trim', explode(',', $args['suite'])));
    foreach ($requested as $req) {
        if (! in_array($req, $allSuites, true)) {
            fwrite(STDERR, "Unknown suite '{$req}'. Available: " . implode(', ', $allSuites) . "\n");
            exit(1);
        }
    }
    $selectedSuites = $requested;
}

$gitSha = trim((string) @shell_exec('git -C ' . escapeshellarg($targetDir) . ' rev-parse HEAD 2>&1'));
if (! preg_match('/^[0-9a-f]{40}$/i', $gitSha)) {
    $gitSha = 'unknown';
}

$gitDirty = trim((string) @shell_exec('git -C ' . escapeshellarg($targetDir) . ' status --porcelain 2>&1'));

fwrite(STDERR, "Running CivilizationBot benchmark suite against: {$targetDir} (commit {$gitSha}, PHP " . PHP_VERSION . ")\n");

$results = [];
foreach ($selectedSuites as $suiteName) {
    fwrite(STDERR, "  -> {$suiteName} ... ");
    $tStart = hrtime(true);
    $cmd = [
        PHP_BINARY,
        __FILE__,
        '--target=' . $targetDir,
        '--internal-suite=' . $suiteName,
    ];
    $proc = proc_open(
        $cmd,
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
        fwrite(STDERR, "FAILED (could not spawn child process)\n");
        exit(1);
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $wallMs = round((hrtime(true) - $tStart) / 1_000_000.0, 1);

    if ($exitCode !== 0) {
        fwrite(STDERR, "FAILED (exit {$exitCode}, {$wallMs}ms)\n{$stderr}\n{$stdout}\n");
        exit($exitCode);
    }

    $lines = array_values(array_filter(array_map('trim', explode("\n", (string) $stdout)), static fn (string $l): bool => $l !== ''));
    $lastLine = end($lines);
    $decoded = is_string($lastLine) ? json_decode($lastLine, true) : null;
    if (! is_array($decoded) || ! isset($decoded['name'])) {
        fwrite(STDERR, "FAILED (invalid JSON output)\nSTDOUT:\n{$stdout}\nSTDERR:\n{$stderr}\n");
        exit(1);
    }

    $results[$suiteName] = $decoded;
    fwrite(STDERR, sprintf(
        "OK (%.2f ops/s, mean %.3f ms, p95 %.3f ms, peak +%.2f MB, wall %.0f ms)\n",
        $decoded['throughput_ops_per_sec'],
        $decoded['latency_ms']['mean'],
        $decoded['latency_ms']['p95'],
        $decoded['memory']['peak_delta_bytes'] / (1024 * 1024),
        $wallMs
    ));
}

$report = [
    'schema_version' => 1,
    'timestamp' => gmdate('c'),
    'target' => $targetDir,
    'commit_sha' => $gitSha,
    'dirty' => $gitDirty !== '',
    'php_version' => PHP_VERSION,
    'os' => PHP_OS_FAMILY,
    'suites' => $results,
];

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

if (isset($args['output']) && is_string($args['output'])) {
    $outPath = $args['output'];
    $outDir = dirname($outPath);
    if (! is_dir($outDir) && ! mkdir($outDir, 0755, true) && ! is_dir($outDir)) {
        fwrite(STDERR, "Error: Could not create output directory {$outDir}\n");
        exit(1);
    }
    file_put_contents($outPath, $json);
    fwrite(STDERR, "Saved benchmark results to {$outPath}\n");
} else {
    echo $json;
}
