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

    /** @var Carbon */
    protected $startTime;

    /** @var Carbon */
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
        $this->discord->on('reconnect', function (): void {
            $this->lastReconnect = Carbon::now();
        });
    }

    protected function getChannelCount(): int
    {
        $channelCount = $this->discord->private_channels->count();

        /** @var \Discord\Parts\Guild\Guild */
        foreach ($this->discord->guilds as $guild) {
            $channelCount += $guild->channels->count();
        }

        return $channelCount;
    }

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
     * Resolves the current git branch and commit directly from `.git/` without spawning a shell.
     */
    protected function resolveBotVersion(): string
    {
        $root = dirname(__DIR__, 2);
        $gitDir = $root . '/.git';
        if (! is_dir($gitDir)) {
            $cwdGit = (getcwd() ?: '') . '/.git';
            if (! is_dir($cwdGit)) {
                return 'Unavailable';
            }
            $gitDir = $cwdGit;
        }

        $head = @file_get_contents($gitDir . '/HEAD');
        if (! is_string($head) || trim($head) === '') {
            return 'Unavailable';
        }
        $head = trim($head);

        if (str_starts_with($head, 'ref: ')) {
            $ref = trim(substr($head, 5));
            $branch = str_starts_with($ref, 'refs/heads/') ? substr($ref, 11) : $ref;
            $sha = $this->readGitRef($gitDir, $ref);

            return $sha !== '' ? $branch . ' ' . substr($sha, 0, 8) : $branch;
        }

        return 'HEAD ' . substr($head, 0, 8);
    }

    private function readGitRef(string $gitDir, string $ref): string
    {
        $refFile = $gitDir . '/' . $ref;
        if (is_file($refFile) && is_string($sha = @file_get_contents($refFile))) {
            return trim($sha);
        }
        $packed = $gitDir . '/packed-refs';
        if (is_file($packed) && is_string($contents = @file_get_contents($packed))) {
            foreach (explode("\n", $contents) as $line) {
                if ($line === '' || $line[0] === '#' || $line[0] === '^') {
                    continue;
                }
                $parts = explode(' ', trim($line), 2);
                if (count($parts) === 2 && $parts[1] === $ref) {
                    return $parts[0];
                }
            }
        }

        return '';
    }

    protected function getBotVersion(): string
    {
        return $this->botVersion ??= $this->resolveBotVersion();
    }

    protected function getDiscordPHPVersion(): string
    {
        return $this->discord::VERSION;
    }

    protected function getMemoryUsageFriendly(): string
    {
        $size = memory_get_usage(true);
        static $unit = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];

        return (string) @round($size / pow(1024, ($i = floor(log($size, 1024)))), 2) . ' ' . $unit[(string) $i];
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
                . "PHP: `{$phpVersion}` · DiscordPHP: `{$discordPhpVersion}`\n"
                . "Bot Version: `{$botVersion}`\n"
                . "Memory Usage: **{$memory}**"
            ))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(
                "**Uptime & Cache**\n"
                . "Started: {$started} · Last Reconnected: {$reconnected}\n"
                . "Guilds: **{$guilds}** · Channels: **{$channels}** · Users: **{$users}** · Messages: **{$messages}**"
            ));

        return MessageBuilder::new()
            ->setIsComponentsV2Flag(true)
            ->setAllowedMentions(['parse' => []])
            ->addComponent($container);
    }

    public function getHelp(): string
    {
        return 'Provides statistics relating to the bots health.';
    }
}
