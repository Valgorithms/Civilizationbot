<?php

declare(strict_types=1);

// Offline dependency-free contract test for LogWebhookBatcher.
require __DIR__.'/../../src/Civ13/LogWebhookBatcher.php';

use Civ13\LogWebhookBatcher;

function batchCheck(bool $ok, string $message): void
{
    if (! $ok) {
        throw new RuntimeException($message);
    }
}

$nextTimerId = 1;
/** @var array<int, array{delay: float, fn: callable}> */
$timers = [];
$schedule = static function (float $delay, callable $fn) use (&$nextTimerId, &$timers): int {
    $id = $nextTimerId++;
    $timers[$id] = ['delay' => $delay, 'fn' => $fn];

    return $id;
};
$cancel = static function (int $id) use (&$timers): void {
    unset($timers[$id]);
};
$fireAll = static function () use (&$timers): void {
    $snapshot = $timers;
    foreach ($snapshot as $id => $entry) {
        if (! isset($timers[$id])) {
            continue;
        }
        unset($timers[$id]);
        ($entry['fn'])();
    }
};

$sent = [];
$deliverFor = static function (string $ch) use (&$sent): callable {
    return static function (string $payload) use (&$sent, $ch): void {
        $sent[$ch][] = $payload;
    };
};

$batcher = new LogWebhookBatcher($schedule, $cancel, 2.5, 40);

// 1. Leading-edge immediate delivery on idle channel.
$batcher->enqueue('ch1', 'line-1', $deliverFor('ch1'));
batchCheck(($sent['ch1'] ?? []) === ['line-1'], 'First message on idle channel must deliver immediately');
batchCheck(count($timers) === 1, 'Cooldown timer must be armed after leading-edge delivery');

// 2. Burst during cooldown is coalesced into a single message on timer fire.
$batcher->enqueue('ch1', 'line-2', $deliverFor('ch1'));
$batcher->enqueue('ch1', 'line-3', $deliverFor('ch1'));
$batcher->enqueue('ch1', 'line-4', $deliverFor('ch1'));
batchCheck(count($sent['ch1']) === 1, 'Burst lines during cooldown must stay buffered');

$fireAll();
batchCheck(count($sent['ch1']) === 2, 'Timer fire must flush coalesced burst as one message');
batchCheck($sent['ch1'][1] === "line-2\nline-3\nline-4", 'Coalesced message must join lines with newlines');
batchCheck(count($timers) === 1, 'Active burst must re-arm cooldown timer');

// 3. Idle timer expiry clears cooldown so next isolated event delivers immediately again.
$fireAll();
batchCheck(count($sent['ch1']) === 2, 'Idle timer fire must not emit empty message');
batchCheck($timers === [], 'Idle timer fire must clear cooldown timer');

$batcher->enqueue('ch1', 'isolated-after-idle', $deliverFor('ch1'));
batchCheck(($sent['ch1'][2] ?? null) === 'isolated-after-idle', 'Next message after idle cooldown must deliver immediately');

// 4. Max-char overflow flushes existing buffer before exceeding limit.
$batcher->enqueue('ch1', str_repeat('a', 25), $deliverFor('ch1'));
$batcher->enqueue('ch1', str_repeat('b', 25), $deliverFor('ch1')); // 25 + 1 + 25 = 51 > 40 -> flushes 'a'x25 first
batchCheck(count($sent['ch1']) === 4 && $sent['ch1'][3] === str_repeat('a', 25), 'Overflow must flush prior buffer before exceeding maxChars');

// 5. Independent channels do not interfere with each other.
$batcher->enqueue('ch2', 'other-1', $deliverFor('ch2'));
$batcher->enqueue('ch2', 'other-2', $deliverFor('ch2'));
batchCheck(($sent['ch2'] ?? []) === ['other-1'], 'Channel 2 must deliver its own leading-edge line independently');

// 6. flushAll drains all pending channels.
$batcher->flushAll();
batchCheck(($sent['ch1'][4] ?? null) === str_repeat('b', 25), 'flushAll must drain channel 1');
batchCheck(($sent['ch2'][1] ?? null) === 'other-2', 'flushAll must drain channel 2');

echo "LogWebhookBatcher contracts passed\n";
