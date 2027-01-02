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
use Civ13\HttpHandler;
use Civ13\OSFunctions;
use Discord\Discord;
use Discord\Parts\Channel\Message;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Http\Message\Response as HttpResponse;
use React\Promise\PromiseInterface;

/**
 * Registers administrative, maintenance, message-sender, and log-viewer routes.
 */
final class AdminRouteController
{
    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly HttpHandler $httpHandler,
        private readonly DwaRouteController $dwaController,
        private readonly int $httpPort,
        private readonly \Closure $channelId,
        private readonly \Closure $technicianId,
        private readonly \Closure $githubUrl,
        private readonly \Closure $embedFooter,
        private readonly \Closure $createEmbed,
        private readonly \Closure $sendMessage,
        private readonly \Closure $adminlistUpdate,
        private readonly \Closure $restart,
        private readonly \Closure $restartMessage,
        private readonly \Closure $setRestartMessage,
        private readonly \Closure $cancelRestartPendingTimer,
    ) {
    }

    public function registerRoutes(): void
    {
        $this->httpHandler
            ->offsetSet('/get-channels', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => HttpResponse::html(BotlogRenderer::renderChannelsHtml($this->discord)), true)
            ->offsetSet('/send-message', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleSendMessage($r), true)
            ->offsetSet('/send-embed', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleSendEmbed($r), true)
            ->offsetSet('/reset', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleBackgroundMaint('git reset --hard origin/main', 'Forcefully moving the HEAD back to origin/main...'), true)
            ->offsetSet('/githubupdated', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleGithubUpdated($r, $e))
            ->offsetSet('/cancelupdaterestart', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleCancelUpdateRestart())
            ->offsetSet('/pull', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleBackgroundMaint('git pull', 'Updating code from GitHub...'), true)
            ->offsetSet('/update', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleBackgroundMaint('composer update', 'Updating dependencies...'), true)
            ->offsetSet('/restart', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleRestart(), true)
            ->offsetSet('/kill', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleKill(), true)
            ->offsetSet('/clearenv', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleClearEnv(), true)
            ->offsetSet('/updateadmins', fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->queueAdminListUpdate(), true)
            ->offsetSets(['/botlog', '/botlog2'], fn (ServerRequestInterface $r, string $e, bool $w): HttpResponse => $this->handleBotlog($e), true);

        $this->dwaController->registerRoute();
    }

    private function handleSendMessage(ServerRequestInterface $request): HttpResponse
    {
        $params = $request->getQueryParams();
        $channelId = $params['channel'] ?? null;
        if (! $channelId || ! $channel = $this->discord->getChannel($channelId)) {
            return HttpResponse::json(['error' => "Channel `$channelId` not found"]);
        }
        if (! $channel->isTextBased()) {
            return HttpResponse::json(['error' => "Cannot send messages to channel `$channelId`"]);
        }
        $message = $params['message'] ?? null;
        if (! $message) {
            return HttpResponse::json(['error' => 'Message not found']);
        }
        $channel->sendMessage($message);

        return HttpResponse::json(['success' => true]);
    }

    private function handleSendEmbed(ServerRequestInterface $request): HttpResponse
    {
        $params = $request->getQueryParams();
        $channelId = $params['channel'] ?? null;
        if (! $channel = $this->discord->getChannel($channelId)) {
            return HttpResponse::json(['error' => "Channel `$channelId` not found"]);
        }
        if (! $channel->isTextBased()) {
            return HttpResponse::json(['error' => "Cannot send messages to channel `$channelId`"]);
        }
        $content = $params['message'] ?? '';
        if (! $content) {
            return HttpResponse::json(['error' => 'Message not found']);
        }

        $builder = Civ13::createBuilder();
        $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $discordId = $this->dwaController->discordIdForIp($ip);
        if ($discordId !== null && $user = $this->discord->users->get('id', $discordId)) {
            $builder->addEmbed(
                ($this->createEmbed)()
                    ->setAuthor("{$user->username} ({$user->id})", $user->avatar)
                    ->addField('Message', $content)
                    ->setFooter(($this->embedFooter)())
            );
        } else {
            $builder->setContent($content);
            $this->logger->info('Either the IP was not associated with a user or no user could be found.');
            $this->logger->info("IP: {$ip}");
            if ($discordId !== null) {
                $this->logger->info("Discord ID: {$discordId}");
            }
        }
        $channel->sendMessage($builder);

        return HttpResponse::json(['success' => true]);
    }

    private function handleBackgroundMaint(string $command, string $message): HttpResponse
    {
        if (! OSFunctions::legacyShellAvailable()) {
            return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        OSFunctions::execInBackground($command);
        if (($staffBot = ($this->channelId)('staff_bot')) !== null && $channel = $this->discord->getChannel($staffBot)) {
            ($this->sendMessage)($channel, $message);
        }

        return HttpResponse::plaintext($message);
    }

    private function handleGithubUpdated(ServerRequestInterface $request, string $endpoint): HttpResponse
    {
        if (! OSFunctions::legacyShellAvailable()) {
            return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $secret = (string) getenv('github_secret');
        $body = (string) $request->getBody();
        $sig256 = $request->getHeaderLine('X-Hub-Signature-256');
        $sig1 = $request->getHeaderLine('X-Hub-Signature');
        $valid = $secret !== '' && (
            ($sig256 !== '' && hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $sig256))
            || ($sig1 !== '' && hash_equals('sha1='.hash_hmac('sha1', $body, $secret), $sig1))
        );

        $staffBot = ($this->channelId)('staff_bot');
        if (! $valid) {
            $meta = json_encode([
                'delivery' => $request->getHeaderLine('X-GitHub-Delivery'),
                'event' => $request->getHeaderLine('X-GitHub-Event'),
                'ua' => $request->getHeaderLine('User-Agent'),
                'has_sig' => $sig256 !== '' || $sig1 !== '',
                'secret_configured' => $secret !== '',
            ]);
            $this->logger->warning("Rejected unsigned/invalid webhook on `$endpoint`: $meta");
            $techId = ($this->technicianId)();
            $techPing = $techId !== null ? "<@{$techId}>, " : '';
            if ($staffBot !== null && $channel = $this->discord->getChannel($staffBot)) {
                ($this->sendMessage)($channel, $techPing."Rejected unsigned/invalid webhook on `$endpoint` endpoint.");
            }

            return new HttpResponse(HttpResponse::STATUS_UNAUTHORIZED);
        }
        if ($staffBot === null || ! $channel = $this->discord->getChannel($staffBot)) {
            return HttpResponse::plaintext('Discord Channel Not Found')->withStatus(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }

        $existing = ($this->restartMessage)();
        $promise = $existing instanceof Message
            ? $existing->edit(Civ13::createBuilder()->setContent('Updating code from GitHub... (1/2)'))
            : ($this->sendMessage)($channel, 'Updating code from GitHub... (1/2)');
        $promise->then(static fn (Message $message) => OSFunctions::execInBackground('git pull'));
        $this->discord->getLoop()->addTimer(
            5,
            fn (): PromiseInterface => $promise
                ->then(static fn (Message $message): PromiseInterface => $message->edit(Civ13::createBuilder()->setContent('Forcefully moving the HEAD back to origin/main... (2/2)')))
                ->then(fn (Message $message) => ($this->setRestartMessage)($message))
                ->then(static fn () => OSFunctions::execInBackground('git reset --hard origin/main'))
        );

        return new HttpResponse(HttpResponse::STATUS_OK);
    }

    private function handleCancelUpdateRestart(): HttpResponse
    {
        if (! OSFunctions::legacyShellAvailable()) {
            return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        if (($this->cancelRestartPendingTimer)()) {
            $existing = ($this->restartMessage)();
            if ($existing instanceof Message) {
                $existing->edit(Civ13::createBuilder()->setContent('Restart cancelled.'));
            }

            return HttpResponse::plaintext('Restart cancelled.');
        }

        return HttpResponse::plaintext('No restart pending.');
    }

    private function handleRestart(): HttpResponse
    {
        if (! OSFunctions::legacyShellAvailable()) {
            return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $message = 'Manually Restarting...';
        $existing = ($this->restartMessage)();
        if ($existing instanceof Message) {
            $existing->edit(Civ13::createBuilder()->setContent('Manually Restarting...'))->then(fn () => ($this->restart)());

            return HttpResponse::plaintext($message);
        }
        if (($staffBot = ($this->channelId)('staff_bot')) !== null && $channel = $this->discord->getChannel($staffBot)) {
            ($this->sendMessage)($channel, $message)->then(fn () => ($this->restart)());
        }

        return HttpResponse::plaintext($message);
    }

    private function handleKill(): HttpResponse
    {
        if (! OSFunctions::legacyShellAvailable()) {
            return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        $this->discord->getLoop()->addTimer(3, fn () => ($this->restart)());

        return HttpResponse::plaintext('Shutting down...');
    }

    private function handleClearEnv(): HttpResponse
    {
        if (! OSFunctions::legacyShellAvailable()) {
            return HttpResponse::plaintext('Legacy maintenance is unavailable in Windows/portable mode.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        if (file_exists($env = getcwd().'/.env')) {
            file_put_contents($env, '');
        }

        return HttpResponse::plaintext('Clearing .env...');
    }

    private function queueAdminListUpdate(): HttpResponse
    {
        $completed = false;
        $failed = false;
        try {
            ($this->adminlistUpdate)()->then(
                static function () use (&$completed): void {
                    $completed = true;
                },
                function (\Throwable $error) use (&$failed): void {
                    $failed = true;
                    $this->logger->error('Admin list refresh failed; some destinations may already have changed: '.$error->getMessage());
                }
            );
        } catch (\Throwable $error) {
            $this->logger->error('Admin list refresh could not be queued: '.$error->getMessage());

            return HttpResponse::plaintext('Unable to queue admin list refresh')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        if ($failed) {
            return HttpResponse::plaintext('Admin list refresh failed; some destinations may already have changed.')->withStatus(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
        }
        if ($completed) {
            return HttpResponse::plaintext('Admin lists updated.')->withStatus(HttpResponse::STATUS_OK);
        }

        return HttpResponse::plaintext('Admin list refresh queued; completion has not been observed.')->withStatus(HttpResponse::STATUS_ACCEPTED);
    }

    private function handleBotlog(string $endpoint): HttpResponse
    {
        if (! $return = @file_get_contents($fp = 'output.log')) {
            return $this->httpHandler->__throwError("Unable to access `$fp`", HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }

        return HttpResponse::html(BotlogRenderer::renderBotlogHtml(
            $return,
            $endpoint,
            (string) ($this->githubUrl)(),
            (string) ($this->discord->username ?? 'Bot'),
            $this->httpPort
        ));
    }
}
