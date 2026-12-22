<?php
declare(strict_types=1);
require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
require __DIR__.'/../../src/Civ13/Local/AsyncProcess.php';
use Civ13\Local\AsyncProcess;
use React\EventLoop\StreamSelectLoop;
function verifyControl(bool $ok): void { if (!$ok) { throw new RuntimeException('Control contract failed'); } }
$root = sys_get_temp_dir().'/bot-controls-'.bin2hex(random_bytes(8)); mkdir($root, 0700);
try {
    $loop = new StreamSelectLoop(); $executor = new AsyncProcess($loop, $root); $result = null;
    $executor([PHP_BINARY, '-r', 'echo "synthetic";'], 2)->then(static function ($value) use (&$result) { $result = $value; }); $loop->run();
    verifyControl($result === ['exit_code' => 0, 'stdout' => 'synthetic']);
    foreach (['echo str_repeat("x",10000);', 'sleep(5);'] as $code) {
        $failed = false; $executor([PHP_BINARY, '-r', $code], 1)->then(null, static function () use (&$failed) { $failed = true; }); $loop->run(); verifyControl($failed);
    }
    verifyControl((glob($root.'/*') ?: []) === []);
    echo "PASS production argv worker, deadline/output bounds/cleanup\n";
} finally { foreach (glob($root.'/*') ?: [] as $file) { if (is_file($file)) { unlink($file); } } rmdir($root); }
