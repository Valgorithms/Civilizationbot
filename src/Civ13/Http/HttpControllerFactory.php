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

namespace Civ13\Http;

use Civ13\Civ13;
use Civ13\DiscordEntry;
use Civ13\GameServer;
use Civ13\Http\Webhook\ChatWebhookController;
use Civ13\Http\Webhook\NoticeWebhookController;
use Civ13\Http\Webhook\StaffLogWebhookController;
use Civ13\Http\Webhook\TicketWebhookController;
use Civ13\Http\Webhook\VerificationWebhookController;
use Civ13\Http\Webhook\VoiceWebhookController;
use Civ13\HttpHandler;
use Civ13\Verifier;
use Discord\Discord;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use Psr\Log\LoggerInterface;
use React\EventLoop\TimerInterface;

/**
 * Instantiates HTTP route and webhook controllers with narrow collaborator closures
 * without storing circular back-references to Civ13.
 */
final class HttpControllerFactory
{
    public string $epoch = '';
    public ?VoiceWebhookController $voice = null;
    public ?ChatWebhookController $chat = null;
    public ?TicketWebhookController $ticket = null;
    public ?NoticeWebhookController $notice = null;
    public ?StaffLogWebhookController $staffLog = null;
    public ?VerificationWebhookController $verification = null;
    public ?AdminRouteController $admin = null;
    public ?SiteRouteController $site = null;

    public function sync(
        \Closure $civ13Provider,
        ?Discord $discord,
        ?LoggerInterface $logger,
        ?HttpHandler $httpHandler,
    ): void {
        $civ13 = $civ13Provider();
        $nextEpoch = (isset($civ13) ? spl_object_id($civ13) : 0)
            .':'.($discord !== null ? spl_object_id($discord) : 0)
            .':'.($logger !== null ? spl_object_id($logger) : 0)
            .':'.($httpHandler !== null ? spl_object_id($httpHandler) : 0);
        if ($this->epoch === $nextEpoch) {
            return;
        }
        $this->epoch = $nextEpoch;
        $this->voice = null;
        $this->chat = null;
        $this->ticket = null;
        $this->notice = null;
        $this->staffLog = null;
        $this->verification = null;
        $this->admin = null;
        $this->site = null;
    }

    public static function resolveDiscord(?Discord $discord, Civ13 $civ13): Discord
    {
        return $discord ?? ($civ13->discord ?? (new \ReflectionClass(Discord::class))->newInstanceWithoutConstructor());
    }

    public static function resolveLogger(?LoggerInterface $logger, Civ13 $civ13): LoggerInterface
    {
        return $logger ?? ($civ13->logger ?? new Logger('http', [new NullHandler()]));
    }

    public function voice(\Closure $civ13Provider, ?Discord $discord, ?LoggerInterface $logger): VoiceWebhookController
    {
        $civ13 = $civ13Provider();

        return $this->voice ??= new VoiceWebhookController(
            discord: self::resolveDiscord($discord, $civ13),
            logger: self::resolveLogger($logger, $civ13),
            option: static fn (string $k, mixed $d = null): mixed => $civ13Provider()->options[$k] ?? $d,
            gameserver: static fn (string $k): ?GameServer => $civ13Provider()->enabled_gameservers[$k] ?? null,
            loop: $civ13->loop ?? null,
        );
    }

    public function chat(\Closure $civ13Provider, ?Discord $discord, ?LoggerInterface $logger): ChatWebhookController
    {
        $civ13 = $civ13Provider();

        return $this->chat ??= new ChatWebhookController(
            discord: self::resolveDiscord($discord, $civ13),
            logger: self::resolveLogger($logger, $civ13),
            option: static fn (string $k, mixed $d = null): mixed => $civ13Provider()->options[$k] ?? $d,
            roleId: static fn (string $k): ?string => $civ13Provider()->role_ids[$k] ?? null,
            channelId: static fn (string $k): ?string => $civ13Provider()->channel_ids[$k] ?? null,
            isParoled: static fn (string $ckey): bool => isset($civ13Provider()->paroled[$ckey]),
            gameserver: static fn (string $k): ?GameServer => $civ13Provider()->enabled_gameservers[$k] ?? null,
            sendMessage: static fn ($ch, $msg, string $file = 'message.txt', bool $prevent = false) => $civ13Provider()->sendMessage($ch, $msg, $file, $prevent),
            scrutinizeCkey: static fn (string $ckey) => $civ13Provider()->moderator->scrutinizeCkey($ckey),
            socialLobbiesProvider: fn () => $this->voice($civ13Provider, $discord, $logger)->socialLobbies(),
            teamChatProvider: fn () => $this->voice($civ13Provider, $discord, $logger)->teamChat(),
        );
    }

    public function ticket(\Closure $civ13Provider, ?Discord $discord, ?LoggerInterface $logger): TicketWebhookController
    {
        $civ13 = $civ13Provider();

        return $this->ticket ??= new TicketWebhookController(
            discord: self::resolveDiscord($discord, $civ13),
            logger: self::resolveLogger($logger, $civ13),
            option: static fn (string $k, mixed $d = null): mixed => $civ13Provider()->options[$k] ?? $d,
            roleId: static fn (string $k): ?string => $civ13Provider()->role_ids[$k] ?? null,
            channelId: static fn (string $k): ?string => $civ13Provider()->channel_ids[$k] ?? null,
            gameserver: static fn (string $k): ?GameServer => $civ13Provider()->enabled_gameservers[$k] ?? null,
            verifierGet: static fn (string $d, mixed $k): mixed => isset($civ13Provider()->verifier) ? $civ13Provider()->verifier->get($d, $k) : null,
            mailProvider: static fn (): ?\Civ13\World\NoticeThreads => \Civ13\World\NoticeThreads::forBot($civ13Provider()),
            varLoad: static fn (string $f): ?array => $civ13Provider()->VarLoad($f),
            varSave: static fn (string $f, array $a): bool => $civ13Provider()->VarSave($f, $a),
            commandRoot: static fn (): string => $civ13Provider()->command_root ?? \Civ13\Command\Registry::ROOT,
            passiveGuildEvents: static fn (): bool => $civ13Provider()->passive_guild_events,
        );
    }

    public function notice(\Closure $civ13Provider, ?Discord $discord, ?LoggerInterface $logger, \Closure $deferProvider): NoticeWebhookController
    {
        $civ13 = $civ13Provider();

        return $this->notice ??= new NoticeWebhookController(
            discord: self::resolveDiscord($discord, $civ13),
            logger: self::resolveLogger($logger, $civ13),
            option: static fn (string $k, mixed $d = null): mixed => $civ13Provider()->options[$k] ?? $d,
            roleId: static fn (string $k): ?string => $civ13Provider()->role_ids[$k] ?? null,
            gameserver: static fn (string $k): ?GameServer => $civ13Provider()->enabled_gameservers[$k] ?? null,
            sendMessage: static fn ($ch, $msg, string $file = 'message.txt', bool $prevent = false) => $civ13Provider()->sendMessage($ch, $msg, $file, $prevent),
            noticesProvider: static fn (): \Civ13\World\Notices => \Civ13\World\Notices::forBot($civ13Provider()),
            deferProvider: $deferProvider,
        );
    }

    public function staffLog(\Closure $civ13Provider, ?Discord $discord, ?LoggerInterface $logger): StaffLogWebhookController
    {
        $civ13 = $civ13Provider();

        return $this->staffLog ??= new StaffLogWebhookController(
            discord: self::resolveDiscord($discord, $civ13),
            logger: self::resolveLogger($logger, $civ13),
            option: static fn (string $k, mixed $d = null): mixed => $civ13Provider()->options[$k] ?? $d,
            roleId: static fn (string $k): ?string => $civ13Provider()->role_ids[$k] ?? null,
            channelId: static fn (string $k): ?string => $civ13Provider()->channel_ids[$k] ?? null,
            guildId: static fn (): string => $civ13Provider()->civ13_guild_id ?? '',
            sendMessage: static fn ($ch, $msg, string $file = 'message.txt', bool $prevent = false) => $civ13Provider()->sendMessage($ch, $msg, $file, $prevent),
            verifierGet: static fn (string $d, mixed $k): mixed => isset($civ13Provider()->verifier) ? $civ13Provider()->verifier->get($d, $k) : null,
            loop: $civ13->loop ?? null,
        );
    }

    public function verification(\Closure $civ13Provider, ?LoggerInterface $logger): VerificationWebhookController
    {
        $civ13 = $civ13Provider();

        return $this->verification ??= new VerificationWebhookController(
            logger: self::resolveLogger($logger, $civ13),
            option: static fn (string $k, mixed $d = null): mixed => $civ13Provider()->options[$k] ?? $d,
            verifier: static fn (): ?Verifier => $civ13Provider()->verifier ?? null,
            discordEntry: static fn (): DiscordEntry => $civ13Provider()->discordEntry(),
            webProfiles: static fn (): \Civ13\Character\WebProfiles => \Civ13\Character\WebProfiles::forBot($civ13Provider()),
            browser: static fn () => $civ13Provider()->browser,
        );
    }

    public function admin(\Closure $civ13Provider, ?Discord $discord, ?LoggerInterface $logger, HttpHandler $httpHandler, string $webAddress, int $httpPort): AdminRouteController
    {
        $civ13 = $civ13Provider();
        $resolvedDiscord = self::resolveDiscord($discord, $civ13);
        $resolvedLogger = self::resolveLogger($logger, $civ13);
        $dwa = new DwaRouteController(
            discord: $resolvedDiscord,
            logger: $resolvedLogger,
            httpHandler: $httpHandler,
            webAddress: $webAddress,
            httpPort: $httpPort,
            civ13Provider: $civ13Provider,
            channelId: static fn (string $k): ?string => $civ13Provider()->channel_ids[$k] ?? null,
            technicianId: static fn (): ?string => $civ13Provider()->technician_id ?? null,
            sendMessage: static fn ($ch, $msg, string $file = 'message.txt', bool $prevent = false) => $civ13Provider()->sendMessage($ch, $msg, $file, $prevent),
            verifierGet: static fn (string $d, mixed $k): mixed => isset($civ13Provider()->verifier) ? $civ13Provider()->verifier->get($d, $k) : null,
            loop: $civ13->loop ?? null,
        );

        return $this->admin ??= new AdminRouteController(
            discord: $resolvedDiscord,
            logger: $resolvedLogger,
            httpHandler: $httpHandler,
            dwaController: $dwa,
            httpPort: $httpPort,
            channelId: static fn (string $k): ?string => $civ13Provider()->channel_ids[$k] ?? null,
            technicianId: static fn (): ?string => $civ13Provider()->technician_id ?? null,
            githubUrl: static fn (): string => $civ13Provider()->github ?? '',
            embedFooter: static fn (): string => $civ13Provider()->embed_footer ?? '',
            createEmbed: static fn () => $civ13Provider()->createEmbed(),
            sendMessage: static fn ($ch, $msg, string $file = 'message.txt', bool $prevent = false) => $civ13Provider()->sendMessage($ch, $msg, $file, $prevent),
            adminlistUpdate: static fn () => $civ13Provider()->adminlistUpdate(),
            restart: static fn () => $civ13Provider()->restart(),
            restartMessage: static fn () => $civ13Provider()->restart_message ?? null,
            setRestartMessage: static fn ($m) => $civ13Provider()->restart_message = $m,
            cancelRestartPendingTimer: static function () use ($civ13Provider, $resolvedDiscord): bool {
                $bot = $civ13Provider();
                if (isset($bot->timers['restart_pending']) && $bot->timers['restart_pending'] instanceof TimerInterface) {
                    $resolvedDiscord->getLoop()->cancelTimer($bot->timers['restart_pending']);
                    unset($bot->timers['restart_pending']);

                    return true;
                }

                return false;
            },
        );
    }

    public function site(\Closure $civ13Provider, ?Discord $discord, ?LoggerInterface $logger, HttpHandler $httpHandler, string $basedir, int $httpPort): SiteRouteController
    {
        $civ13 = $civ13Provider();

        return $this->site ??= new SiteRouteController(
            discord: self::resolveDiscord($discord, $civ13),
            logger: self::resolveLogger($logger, $civ13),
            httpHandler: $httpHandler,
            basedir: $basedir,
            httpPort: $httpPort,
            option: static fn (string $k, mixed $d = null): mixed => $civ13Provider()->options[$k] ?? $d,
            channelId: static fn (string $k): ?string => $civ13Provider()->channel_ids[$k] ?? null,
            gameservers: static fn (): array => $civ13Provider()->enabled_gameservers ?? [],
            verifier: static fn (): ?Verifier => $civ13Provider()->verifier ?? null,
            ss14verifier: static fn () => $civ13Provider()->ss14verifier ?? null,
            calendarSync: static fn () => $civ13Provider()->calendarSync ?? null,
            githubUrl: static fn (): string => $civ13Provider()->github ?? '',
            discordInvite: static fn (): string => $civ13Provider()->discord_invite ?? '',
            createEmbed: static fn () => $civ13Provider()->createEmbed(),
            loop: $civ13->loop ?? null,
        );
    }
}
