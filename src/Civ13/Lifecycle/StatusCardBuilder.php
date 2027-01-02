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

namespace Civ13\Lifecycle;

use Civ13\Civ13;
use Civ13\Exceptions\PartException;
use Civ13\Exceptions\VerifierException;
use Civ13\RoundStartTimestamp;
use Civ13\ServerPlayLink;
use Civ13\TownListing;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Channel\Channel;
use Discord\Parts\Channel\Message;
use Discord\Parts\Embed\Embed;
use Discord\Parts\Interactions\Interaction;
use Discord\WebSockets\Event;
use Psr\Log\LoggerInterface;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Builds Components V2 status cards and legacy embeds, manages round status message deduplication,
 * and registers the stateless Log button listener.
 */
final class StatusCardBuilder
{
    private ?string $lastRoundStateSig = null;

    public function __construct(
        private readonly string $key,
        private readonly string $name,
        private readonly string $ip,
        private readonly string $port,
        private readonly string $basedir,
        private readonly ?Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly ?LoopInterface $loop,
        private readonly ServerStatusService $statusService,
        private readonly \Closure $externalIpFn,
        private readonly \Closure $createEmbedFn,
        private readonly \Closure $thenFn,
        private readonly \Closure $varSaveFn,
        private readonly \Closure $verifyGetFn,
        private readonly \Closure $fileNavFn,
    ) {
    }

    public function createStatusCard(
        array &$s,
        ?ServerPlayLink $playLink,
        string $currentRound,
        ?array $status = null,
        ?array $round = null,
        ?string $display = null,
        bool $includeLogButton = false,
    ): Container {
        $isLocal = $this->ip === ($this->externalIpFn)();
        if ($status === null && ! $isLocal) {
            return $this->toStatusCard($s['players'], $playLink);
        }
        $status ??= $this->statusService->refreshLocalServerStatus($s);
        if ($display === null && $round === null) {
            $display = $this->statusService->displayData($s, $status);
        }

        $stateLabel = ServerStatusService::statusLabel($status);
        $accent = match ($stateLabel) {
            'Online' => 0x2ecc71,
            'Offline' => 0x4f545c,
            default => 0x95a5a6,
        };
        $dot = match ($stateLabel) {
            'Online' => '🟢',
            'Offline' => '⚫',
            default => '⚪',
        };
        $title = $s['following'] !== '' ? "{$this->name}: {$s['following']}" : $this->name;
        $host = $this->statusService->displayHost($isLocal);
        $data = $display !== null ? $this->statusService->heartbeatServerdata($display) : [];

        $meta = [];
        foreach (['map_name', 'epoch', 'season'] as $field) {
            if (isset($data[$field]) && $data[$field] !== '' && $data[$field] !== 'N/A' && ($field !== 'season' || $data[$field] !== '-')) {
                $meta[] = $data[$field];
            }
        }
        if (isset($data['round_timer']) && $data['round_timer'] !== '' && $data['round_timer'] !== 'N/A') {
            $meta[] = ServerStatusService::parseRoundTime($data['round_timer']);
        }

        $header = "## {$title}\n{$dot} **{$stateLabel}**" . ($meta !== [] ? ' · ' . implode(' · ', $meta) : '');
        $budget = 3800;
        $clip = static function (string $text, int $max) use (&$budget): string {
            $limit = min($max, $budget);
            if ($limit <= 0) {
                return '';
            }
            $out = mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, max(0, $limit - 1))) . '…';
            $budget -= mb_strlen($out);

            return $out;
        };

        $container = Container::new()->setAccentColor($accent);
        $headerText = $clip($header, 500);
        if ($playLink !== null) {
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($headerText))
                    ->setAccessory(Button::link($playLink->url)->setLabel('Play'))
            );
        } else {
            $container->addComponent(TextDisplay::new($headerText));
        }

        if (count($s['servers']) >= 2) {
            $serverChunks = ServerStatusService::serverFields($s['servers']);
            if ($serverChunks !== []) {
                $container->addComponent(Separator::new());
                foreach ($serverChunks as $index => [$fieldName, $fieldValue]) {
                    $block = ($index === 0 ? "### {$fieldName}\n" : '') . $fieldValue;
                    if (($text = $clip($block, 1100)) !== '') {
                        $container->addComponent(TextDisplay::new($text));
                    }
                }
            }
        }

        $addedWorldInfo = false;
        if ($s['roster'] !== null && $s['worlds']) {
            $grouped = count($s['shardHeartbeats']) > 0;
            if ($grouped || $s['roster']->total() > 0) {
                [$rosterName, $rosterValue] = $s['roster']->field($grouped);
                if (($text = $clip("### {$rosterName}\n{$rosterValue}", 1100)) !== '') {
                    $container->addComponent(Separator::new())->addComponent(TextDisplay::new($text));
                    $addedWorldInfo = true;
                }
            }
        } elseif (! $s['shardHeartbeats'] && isset($data['ckey_list'])) {
            $players = array_values(array_filter(array_map(static fn ($p): string => Civ13::sanitizeInput($p), explode('&', $data['ckey_list']))));
            if ($players !== []) {
                if (($text = $clip('### Players (' . count($players) . ")\n" . implode(', ', $players), 900)) !== '') {
                    $container->addComponent(Separator::new())->addComponent(TextDisplay::new($text));
                    $addedWorldInfo = true;
                }
            }
        }

        if ($townField = TownListing::field($s['towns'], count($s['shardHeartbeats']) > 0)) {
            if (($text = $clip("### {$townField[0]}\n{$townField[1]}", 900)) !== '') {
                if (! $addedWorldInfo) {
                    $container->addComponent(Separator::new());
                }
                $container->addComponent(TextDisplay::new($text));
            }
        }

        if ($round !== null) {
            $roundLines = ['**Start:** ' . RoundStartTimestamp::format($round['start'] ?? null) . ' · **End:** ' . ($round['end'] ?? 'Ongoing')];
            $players = array_keys($round['players'] ?? []);
            $roundLines[] = '**Participating Players (' . count($players) . '):** ' . ($players !== [] ? implode(', ', $players) : 'None');
            $discordIds = $this->resolveVerifiedDiscordMentions($players);
            if ($discordIds !== []) {
                $roundLines[] = '**Verified Players (' . count($discordIds) . '):** ' . implode(', ', $discordIds);
            }
            if (($text = $clip(implode("\n", $roundLines), 1100)) !== '') {
                $container->addComponent(Separator::new())->addComponent(TextDisplay::new($text));
            }
        }

        $footer = $round !== null ? "-# Round `{$currentRound}` · Host: {$host}" : "-# Host: {$host}";
        $footerText = $clip($footer, 250);
        if ($footerText !== '') {
            $container->addComponent(Separator::new());
            if ($includeLogButton && $round !== null && ! empty($round['log']) && ($log = str_replace('/', ';', "logs {$this->key}{$round['log']}"))) {
                $container->addComponent(
                    Section::new()
                        ->addComponent(TextDisplay::new($footerText))
                        ->setAccessory(
                            Button::new(Button::STYLE_SECONDARY, $log)
                                ->setLabel('Log')
                                ->setEmoji('📝')
                        )
                );
            } else {
                $container->addComponent(TextDisplay::new($footerText));
            }
        }

        return $container;
    }

    public function generateServerstatusCard(array &$s, ?ServerPlayLink $playLink, string $currentRound): Container
    {
        if ($this->ip !== ($this->externalIpFn)()) {
            return $this->toStatusCard($s['players'], $playLink);
        }

        return $this->createStatusCard($s, $playLink, $currentRound);
    }

    public function toStatusCard(array $players, ?ServerPlayLink $playLink): Container
    {
        $header = "## {$this->name}\n⚪ **Unknown** · `byond://{$this->ip}:{$this->port}`";
        $container = Container::new()->setAccentColor(0x95a5a6);
        if ($playLink !== null) {
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($header))
                    ->setAccessory(Button::link($playLink->url)->setLabel('Play'))
            );
        } else {
            $container->addComponent(TextDisplay::new($header));
        }

        $playerText = empty($players) ? 'N/A' : implode(', ', $players);
        $isLocal = $this->ip === ($this->externalIpFn)();
        $container->addComponents([
            Separator::new(),
            TextDisplay::new("**Last Known Players:** {$playerText}\n-# Host: {$this->statusService->displayHost($isLocal)}"),
        ]);

        return $container;
    }

    public function addPlayButton(MessageBuilder $builder, ?ServerPlayLink $playLink): MessageBuilder
    {
        if ($playLink !== null) {
            $builder->addComponent(ActionRow::new()->addComponent(Button::link($playLink->url)->setLabel('Play')));
        }

        return $builder;
    }

    public function createCurrentRoundEmbedMessageBuilder(
        array &$s,
        ?ServerPlayLink $playLink,
        string $currentRound,
        array $rounds,
        ?array $status = null,
    ): ?MessageBuilder {
        $status ??= $this->statusService->refreshLocalServerStatus($s);
        $builder = Civ13::createBuilder(true)->setIsComponentsV2Flag(true);
        $display = $this->statusService->displayData($s, $status);

        if ($s['following'] !== '') {
            return $builder->addComponent($this->createStatusCard($s, $playLink, $currentRound, $status, null, $display, false));
        }

        $round = ($display !== null && $currentRound !== '') ? ($rounds[$currentRound] ?? []) : null;

        return $builder->addComponent($this->createStatusCard($s, $playLink, $currentRound, $status, is_array($round) ? $round : null, $display, is_array($round)));
    }

    public function updateCurrentRoundEmbedMessageBuilder(
        array &$s,
        ?ServerPlayLink $playLink,
        string $currentRound,
        array $rounds,
        string $guildId,
        string $playercountChannelId,
        string $shardOf,
        ?string &$lastRoundCardHash,
        ?string &$currentRoundMessageId,
        callable $getRoundMessageIdFn,
        string $roundMessageIdFileName,
    ): PromiseInterface {
        if (! $guild = $this->discord?->guilds->get('id', $guildId)) {
            $this->logger->error($err = "Could not find Guild with ID `{$guildId}`");

            return reject(new PartException($err));
        }
        if (! $channel = $guild->channels->get('id', $playercountChannelId)) {
            $this->logger->error($err = "Could not find Channel with ID `{$playercountChannelId}`");

            return reject(new PartException($err));
        }

        $status = $this->statusService->refreshLocalServerStatus($s);
        if ($shardOf !== '' && $s['keptDown']) {
            $this->lastRoundStateSig = null;

            return $this->removeRoundMessage($channel, $lastRoundCardHash, $currentRoundMessageId, $getRoundMessageIdFn, $roundMessageIdFileName);
        }

        $display = $this->statusService->displayData($s, $status);
        $round = ($s['following'] === '' && $display !== null && $currentRound !== '') ? ($rounds[$currentRound] ?? []) : null;
        $roundMessageId = $getRoundMessageIdFn();
        $stateSig = $this->computeRoundStateSignature($s, $playLink, $currentRound, $status, $display, is_array($round) ? $round : null);
        if ($roundMessageId !== null && $lastRoundCardHash !== null && $this->lastRoundStateSig === $stateSig) {
            return resolve(null);
        }

        if (! $builder = $this->createCurrentRoundEmbedMessageBuilder($s, $playLink, $currentRound, $rounds, $status)) {
            $this->logger->debug("No current round embed for {$this->key} yet");

            return resolve(null);
        }

        $serialized = json_encode($builder, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $hash = is_string($serialized) ? hash('sha256', $serialized) : null;
        if ($roundMessageId !== null && $hash !== null && $lastRoundCardHash === $hash) {
            $this->lastRoundStateSig = $stateSig;

            return resolve(null);
        }

        $resend = function (?Message $message, callable $new) use (&$lastRoundCardHash): PromiseInterface {
            $lastRoundCardHash = null;
            $this->lastRoundStateSig = null;
            if ($message) {
                $message->delete();
            }

            return $new(new PartException("Failed to edit message current round message in {$this->key} ({$this->name})"));
        };
        $send = function (Message $message) use (&$lastRoundCardHash, &$currentRoundMessageId, $hash, $stateSig, $roundMessageIdFileName): bool {
            $lastRoundCardHash = $hash;
            $this->lastRoundStateSig = $stateSig;

            return ($this->varSaveFn)($roundMessageIdFileName, [$currentRoundMessageId = $message->id]);
        };
        $fail = function (\Throwable $error) use (&$lastRoundCardHash): PromiseInterface {
            $lastRoundCardHash = null;
            $this->lastRoundStateSig = null;

            return reject($error);
        };
        $new = fn (\Throwable $error): PromiseInterface => ($this->thenFn)($channel->sendMessage($builder), $send, $fail);
        $edit = fn (?Message $message = null): ?PromiseInterface => $message
            ? ($this->thenFn)(
                $message->edit($builder),
                function ($edited) use (&$lastRoundCardHash, $hash, $stateSig) {
                    $lastRoundCardHash = $hash;
                    $this->lastRoundStateSig = $stateSig;

                    return $edited;
                },
                fn (\Throwable $error) => $resend($message, $new)
            )
            : null;

        return $roundMessageId
            ? ($this->thenFn)($channel->messages->fetch($roundMessageId), $edit, $new)
            : ($this->thenFn)($channel->sendMessage($builder), $send, $fail);
    }

    public function currentRoundEmbedTimer(array &$timers, callable $updateFn): TimerInterface
    {
        if (! isset($timers['current_round_embed'])) {
            $updateFn()->then(null, fn (\Throwable $e) => $this->logger->warning("Current round status update failed for {$this->key}: {$e->getMessage()}"));
            $timers['current_round_embed'] = $this->loop->addPeriodicTimer(
                60,
                fn () => $updateFn()->then(null, fn (\Throwable $e) => $this->logger->warning("Current round status update failed for {$this->key}: {$e->getMessage()}"))
            );
        }

        return $timers['current_round_embed'];
    }

    public function registerLogButtonListener(bool &$registered, string $playercountChannelId, array $roleIds): void
    {
        if ($registered || $playercountChannelId === '') {
            return;
        }
        $registered = true;
        $prefix = "logs {$this->key};";
        $this->discord?->on(Event::INTERACTION_CREATE, function (Interaction $interaction) use ($playercountChannelId, $prefix, $roleIds): void {
            if ((string) ($interaction->channel_id ?? '') !== $playercountChannelId) {
                return;
            }
            $customId = $interaction->data['custom_id'] ?? null;
            if (! is_string($customId) || ! str_starts_with($customId, $prefix)) {
                return;
            }
            $interaction->acknowledge()->then(
                fn () => $this->interactionLogHandler($interaction, $roleIds),
                fn (\Throwable $e) => $this->logger->warning("Log button acknowledge failed for {$this->key}: {$e->getMessage()}")
            );
        });
    }

    public function interactionLogHandler(Interaction $interaction, array $roleIds): PromiseInterface
    {
        if (! $interaction->member->roles->has($roleIds['Admin'])) {
            return $interaction->sendFollowUpMessage(Civ13::createBuilder()->setContent('You do not have permission to use this command.'), true);
        }
        $tokens = explode(';', substr($interaction->data['custom_id'], strlen('logs ')));
        if ($this->basedir === '' || ! file_exists($this->basedir . Civ13::log_basedir)) {
            $this->logger->warning($error = 'Either basedir or `' . Civ13::log_basedir . '` is not defined or does not exist');

            return $interaction->sendFollowUpMessage(Civ13::createBuilder()->setContent($error), true);
        }

        unset($tokens[0]);
        $results = ($this->fileNavFn)($this->basedir . Civ13::log_basedir, $tokens);
        if (! $results[0]) {
            return $interaction->sendFollowUpMessage(Civ13::createBuilder()->setContent('No logs found.'), true);
        }

        return $interaction->sendFollowUpMessage(Civ13::createBuilder()->addFile($results[1], 'log.txt'), true);
    }

    public function generateServerstatusEmbed(array &$s): ?Embed
    {
        $isLocal = $this->ip === ($this->externalIpFn)();
        if (! $isLocal) {
            return $this->toEmbed($s['players']);
        }
        $status = $this->statusService->refreshLocalServerStatus($s);
        $embed = $this->heartbeatEmbed($s, $status, $isLocal);
        if (($display = $this->statusService->displayData($s, $status)) === null) {
            return $this->addRosterField($s, $embed);
        }
        $data = $this->statusService->heartbeatServerdata($display);
        if (isset($data['round_timer'])) {
            $embed->addFieldValues('Round Time', ServerStatusService::parseRoundTime($data['round_timer']), true);
        }
        if (isset($data['map_name'])) {
            $embed->addFieldValues('Map', $data['map_name'], true);
        }
        if (isset($data['epoch'])) {
            $embed->addFieldValues('Epoch', $data['epoch'], true);
        }
        if ($s['shardHeartbeats']) {
            $this->addRosterField($s, $embed);
            $this->addTownsField($s, $embed);
        } elseif (isset($data['ckey_list'])) {
            $players = array_filter(array_map(static fn ($p): string => Civ13::sanitizeInput($p), explode('&', $data['ckey_list'])));
            $embed->addFieldValues('Players (' . count($players) . ')', implode(', ', $players) ?: 'N/A', true);
        }
        if (! $s['shardHeartbeats']) {
            $this->addTownsField($s, $embed);
        }
        if (isset($data['season'])) {
            $embed->addFieldValues('Season', $data['season'], true);
        }

        return $embed;
    }

    public function toEmbed(array $players): Embed
    {
        $isLocal = $this->ip === ($this->externalIpFn)();

        return ($this->createEmbedFn)()
            ->setTitle($this->name)
            ->addFieldValues('Server URL', "byond://{$this->ip}:{$this->port}", false)
            ->addFieldValues('Host', $this->statusService->displayHost($isLocal), true)
            ->addFieldValues('Status', 'Unknown', true)
            ->addFieldValues('Last Known Players', empty($players) ? 'N/A' : implode(', ', $players), true);
    }

    private function heartbeatEmbed(array $s, array $status, bool $isLocal): Embed
    {
        $title = $s['following'] !== '' ? "{$this->name}: {$s['following']}" : $this->name;
        $embed = ($this->createEmbedFn)()
            ->setTitle($title)
            ->addFieldValues('Status', ServerStatusService::statusLabel($status), true)
            ->addFieldValues('Host', $this->statusService->displayHost($isLocal), true);
        if (count($s['servers']) >= 2) {
            foreach (ServerStatusService::serverFields($s['servers']) as [$name, $value, $inline]) {
                $embed->addFieldValues($name, $value, $inline);
            }
        }

        return $embed;
    }

    private function addRosterField(array $s, Embed $embed): Embed
    {
        if ($s['roster'] === null || ! $s['worlds']) {
            return $embed;
        }
        $grouped = count($s['shardHeartbeats']) > 0;
        if (! $grouped && $s['roster']->total() === 0) {
            return $embed;
        }
        [$name, $value] = $s['roster']->field($grouped);

        return $embed->addFieldValues($name, $value, ! $grouped);
    }

    private function addTownsField(array $s, Embed $embed): Embed
    {
        if (! $field = TownListing::field($s['towns'], count($s['shardHeartbeats']) > 0)) {
            return $embed;
        }

        return $embed->addFieldValues($field[0], $field[1], false);
    }

    private function removeRoundMessage(
        Channel $channel,
        ?string &$lastRoundCardHash,
        ?string &$currentRoundMessageId,
        callable $getRoundMessageIdFn,
        string $roundMessageIdFileName,
    ): PromiseInterface {
        $lastRoundCardHash = null;
        if (($roundMessageId = $getRoundMessageIdFn()) === null) {
            return resolve(null);
        }
        $currentRoundMessageId = null;
        ($this->varSaveFn)($roundMessageIdFileName, []);

        return ($this->thenFn)($channel->messages->fetch($roundMessageId), static fn (Message $message) => $message->delete(), static fn (\Throwable $error) => null);
    }

    /** @return list<string> */
    private function resolveVerifiedDiscordMentions(array $players): array
    {
        if ($players === []) {
            return [];
        }
        $ids = [];
        foreach ($players as $c) {
            try {
                $item = ($this->verifyGetFn)($c);
                if (is_array($item) && isset($item['discord'])) {
                    $ids[] = "<@{$item['discord']}>";
                }
            } catch (VerifierException) {
                return [];
            }
        }

        return $ids;
    }

    private function computeRoundStateSignature(
        array $s,
        ?ServerPlayLink $playLink,
        string $currentRound,
        array $status,
        ?string $display,
        ?array $round,
    ): string {
        $isLocal = $this->ip === ($this->externalIpFn)();
        $serverSummary = [];
        foreach ($s['servers'] as $srv) {
            $serverSummary[] = ($srv['name'] ?? '') . ':' . ($srv['state'] ?? '') . ':' . count($srv['players'] ?? []);
        }
        $worldSummary = [];
        foreach ($s['worlds'] as $w) {
            $worldSummary[] = ($w['name'] ?? '') . ':' . ($w['state'] ?? '') . ':' . implode(',', $w['players'] ?? []);
        }

        return hash('sha256', json_encode([
            $s['following'],
            $this->name,
            $this->statusService->displayHost($isLocal),
            $playLink?->url,
            $status['state'] ?? '',
            $display,
            $serverSummary,
            $worldSummary,
            $s['towns'],
            $currentRound,
            $round !== null ? [
                $round['start'] ?? null,
                $round['end'] ?? null,
                array_keys($round['players'] ?? []),
                $round['log'] ?? null,
            ] : null,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
    }
}
