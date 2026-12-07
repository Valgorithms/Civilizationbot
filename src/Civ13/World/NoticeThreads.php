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
 * Delivers game notices without DMs (Val, 2026-12-07: a bot that sends many
 * DMs can be flagged). Each player gets one private thread in the notice
 * channel (#pers-mail); the bot adds them to it and posts their notices there
 * with a ping that reaches only them. Nobody else in the channel sees it.
 */
final class NoticeThreads
{
    public const FILE = 'notify_threads.json';
    public const CHANNEL_KEY = 'pers_mail';
    /** A week: Discord's longest auto-archive; a new post reopens the thread. */
    public const ARCHIVE_MINUTES = 10080;

    /** @var array<string, string> Discord user ID => thread ID */
    private array $threads;
    /** @var array<string, PromiseInterface> Discord user ID => a thread being created */
    private array $creating = [];
    private \Closure $create;
    private \Closure $add;
    private \Closure $post;
    private \Closure $save;

    /**
     * @param callable(string $name): PromiseInterface<string> $create Creates a private thread in the channel; resolves to its ID.
     * @param callable(string $thread, string $user): PromiseInterface $add Adds the user to the thread.
     * @param callable(string $thread, MessageBuilder $message): PromiseInterface $post Posts in the thread.
     * @param callable(array): mixed $save Persists the user => thread map.
     */
    public function __construct(?array $saved, callable $create, callable $add, callable $post, callable $save, private ?LoggerInterface $logger = null)
    {
        $this->threads = [];
        foreach ($saved ?? [] as $user => $thread) {
            if (self::validId((string) $user) && is_string($thread) && self::validId($thread)) {
                $this->threads[(string) $user] = $thread;
            }
        }
        $this->create = \Closure::fromCallable($create);
        $this->add = \Closure::fromCallable($add);
        $this->post = \Closure::fromCallable($post);
        $this->save = \Closure::fromCallable($save);
    }

    /** The sender for a running bot, or null when no notice channel is configured. */
    public static function forBot(\Civ13\Civ13 $civ13): ?self
    {
        $channel = $civ13->channel_ids[self::CHANNEL_KEY] ?? null;
        if (! is_string($channel) || ! self::validId($channel)) {
            return null;
        }
        try {
            $saved = is_file($civ13->filecache_path.self::FILE) ? $civ13->VarLoad(self::FILE) : null;
        } catch (\Throwable) {
            $saved = null; // never blocks booting: threads are made again as needed
        }
        $http = fn () => $civ13->discord->getHttpClient();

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
            $civ13->logger
        );
    }

    /**
     * Posts $message in the user's private thread, making the thread first if
     * needed. A thread that was deleted or can't be posted in is replaced once.
     */
    public function send(string $user, MessageBuilder $message): PromiseInterface
    {
        if (! self::validId($user)) {
            return reject(new \InvalidArgumentException('Not a Discord user ID.'));
        }
        if (isset($this->threads[$user])) {
            $thread = $this->threads[$user];

            return resolve(null)->then(fn () => ($this->post)($thread, $message))->then(null, function (\Throwable $e) use ($user, $thread, $message) {
                $this->logger?->info("Notice thread for $user not usable, making a new one: {$e->getMessage()}");
                if (($this->threads[$user] ?? null) === $thread) {
                    unset($this->threads[$user]);
                    $this->persist();
                }

                return $this->thread($user)->then(fn (string $fresh) => ($this->post)($fresh, $message));
            });
        }

        return $this->thread($user)->then(fn (string $thread) => ($this->post)($thread, $message));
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
            ->then(fn () => ($this->create)('Notices · '.substr($user, -4)))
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
