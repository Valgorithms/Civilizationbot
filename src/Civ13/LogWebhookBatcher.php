<?php

declare(strict_types=1);

namespace Civ13;

/**
 * Coalesces rapid display-log webhook lines per Discord channel to stay under Discord's
 * per-channel message rate limit (5 messages / 5 seconds).
 *
 * Uses leading-edge delivery: an isolated log line on an idle channel is sent immediately
 * with zero added latency, while a cooldown window opens for {@see $windowSeconds}. Any
 * additional lines arriving during that window are buffered and flushed together as one
 * newline-joined message when the window expires or when the buffer nears {@see $maxChars}.
 */
final class LogWebhookBatcher
{
    public const DEFAULT_WINDOW_SECONDS = 2.5;
    public const DEFAULT_MAX_CHARS = 1800;

    /** @var array<string, list<string>> channelId => queued log lines */
    private array $buffers = [];
    /** @var array<string, int> channelId => byte length of queued lines including newlines */
    private array $bufferLengths = [];
    /** @var array<string, mixed> channelId => active timer handle */
    private array $timers = [];
    /** @var array<string, callable(string): void> channelId => flush callback */
    private array $deliverers = [];
    /** @var \Closure(float, callable): mixed */
    private \Closure $schedule;
    /** @var ?\Closure(mixed): void */
    private ?\Closure $cancel;

    /**
     * @param callable(float, callable): mixed $schedule Usually `$loop->addTimer(...)`.
     * @param ?callable(mixed): void $cancel Usually `$loop->cancelTimer(...)`.
     */
    public function __construct(
        callable $schedule,
        ?callable $cancel = null,
        private readonly float $windowSeconds = self::DEFAULT_WINDOW_SECONDS,
        private readonly int $maxChars = self::DEFAULT_MAX_CHARS,
    ) {
        $this->schedule = \Closure::fromCallable($schedule);
        $this->cancel = $cancel !== null ? \Closure::fromCallable($cancel) : null;
    }

    /**
     * Enqueue one formatted display-log line for a Discord channel.
     *
     * @param callable(string): void $deliver Sends one message (possibly multi-line) to Discord.
     */
    public function enqueue(string $channelId, string $line, callable $deliver): void
    {
        $this->deliverers[$channelId] = $deliver;

        // Idle channel: deliver immediately with zero latency and open the coalesce window.
        if (! isset($this->timers[$channelId]) && ($this->buffers[$channelId] ?? []) === []) {
            $this->armTimer($channelId);
            $deliver($line);

            return;
        }

        $lineLen = strlen($line);
        $currentLen = $this->bufferLengths[$channelId] ?? 0;
        $addedLen = $currentLen === 0 ? $lineLen : $currentLen + 1 + $lineLen;

        // Flush existing buffer first if adding this line would exceed the Discord message budget.
        if ($currentLen > 0 && $addedLen > $this->maxChars) {
            $this->flush($channelId);
            $this->buffers[$channelId] = [$line];
            $this->bufferLengths[$channelId] = $lineLen;
            $this->rearmTimer($channelId);

            return;
        }

        $this->buffers[$channelId][] = $line;
        $this->bufferLengths[$channelId] = $addedLen;

        if ($addedLen >= $this->maxChars) {
            $this->flush($channelId);
            $this->rearmTimer($channelId);
        } elseif (! isset($this->timers[$channelId])) {
            $this->armTimer($channelId);
        }
    }

    /** Flush any buffered lines for a channel immediately. */
    public function flush(string $channelId): void
    {
        $lines = $this->buffers[$channelId] ?? [];
        unset($this->buffers[$channelId], $this->bufferLengths[$channelId]);
        if ($lines === []) {
            return;
        }
        $deliver = $this->deliverers[$channelId] ?? null;
        if ($deliver !== null) {
            $deliver(implode("\n", $lines));
        }
    }

    /** Flush all channels (useful on shutdown or in tests). */
    public function flushAll(): void
    {
        foreach (array_keys($this->buffers) as $channelId) {
            $this->flush($channelId);
        }
    }

    private function armTimer(string $channelId): void
    {
        $this->timers[$channelId] = ($this->schedule)($this->windowSeconds, function () use ($channelId): void {
            unset($this->timers[$channelId]);
            if (($this->buffers[$channelId] ?? []) !== []) {
                $this->flush($channelId);
                // Keep coalescing if the burst is still active.
                $this->armTimer($channelId);
            } else {
                unset($this->deliverers[$channelId]);
            }
        });
    }

    private function rearmTimer(string $channelId): void
    {
        if (isset($this->timers[$channelId])) {
            if ($this->cancel !== null) {
                ($this->cancel)($this->timers[$channelId]);
            }
            unset($this->timers[$channelId]);
        }
        $this->armTimer($channelId);
    }
}
