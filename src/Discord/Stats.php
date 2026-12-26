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

namespace Discord;

use Carbon\Carbon;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Embed\Embed;

class Stats
{
    public const ACCENT = 0x5865f2;

    /**
     * Start time of bot.
     *
     * @var Carbon
     */
    protected $startTime;

    /**
     * Last reconnect time of bot.
     *
     * @var Carbon
     */
    protected $lastReconnect;

    /**
     * Cached git branch and commit summary resolved once during {@see init()}.
     */
    protected ?string $botVersion = null;

    protected Discord $discord;

    /** Creates an instance and binds it to `$discord` via {@see init()}. */
    public static function new(Discord &$discord): static
    {
        $instance = new static();
        $instance->init($discord);

        return $instance;
    }

    /** Records the start time, caches the bot version once, and tracks reconnects. */
    public function init(Discord &$discord): void
    {
        $this->startTime = $this->lastReconnect = Carbon::now();
        $this->botVersion = $this->resolveBotVersion();

        $this->discord = &$discord;
        $this->discord->on('reconnect', function () {
            $this->lastReconnect = Carbon::now();
        });
    }

    /**
     * Returns the number of channels visible to the bot.
     *
     * @return int
     */
    protected function getChannelCount(): int
    {
        $channelCount = $this->discord->private_channels->count();

        /** @var \Discord\Parts\Guild\Guild */
        foreach ($this->discord->guilds as $guild) {
            $channelCount += $guild->channels->count();
        }

        return $channelCount;
    }

    /**
     * The number of cached messages across every private channel and guild channel.
     *
     * @return int
     */
    protected function getMessageCount(): int
    {
        $messageCount = 0;

        foreach ($this->discord->private_channels as $channel) {
            $messageCount += $channel->messages->count();
        }

        /** @var \Discord\Parts\Guild\Guild */
        foreach ($this->discord->guilds as $guild) {
            /** @var \Discord\Parts\Channel\Channel */
            foreach ($guild->channels as $channel) {
                $messageCount += $channel->messages->count();
            }
        }

        return $messageCount;
    }

    /**
     * Resolves the current git branch and commit of Civilizationbot once.
     */
    protected function resolveBotVersion(): string
    {
        if (! function_exists('shell_exec')) {
            return 'Unavailable';
        }
        $nullDev = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        try {
            $branch = trim((string) @shell_exec("git rev-parse --abbrev-ref HEAD 2>{$nullDev}"));
            $commit = trim((string) @shell_exec("git log --oneline -1 2>{$nullDev}"));
        } catch (\Throwable) {
            return 'Unavailable';
        }
        $combined = trim(preg_replace('/\s+/', ' ', trim($branch.' '.$commit)) ?? '');

        return $combined !== '' ? $combined : 'Unavailable';
    }

    /**
     * Returns the cached commit of Civilizationbot (resolved once during {@see init()}).
     *
     * @return string
     */
    protected function getBotVersion(): string
    {
        return $this->botVersion ??= $this->resolveBotVersion();
    }

    /**
     * Returns the current commit of DiscordPHP.
     *
     * @return string
     */
    protected function getDiscordPHPVersion(): string
    {
        return $this->discord::VERSION;
    }

    /**
     * Returns the memory usage of the PHP process in a user-friendly format.
     *
     * @return string
     */
    protected function getMemoryUsageFriendly(): string
    {
        $size = memory_get_usage(true);
        static $unit = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

        return (string) @round($size / pow(1024, ($i = floor(log($size, 1024)))), 2).' '.$unit[(string) $i];
    }

    /** Builds the legacy stats embed: PHP/DiscordPHP/bot versions, uptime, guild/channel/message/user counts and memory usage. */
    public function handle(): Embed
    {
        return (new Embed($this->discord))
            ->setTitle('Centurion')
            ->setDescription('Civ13 & Pocket Stronghold Discord bot powered by DiscordPHP.')
            ->addFieldValues('PHP Version', phpversion() ?: 'Unknown')
            ->addFieldValues('DiscordPHP Version', $this->getDiscordPHPVersion())
            ->addFieldValues('Bot Version', $this->getBotVersion())
            ->addFieldValues('Start time', $this->startTime->longRelativeToNowDiffForHumans(3))
            ->addFieldValues('Last reconnected', $this->lastReconnect->longRelativeToNowDiffForHumans(3))
            ->addFieldValues('Guild count', (string) $this->discord->guilds->count())
            ->addFieldValues('Channel count', (string) $this->getChannelCount())
            ->addFieldValues('Message count', (string) $this->getMessageCount())
            ->addFieldValues('User count', (string) $this->discord->users->count())
            ->addFieldValues('Memory usage', $this->getMemoryUsageFriendly());
    }

    /** Builds the Components V2 status card: versions, uptime, cache counts, and memory usage. */
    public function handleCard(): MessageBuilder
    {
        $phpVersion = phpversion() ?: 'Unknown';
        $discordPhpVersion = isset($this->discord) ? $this->getDiscordPHPVersion() : Discord::VERSION;
        $botVersion = $this->getBotVersion();
        $started = isset($this->startTime) ? $this->startTime->longRelativeToNowDiffForHumans(3) : 'Unknown';
        $reconnected = isset($this->lastReconnect) ? $this->lastReconnect->longRelativeToNowDiffForHumans(3) : 'Unknown';
        $guilds = isset($this->discord->guilds) ? $this->discord->guilds->count() : 0;
        $channels = isset($this->discord->private_channels, $this->discord->guilds) ? $this->getChannelCount() : 0;
        $users = isset($this->discord->users) ? $this->discord->users->count() : 0;
        $messages = isset($this->discord->private_channels, $this->discord->guilds) ? $this->getMessageCount() : 0;
        $memory = $this->getMemoryUsageFriendly();

        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## Centurion Status\nCiv13 & Pocket Stronghold Discord bot powered by DiscordPHP."))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(
                "**Runtime**\n"
                ."PHP: `{$phpVersion}` · DiscordPHP: `{$discordPhpVersion}`\n"
                ."Bot Version: `{$botVersion}`\n"
                ."Memory Usage: **{$memory}**"
            ))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(
                "**Uptime & Cache**\n"
                ."Started: {$started} · Last Reconnected: {$reconnected}\n"
                ."Guilds: **{$guilds}** · Channels: **{$channels}** · Users: **{$users}** · Messages: **{$messages}**"
            ));

        return MessageBuilder::new()
            ->setIsComponentsV2Flag(true)
            ->setAllowedMentions(['parse' => []])
            ->addComponent($container);
    }

    /** The one-line help description for the stats command. */
    public function getHelp(): string
    {
        return 'Provides statistics relating to the bots health.';
    }
}
