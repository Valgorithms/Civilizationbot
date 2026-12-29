<?php

declare(strict_types=1);

/*
 * This file is a part of the Civilizationbot project.
 *
 * Copyright (c) 2021-present Valithor Obsidion <valithor@civ13.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Civ13\World;

use Discord\Builders\MessageBuilder;
use Discord\Http\Endpoint;
use Psr\Log\LoggerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Delivers private player mail (game notices, saved deathcam/gameplay clips,
 * and server messages) into each player's own private thread in the unified
 * #mail channel, with optional DM fallback when #mail is unavailable or fails
 * and the player's Discord privacy settings allow DMs.
 */
final class NoticeThreads
{
    public const FILE = 'notify_threads.json';
    public const CHANNEL_KEY = 'mail';
    /** Legacy channel keys still accepted so existing configs do not break. */
    public const LEGACY_CHANNEL_KEYS = ['pers_mail'];
    /** A week: Discord's longest auto-archive; a new post reopens the thread. */
    public const ARCHIVE_MINUTES = 10080;

    /** @var array<string, string> Discord user ID => thread ID */
    private array $threads;
    /** @var array<string, PromiseInterface> Discord user ID => a thread being created */
    private array $creating = [];
    private ?\Closure $create;
    private ?\Closure $add;
    private ?\Closure $post;
    private ?\Closure $save;
    private ?\Closure $dm;

    /**
     * @param callable(string $name): PromiseInterface<string>|null $create Creates a private thread in #mail; resolves to its ID.
     * @param callable(string $thread, string $user): PromiseInterface|null $add Adds the user to the thread.
     * @param callable(string $thread, MessageBuilder $message): PromiseInterface|null $post Posts in the thread.
     * @param callable(array): mixed|null $save Persists the user => thread map.
     * @param callable(string $user, MessageBuilder $message): PromiseInterface|null $dm Optional DM fallback when #mail is unavailable or fails.
     */
    public function __construct(?array $saved, ?callable $create, ?callable $add, ?callable $post, ?callable $save, private ?LoggerInterface $logger = null, ?callable $dm = null)
    {
        $this->threads = [];
        foreach ($saved ?? [] as $user => $thread) {
            if (self::validId((string) $user) && is_string($thread) && self::validId($thread)) {
                $this->threads[(string) $user] = $thread;
            }
        }
        $this->create = $create !== null ? \Closure::fromCallable($create) : null;
        $this->add = $add !== null ? \Closure::fromCallable($add) : null;
        $this->post = $post !== null ? \Closure::fromCallable($post) : null;
        $this->save = $save !== null ? \Closure::fromCallable($save) : null;
        $this->dm = $dm !== null ? \Closure::fromCallable($dm) : null;
    }

    /** Resolves the unified #mail channel ID, preferring `mail` and falling back to legacy keys. */
    public static function resolveChannelId(array $channelIds): ?string
    {
        foreach ([self::CHANNEL_KEY, ...self::LEGACY_CHANNEL_KEYS] as $key) {
            $channel = $channelIds[$key] ?? null;
            if (is_string($channel) && self::validId($channel)) {
                return $channel;
            }
        }

        return null;
    }

    /**
     * The sender for a running bot. Uses the unified #mail channel when configured
     * and falls back to Discord DMs if #mail is unavailable or fails and the user's
     * Discord privacy settings allow DMs. Returns null when neither is available.
     */
    public static function forBot(\Civ13\Civ13 $civ13): ?self
    {
        $channel = self::resolveChannelId($civ13->channel_ids ?? []);
        $hasDiscord = isset($civ13->discord);
        if ($channel === null && ! $hasDiscord) {
            return null;
        }
        $http = fn () => $civ13->discord->getHttpClient();
        $dm = $hasDiscord ? static function (string $user, MessageBuilder $message) use ($http): PromiseInterface {
            return $http()->post(Endpoint::USER_CURRENT_CHANNELS, ['recipient_id' => $user])
                ->then(static function ($dmChannel) use ($http, $message): PromiseInterface {
                    $dmId = is_object($dmChannel) ? ($dmChannel->id ?? null) : (is_array($dmChannel) ? ($dmChannel['id'] ?? null) : null);
                    if (! is_string($dmId) || ! self::validId($dmId)) {
                        throw new \RuntimeException('Discord did not return a DM channel.');
                    }

                    return $http()->post(Endpoint::bind(Endpoint::CHANNEL_MESSAGES, $dmId), $message);
                });
        } : null;

        if ($channel === null) {
            return new self(null, null, null, null, null, $civ13->logger ?? null, $dm);
        }

        try {
            $saved = is_file($civ13->filecache_path.self::FILE) ? $civ13->VarLoad(self::FILE) : null;
        } catch (\Throwable) {
            $saved = null; // never blocks booting: threads are made again as needed
        }

        return new self(
            is_array($saved) ? $saved : null,
            fn (string $name): PromiseInterface => $http()->post(Endpoint::bind(Endpoint::CHANNEL_THREADS, $channel), [
                'name' => $name, 'type' => 12, 'invitable' => false, 'auto_archive_duration' => self::ARCHIVE_MINUTES,
            ])->then(function ($thread) {
                $id = is_object($thread) ? ($thread->id ?? null) : (is_array($thread) ? ($thread['id'] ?? null) : null);
                if (! is_string($id) || ! self::validId($id)) {
                    throw new \RuntimeException('Discord did not return the new thread.');
                }

                return $id;
            }),
            fn (string $thread, string $user): PromiseInterface => $http()->put(Endpoint::bind(Endpoint::THREAD_MEMBER, $thread, $user)),
            fn (string $thread, MessageBuilder $message): PromiseInterface => $http()->post(Endpoint::bind(Endpoint::CHANNEL_MESSAGES, $thread), $message),
            fn (array $threads) => $civ13->VarSave(self::FILE, $threads),
            $civ13->logger ?? null,
            $dm
        );
    }

    /**
     * Posts $message in the user's private #mail thread, making the thread first if
     * needed. A thread that was deleted or can't be posted in is replaced once.
     * If #mail is unavailable or fails, falls back to DM when configured and permitted
     * by the user's Discord privacy settings.
     */
    public function send(string $user, MessageBuilder $message): PromiseInterface
    {
        if (! self::validId($user)) {
            return reject(new \InvalidArgumentException('Not a Discord user ID.'));
        }
        if ($this->create === null || $this->add === null || $this->post === null) {
            return $this->sendViaDm($user, $message, new \RuntimeException('No #mail channel configured.'));
        }

        $deliver = isset($this->threads[$user])
            ? resolve(null)->then(fn () => ($this->post)($this->threads[$user], $message))->then(null, function (\Throwable $e) use ($user, $message) {
                $thread = $this->threads[$user] ?? null;
                $this->logger?->info("Mail thread for $user not usable, making a new one: {$e->getMessage()}");
                if ($thread !== null && ($this->threads[$user] ?? null) === $thread) {
                    unset($this->threads[$user]);
                    $this->persist();
                }

                return $this->thread($user)->then(fn (string $fresh) => ($this->post)($fresh, $message));
            })
            : $this->thread($user)->then(fn (string $thread) => ($this->post)($thread, $message));

        return $deliver->then(null, fn (\Throwable $e) => $this->sendViaDm($user, $message, $e));
    }

    private function sendViaDm(string $user, MessageBuilder $message, \Throwable $originalError): PromiseInterface
    {
        if ($this->dm === null) {
            return reject($originalError);
        }
        $this->logger?->info("Mail channel delivery failed for $user, attempting DM fallback: {$originalError->getMessage()}");

        return resolve(null)->then(fn () => ($this->dm)($user, $message))->then(null, function (\Throwable $dmError) use ($user) {
            $this->logger?->info("DM fallback for $user unavailable (privacy settings or error): {$dmError->getMessage()}");

            return reject($dmError);
        });
    }

    /** @return array<string, string> */
    public function threads(): array
    {
        return $this->threads;
    }

    /** The user's thread, created and joined once even when notices arrive together. */
    private function thread(string $user): PromiseInterface
    {
        if (isset($this->threads[$user])) {
            return resolve($this->threads[$user]);
        }
        if (isset($this->creating[$user])) {
            return $this->creating[$user];
        }
        // A Deferred is stored before the chain runs: with a synchronous
        // chain the entry would otherwise be set after it was cleared.
        $deferred = new Deferred();
        $this->creating[$user] = $deferred->promise();
        resolve(null)
            ->then(fn () => ($this->create)('Mail · '.substr($user, -4)))
            ->then(fn (string $thread) => resolve(($this->add)($thread, $user))->then(fn () => $thread))
            ->then(function (string $thread) use ($user, $deferred) {
                unset($this->creating[$user]);
                $this->threads[$user] = $thread;
                $this->persist();
                $deferred->resolve($thread);
            }, function (\Throwable $e) use ($user, $deferred) {
                unset($this->creating[$user]);
                $deferred->reject($e);
            });

        return $deferred->promise();
    }

    private function persist(): void
    {
        if ($this->save === null) {
            return;
        }
        try {
            ($this->save)($this->threads);
        } catch (\Throwable $e) {
            $this->logger?->warning("Notice threads not saved: {$e->getMessage()}");
        }
    }

    private static function validId(string $id): bool
    {
        return preg_match('/^[1-9][0-9]{16,19}$/D', $id) === 1;
    }
}
