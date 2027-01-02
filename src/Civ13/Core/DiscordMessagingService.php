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

namespace Civ13\Core;

use Civ13\Exceptions\PartException;
use Civ13\GameServer;
use Civ13\PromiseMiddleware;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message;
use Discord\Parts\Channel\Message\AllowedMentions;
use Discord\Parts\Embed\Embed;
use Discord\Parts\Thread\Thread;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;

/**
 * Discord messaging, embed/card builders, and channel status update helpers.
 */
final class DiscordMessagingService
{
    public function __construct(
        private readonly ?Discord $discord,
        private readonly ?LoggerInterface $logger,
        private readonly PromiseMiddleware $then,
        private readonly \Closure $onFulfilledDefault,
        private readonly \Closure $onRejectedDefault,
        private string $embedFooter = '',
        private readonly ?\Closure $embedFactory = null,
    ) {
    }

    public function setEmbedFooter(string $footer): void
    {
        $this->embedFooter = $footer;
    }

    public function getEmbedFooter(): string
    {
        return $this->embedFooter;
    }

    public static function createBuilder(bool $preventMentions = false): MessageBuilder
    {
        $builder = MessageBuilder::new();
        if ($preventMentions) {
            $builder->setAllowedMentions(AllowedMentions::none());
        }

        return $builder;
    }

    public function createEmbed(?bool $footer = true, int $color = 0xE1452D): Embed
    {
        if ($this->discord === null) {
            $discord = (new \ReflectionClass(Discord::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(Discord::class, 'collectionClass'))->setValue($discord, \Discord\Helpers\Collection::class);
            $embed = (new \ReflectionClass(Embed::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(Embed::class, 'discord'))->setValue($embed, $discord);
        } else {
            $embed = new Embed($this->discord);
        }
        if ($footer && $this->discord !== null) {
            $embed->setFooter($this->embedFooter);
        }

        return $embed
            ->setColor($color)
            ->setTimestamp()
            ->setURL('');
    }

    public function sendMessage(
        Channel|Thread|string $channel,
        MessageBuilder|string $content,
        string $fileName = 'message.txt',
        bool $preventMentions = false,
    ): PromiseInterface {
        if (is_string($channel) && ! $channel = $this->discord->getChannel($channel)) {
            $this->logger->error($err = 'Channel not found for sendMessage');

            return reject(new PartException($err));
        }
        if ($content instanceof MessageBuilder) {
            if ($preventMentions) {
                $content->setAllowedMentions(AllowedMentions::none());
            }

            return $channel->sendMessage($content);
        }

        $builder = self::createBuilder($preventMentions);
        if (strlen($content) <= 2000) {
            return $channel->sendMessage($builder->setContent($content))->then(
                $this->onFulfilledDefault,
                function (\Throwable $reason): never {
                    ($this->onRejectedDefault)($reason);
                    throw $reason;
                }
            );
        }
        if (strlen($content) <= 4096) {
            $embed = $this->embedFactory !== null ? ($this->embedFactory)() : $this->createEmbed();

            return $channel->sendMessage($builder->addEmbed($embed->setDescription($content)))->then(
                $this->onFulfilledDefault,
                function (\Throwable $reason): never {
                    ($this->onRejectedDefault)($reason);
                    throw $reason;
                }
            );
        }

        return $channel->sendMessage($builder->addFileFromContent($fileName, $content))->then(
            $this->onFulfilledDefault,
            function (\Throwable $reason): never {
                ($this->onRejectedDefault)($reason);
                throw $reason;
            }
        );
    }

    public function startForumThread(Channel|string $channel, string $title, string $message): PromiseInterface
    {
        if (is_string($channel) && ! $channel = $this->discord->getChannel($channel)) {
            $this->logger->error($err = 'Channel not found for startForumThread');

            return reject(new PartException($err));
        }

        return $channel->startThread([
            'name' => $title,
            'message' => $message,
        ]);
    }

    public function reply(Message|Thread $message, string $content, string $fileName = 'message.txt', bool $preventMentions = false): PromiseInterface
    {
        $builder = self::createBuilder($preventMentions);
        if (strlen($content) <= 2000) {
            return $message->reply($builder->setContent($content));
        }
        if (strlen($content) <= 4096) {
            $embed = $this->embedFactory !== null ? ($this->embedFactory)() : $this->createEmbed();

            return $message->reply($builder->addEmbed($embed->setDescription($content)));
        }

        return $message->reply($builder->addFileFromContent($fileName, $content));
    }

    public function sendEmbed(Channel|Thread|string $channel, Embed $embed, string $content, bool $preventMentions = false): ?PromiseInterface
    {
        if (is_string($channel) && ! $channel = $this->discord->getChannel($channel)) {
            $this->logger->error($err = 'Channel not found for sendEmbed');

            return reject(new PartException($err));
        }
        $builder = self::createBuilder($preventMentions);

        return $channel->sendMessage($builder->setContent($content)->addEmbed($embed->setFooter($this->embedFooter)));
    }

    /**
     * @param iterable<GameServer> $gameservers
     * @return list<GameServer>
     */
    public static function aggregatePlayServers(iterable $gameservers): array
    {
        $servers = [];
        foreach ($gameservers as $gameserver) {
            if ($gameserver->playLink === null || $gameserver->shardOf !== '') {
                continue;
            }
            $servers[] = $gameserver;
            if (count($servers) >= 25) {
                break;
            }
        }

        return $servers;
    }

    /**
     * @param array<GameServer> $enabledGameservers
     * @param array<object>     $civ14EnabledGameservers
     */
    public function createServerstatusEmbed(array $enabledGameservers, array $civ14EnabledGameservers = []): MessageBuilder
    {
        $builder = array_reduce(
            $enabledGameservers,
            static fn (MessageBuilder $b, GameServer $gs): MessageBuilder => $b->addEmbed($gs->generateServerstatusEmbed()),
            self::createBuilder()
        );
        $builder = array_reduce(
            $civ14EnabledGameservers,
            static fn (MessageBuilder $b, object $gs): MessageBuilder => $b->addEmbed($gs->toEmbed()),
            $builder
        );

        $serverList = implode(
            PHP_EOL,
            array_map(static fn (GameServer $gs): string => "{$gs->name}: {$gs->ip}:{$gs->port}", $enabledGameservers)
        );
        $serverList .= PHP_EOL . implode(
            PHP_EOL,
            array_map(static fn (object $gs): string => "{$gs->name}: {$gs->ip}:{$gs->port}", $civ14EnabledGameservers)
        );

        $row = null;
        $count = 0;
        foreach (self::aggregatePlayServers($enabledGameservers) as $gameserver) {
            if ($count % 5 === 0) {
                $row = ActionRow::new();
                $builder->addComponent($row);
            }
            $row->addComponent(
                Button::link($gameserver->playLink->url)
                    ->setLabel(mb_substr('Play ' . $gameserver->name, 0, 80))
            );
            $count++;
        }

        return $builder->setContent($serverList);
    }

    /**
     * @param array<GameServer> $enabledGameservers
     * @param array<object>     $civ14EnabledGameservers
     */
    public static function createServerstatusCard(array $enabledGameservers, array $civ14EnabledGameservers = []): MessageBuilder
    {
        $builder = self::createBuilder(true)->setIsComponentsV2Flag(true);
        $containers = [];
        $budget = 3700;

        foreach ($enabledGameservers as $gameserver) {
            if ($gameserver->shardOf !== '') {
                continue;
            }
            $card = $gameserver->generateServerstatusCard();
            $chars = ComponentTextHelper::textLength($card);
            if ($containers !== [] && $chars > $budget) {
                break;
            }
            $containers[] = $card;
            $budget -= $chars;
        }

        foreach ($civ14EnabledGameservers as $gameserver) {
            $embed = ComponentTextHelper::extractEmbedSummary($gameserver->toEmbed());
            $title = (string) ($embed['title'] ?? ($gameserver->name ?? 'Civ14'));
            $lines = [];
            foreach ($embed['fields'] as $field) {
                $lines[] = '**' . $field['name'] . ':** ' . $field['value'];
            }
            $body = "## {$title}\n" . ($lines !== [] ? implode("\n", $lines) : "`{$gameserver->ip}:{$gameserver->port}`");
            if ($containers !== [] && mb_strlen($body) > $budget) {
                break;
            }
            $containers[] = Container::new()
                ->setAccentColor(0x5865f2)
                ->addComponent(TextDisplay::new(mb_substr($body, 0, max(100, $budget))));
            $budget -= mb_strlen($body);
        }

        if ($containers === []) {
            $containers[] = Container::new()
                ->setAccentColor(0x95a5a6)
                ->addComponent(TextDisplay::new("## Server Status\nNo game servers are enabled right now."));
        }

        foreach ($containers as $container) {
            $builder->addComponent($container);
        }

        return $builder;
    }

    public function statusChannelUpdate(?string $channelId, bool $status): ?PromiseInterface
    {
        if (! $channelId || ! $channel = $this->discord->getChannel($channelId)) {
            return null;
        }
        [$webserverName, $reportedStatus] = array_pad(explode('-', $channel->name), 2, '');
        $statusLabel = $status ? 'online' : 'offline';
        if ($reportedStatus === $statusLabel) {
            return null;
        }
        $channel->name = "{$webserverName}-{$statusLabel}";

        return ($this->then)(
            $this->sendMessage($this->discord->getChannel($channel->id), "Webserver is now `{$statusLabel}`."),
            static fn (Message $message) => $channel->guild->channels->save($channel)
        );
    }
}
