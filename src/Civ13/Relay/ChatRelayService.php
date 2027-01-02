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

namespace Civ13\Relay;

use Civ13\Civ13;
use Civ13\Exceptions\PartException;
use Civ13\Server\FileRelay;
use Civ13\Server\Ipc;
use Discord\Discord;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message;
use Discord\Parts\Thread\Thread;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Handles in-game <-> Discord chat relaying (IPC file writes, FileRelay tailing, and webhook embed relay).
 */
final class ChatRelayService
{
    private ?FileRelay $fileRelay = null;
    private bool $relayIdentityUnavailable = false;

    public function __construct(
        private readonly string $key,
        private readonly string $basedir,
        private readonly string $filecachePath,
        private readonly ?Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly ?LoopInterface $loop,
        private readonly \Closure $isEnabledFn,
        private readonly \Closure $isModerateFn,
        private readonly \Closure $isLegacyRelayFn,
        private readonly \Closure $isReadyFn,
        private readonly \Closure $chatDirectoriesFn,
        private readonly \Closure $sendMessageFn,
        private readonly \Closure $createEmbedFn,
        private readonly \Closure $moderateFn,
        private readonly \Closure $verifyLookupFn,
        private readonly \Closure $deferUntilReadyFn,
    ) {
    }

    public function oocMessage(string $message, string $sender, ?array &$seen = null): bool
    {
        return ($this->isEnabledFn)() && $this->appendToWorlds($this->unseen(($this->chatDirectoriesFn)(), $seen), Civ13::discord2ooc, [$sender, $message]);
    }

    public function ownWorldOOC(string $message, string $sender, bool $isPlainServer): bool
    {
        if ($isPlainServer) {
            return $this->oocMessage($message, $sender);
        }

        return ($this->isEnabledFn)() && Ipc::append($this->basedir . Civ13::discord2ooc, [$sender, $message]);
    }

    public function lobbyMessage(string $message, string $sender): bool
    {
        return ($this->isEnabledFn)() && Ipc::append($this->basedir . Civ13::discord2lobby, [$sender, $message]);
    }

    public function teamMessage(string $ckey, string $team, string $message): bool
    {
        return ($this->isEnabledFn)() && Ipc::append($this->basedir . Civ13::discord2team, [$ckey, $team, $message]);
    }

    public function teamNotice(string $ckey, string $team, string $message): bool
    {
        return ($this->isEnabledFn)() && Ipc::append($this->basedir . Civ13::discord2team, [$ckey, $team, $message, 'notice']);
    }

    public function adminMessage(string $message, string $sender, ?array &$seen = null): bool
    {
        return ($this->isEnabledFn)() && $this->appendToWorlds($this->unseen(($this->chatDirectoriesFn)(), $seen), Civ13::discord2admin, [$sender, $message]);
    }

    public function directMessage(string $message, string $sender, string $recipient): bool
    {
        return ($this->isEnabledFn)() && $this->appendToWorlds(($this->chatDirectoriesFn)(), Civ13::discord2dm, [$sender, $recipient, $message]);
    }

    public function ticketClose(string $closer, string $ckey, string $how, string $id): bool
    {
        return ($this->isEnabledFn)() && $this->appendToWorlds(($this->chatDirectoriesFn)(), Civ13::discord2ticket, [$closer, $ckey, $how, $id]);
    }

    public function gameChatFileRelayPaths(array $paths): bool
    {
        $result = true;
        foreach ($paths as $filepath => $channel) {
            if (! $this->gameChatFileRelay($this->basedir . $filepath, (string) $channel)) {
                $result = false;
            }
        }

        return $result;
    }

    public function gameChatFileRelay(string $filePath, string $channelId): bool
    {
        if (! ($this->isLegacyRelayFn)()) {
            return false;
        }
        $this->fileRelay ??= new FileRelay(
            $this->filecachePath . 'relay-checkpoints',
            fn (string $path, int $offset) => $this->logger->warning('Oversized server relay record discarded at byte ' . $offset . ' in ' . $path)
        );
        $this->fileRelay->relay($filePath, fn (string $line) => ($this->sendMessageFn)($channelId, $line, 'relay.txt', true))
            ->then(null, fn (\Throwable $error) => $this->logger->error('Server file relay failed: ' . $error->getMessage()));

        return true;
    }

    public function gameChatWebhookRelay(string $message, string $channelId, ?string $ckey = null, ?bool $ooc = true, ?bool $moderate = true): PromiseInterface
    {
        if (($this->isLegacyRelayFn)()) {
            return reject(new \LogicException('gameChatWebhookRelay() is not available for legacy relays.'));
        }
        if (! $message || ! is_numeric($channelId)) {
            $this->logger->warning($err = 'gameChatWebhookRelay() was called with invalid parameters: ' . json_encode(['ckey' => $ckey, 'message' => $message, 'channel_id' => $channelId]));

            return reject(new \InvalidArgumentException($err));
        }
        if (! $channel = $this->discord?->getChannel($channelId)) {
            $this->logger->warning($err = "gameChatWebhookRelay() was unable to retrieve the channel with ID `$channelId`");

            return reject(new PartException($err));
        }
        if (! ($this->isReadyFn)()) {
            ($this->deferUntilReadyFn)(
                fn () => $this->gameChatWebhookRelay($message, $channelId, $ckey, $ooc, $moderate),
                __METHOD__ . " ({$this->key})"
            );

            return resolve(null);
        }

        return $ckey
            ? $this->relayWithIdentity($channel, ['ckey' => $ckey, 'message' => $message, 'server' => $this->key], $ooc, $moderate)
            : ($this->sendMessageFn)($channelId, $message, 'message.txt', true);
    }

    public function relayTimer(string $guildId, string $oocChannel, string $asayChannel, array &$timers): ?TimerInterface
    {
        if (! $this->discord?->guilds->get('id', $guildId)) {
            return null;
        }
        if (! isset($timers['relay_timer']) || ! $timers['relay_timer'] instanceof TimerInterface) {
            $this->logger->debug("Starting file chat relay timer for {$this->key}");
            $loop = $this->loop ?? $this->discord->getLoop();
            $timers['relay_timer'] = $loop->addPeriodicTimer(
                10,
                fn () => $this->gameChatFileRelayPaths([Civ13::ooc_path => $oocChannel, Civ13::asay_path => $asayChannel])
            );
        }

        return $timers['relay_timer'];
    }

    /**
     * @param list<string> $directories
     */
    public function appendToWorlds(array $directories, string $file, array $fields): bool
    {
        $written = false;
        foreach ($directories as $directory) {
            if (Ipc::append($directory . $file, $fields)) {
                $written = true;
            } elseif (strcasecmp(rtrim(str_replace('\\', '/', $directory), '/'), rtrim(str_replace('\\', '/', $this->basedir), '/')) !== 0) {
                $this->logger->warning("GameServer {$this->key}: could not write {$file} for {$directory}");
            }
        }

        return $written;
    }

    /**
     * @param  list<string> $directories
     * @return list<string>
     */
    private function unseen(array $directories, ?array &$seen): array
    {
        if ($seen === null) {
            return $directories;
        }
        $fresh = [];
        foreach ($directories as $directory) {
            $norm = strtolower(rtrim(str_replace('\\', '/', $directory), '/'));
            if (! isset($seen[$norm])) {
                $seen[$norm] = true;
                $fresh[] = $directory;
            }
        }

        return $fresh;
    }

    /**
     * @param  array{ckey: string, message: string, server: string} $array
     * @return PromiseInterface<Message>
     */
    public function relayWithIdentity(Channel|Thread|string $channel, array $array, ?bool $ooc = true, ?bool $moderate = true): PromiseInterface
    {
        if (is_string($channel) && ! $channel = $this->discord?->getChannel($channel)) {
            $this->logger->error($err = 'Channel not found for __gameChatRelay');

            return reject(new PartException($err));
        }
        if (empty($array['ckey']) || empty($array['message']) || empty($array['server'])) {
            $this->logger->warning($err = '__gameChatRelay() was called with an empty array or invalid content.');

            return reject(new \InvalidArgumentException($err));
        }
        if (($this->isModerateFn)() && $moderate) {
            ($this->moderateFn)($array['ckey'], $array['message'], (bool) $ooc);
        }

        $ckey = Civ13::sanitizeInput($array['ckey']);
        $lookup = ($this->verifyLookupFn)($ckey);
        if ($lookup['unavailable']) {
            if (! $this->relayIdentityUnavailable) {
                $this->relayIdentityUnavailable = true;
                $this->logger->warning($lookup['cached']
                    ? 'Hosted verification unavailable; chat relay is using the cached verified list'
                    : 'Chat relay identity lookup unavailable and no cached list; sending unverified display text until hosted verification refreshes');
            }
        } else {
            $this->relayIdentityUnavailable = false;
        }

        $item = $lookup['item'];
        if (! $item) {
            return ($this->sendMessageFn)($channel, $array['message'], 'relay.txt', true);
        }
        $embed = ($this->createEmbedFn)(false)->setDescription($array['message']);
        if ($user = $this->discord?->users->get('id', $item['discord'])) {
            $embed->setAuthor("{$user->username} ({$user->id})", $user->avatar);
        }

        return $channel->sendMessage(Civ13::createBuilder(true)->addEmbed($embed));
    }
}
