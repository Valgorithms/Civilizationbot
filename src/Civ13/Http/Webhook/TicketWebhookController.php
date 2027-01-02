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

namespace Civ13\Http\Webhook;

use Civ13\GameServer;
use Civ13\Http\RequestContext;
use Civ13\Tickets;
use Discord\Discord;
use Discord\Parts\Channel\Message;
use Discord\Parts\User\Member;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Http\Message\Response as HttpResponse;
use React\Promise\PromiseInterface;

/**
 * Handles admin/mentor help ticket webhooks, Discord thread replies/buttons, and #mail clip deliveries.
 */
final class TicketWebhookController
{
    private ?Tickets $tickets = null;

    public function __construct(
        private readonly Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly \Closure $option,
        private readonly \Closure $roleId,
        private readonly \Closure $channelId,
        private readonly \Closure $gameserver,
        private readonly \Closure $verifierGet,
        private readonly \Closure $mailProvider,
        private readonly \Closure $varLoad,
        private readonly \Closure $varSave,
        private readonly \Closure $commandRoot,
        private readonly \Closure $passiveGuildEvents,
    ) {
    }

    public function handleTicketWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        $secret = ($this->option)('http_key', '');
        $supplied = $request->getQueryParams()['key'] ?? null;
        if (! is_string($secret) || $secret === '' || ! is_string($supplied) || ! hash_equals($secret, $supplied) || $gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (! $event = Tickets::parse(RequestContext::decodeParamData($request))) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        if ($tickets = $this->tickets()) {
            $tickets->event($gameserver->key, $event);
        }

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function handleMailClipWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        if ($gameserver->legacy_relay) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $clip = Tickets::parseMailClip(RequestContext::decodeParamData($request));
        if ($clip === null) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }
        $mail = ($this->mailProvider)();
        if ($mail === null) {
            return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
        }
        $serverName = is_string($gameserver->name ?? null) && trim($gameserver->name) !== ''
            ? $gameserver->name
            : (string) ($gameserver->key ?? '');
        $content = Tickets::formatMailClip($clip, $serverName !== '' ? $serverName : null);
        $allowedMentions = $clip['ping_member']
            ? ['parse' => [], 'users' => [$clip['discord_id']]]
            : ['parse' => []];

        $builder = \Discord\Builders\MessageBuilder::new()
            ->setContent($content)
            ->setAllowedMentions($allowedMentions);

        $mail->send($clip['discord_id'], $builder)->then(null, static fn () => null);

        return new HttpResponse(HttpResponse::STATUS_ACCEPTED);
    }

    public function listenForTickets(): void
    {
        $this->discord->on('message', function (Message $message): void {
            if (! ($this->passiveGuildEvents)() || $this->tickets === null || $message->author?->bot || $message->webhook_id) {
                return;
            }
            $this->tickets->fromDiscord(
                (string) $message->channel_id,
                (string) $message->author->id,
                (string) ($message->member->nick ?? $message->author->global_name ?? $message->author->username),
                $this->ticketStaff($message->member),
                (string) $message->content
            );
        });

        $this->discord->on(\Discord\WebSockets\Event::INTERACTION_CREATE, function (\Discord\Parts\Interactions\Interaction $interaction): void {
            $id = $interaction->data->custom_id ?? null;
            $commandRoot = ($this->commandRoot)();
            $ticketPrefix = $commandRoot === \Civ13\Command\Registry::ROOT ? 'ticket:' : "{$commandRoot}_ticket:";
            if ($this->tickets === null || ! is_string($id) || ! str_starts_with($id, $ticketPrefix)) {
                return;
            }
            [, $action, $handle] = array_pad(explode(':', $id, 3), 3, '');
            $reply = fn (string $text) => $interaction->respondWithMessage(\Discord\Builders\MessageBuilder::new()->setContent($text), true)
                ->then(null, fn (\Throwable $e) => $this->logger->warning('Ticket button reply failed: '.$e->getMessage()));
            if (! $this->ticketStaff($interaction->member)) {
                $reply('Only staff can use these buttons.');

                return;
            }
            $name = (string) ($interaction->member->nick ?? $interaction->user->global_name ?? $interaction->user->username);
            $result = $this->tickets->button($handle, $action, $name);
            $reply($result ?? 'This ticket is no longer tracked (the bot restarted). Close it in game.');
            if ($result !== null && ($ticket = $this->tickets->ticket($handle)) !== null && $interaction->channel_id && ($interaction->message->id ?? null)) {
                $statusLine = $action === 'claim'
                    ? "Claimed by **{$name}**"
                    : ucfirst($ticket['state'])." by **{$name}**";
                $this->discord->getHttpClient()->patch(
                    \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGE, (string) $interaction->channel_id, (string) $interaction->message->id),
                    self::ticketCard($handle, $ticket['kind'], $ticket['ckey'], $statusLine, $ticket['state'], $commandRoot)
                )->then(null, fn (\Throwable $e) => $this->logger->debug('Ticket card update skipped: '.$e->getMessage()));
            }
        });
    }

    public static function ticketCard(
        string $handle,
        string $kind,
        ?string $ckey = null,
        ?string $statusLine = null,
        string $state = 'open',
        string $commandRoot = \Civ13\Command\Registry::ROOT,
    ): array {
        $ticketPrefix = $commandRoot === \Civ13\Command\Registry::ROOT ? 'ticket:' : "{$commandRoot}_ticket:";
        $customIdPrefix = \Civ13\Command\CustomId::prefixForRoot($commandRoot);
        $closed = $state !== 'open';
        $button = static function (string $action, string $label, int $style) use ($handle, $closed, $ticketPrefix): array {
            $b = ['type' => 2, 'style' => $style, 'label' => $label, 'custom_id' => "{$ticketPrefix}{$action}:{$handle}"];
            if ($closed) {
                $b['disabled'] = true;
            }

            return $b;
        };

        $accent = match ($state) {
            'resolved' => 0x2ecc71,
            'closed' => 0x4f545c,
            'rejected' => 0xd83c3e,
            default => 0x5865f2,
        };

        $content = ($kind === 'mhelp' ? '### Mentor help' : '### Admin help')
            ."\nReplies posted here reach the player in game. Close the ticket with a button when it is done.";
        if ($statusLine !== null && trim($statusLine) !== '') {
            $content .= "\n\n".trim($statusLine);
        }

        $buttons = [
            $button('claim', 'Claim', 2),
            $button('resolved', 'Resolved', 3),
            $button('closed', 'Close', 2),
            $button('rejected', 'Reject', 4),
        ];

        if ($ckey !== null) {
            $lowerCkey = strtolower(trim($ckey));
            if ($lowerCkey !== '' && \Civ13\Command\CustomId::validValue('o_'.$lowerCkey)) {
                $buttons[] = [
                    'type' => 2,
                    'style' => 2,
                    'label' => 'Player Dossier',
                    'custom_id' => \Civ13\Command\CustomId::act(\Civ13\Command\Actions\StaffPlayer::KEY, 'o_'.$lowerCkey, $customIdPrefix),
                ];
            }
        }

        return [
            'flags' => 1 << 15,
            'allowed_mentions' => ['parse' => []],
            'components' => [[
                'type' => 17,
                'accent_color' => $accent,
                'components' => [
                    ['type' => 10, 'content' => $content],
                    ['type' => 1, 'components' => $buttons],
                ],
            ]],
        ];
    }

    private function tickets(): ?Tickets
    {
        if ($this->tickets !== null) {
            return $this->tickets;
        }
        $ticketsChannel = ($this->channelId)('tickets');
        if (empty($ticketsChannel)) {
            return null;
        }
        $mentorChannel = ($this->channelId)('mentor_tickets');
        $http = $this->discord->getHttpClient();
        $server = $this->gameserver;
        $none = ['parse' => []];

        return $this->tickets = new Tickets(
            openThread: static fn (string $kind, string $name): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_THREADS, ($kind === 'mhelp' && ! empty($mentorChannel)) ? $mentorChannel : $ticketsChannel),
                ['name' => $name, 'type' => 12, 'invitable' => false, 'auto_archive_duration' => 1440]
            )->then(static fn ($thread): string => (string) $thread->id),
            post: static fn (string $thread, string $text): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGES, $thread),
                ['content' => mb_substr($text, 0, 2000), 'allowed_mentions' => $none]
            ),
            postCard: fn (string $thread, string $handle, string $kind, ?string $ckey = null): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGES, $thread),
                self::ticketCard($handle, $kind, $ckey, null, 'open', ($this->commandRoot)())
            ),
            addMember: static fn (string $thread, string $user): PromiseInterface => $http->put(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::THREAD_MEMBER, $thread, $user)
            ),
            setClosed: static fn (string $thread, bool $closed): PromiseInterface => $http->patch(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::THREAD, $thread),
                ['archived' => $closed, 'locked' => $closed]
            ),
            discordOf: function (string $ckey): ?string {
                try {
                    $item = ($this->verifierGet)('ss13', $ckey);
                } catch (\Throwable) {
                    return null;
                }

                return is_array($item) && isset($item['discord']) ? (string) $item['discord'] : null;
            },
            toPlayer: static fn (string $key, string $ckey, string $sender, string $text): bool => (bool) $server($key)?->DirectMessage($text, $sender, $ckey),
            toStaff: static fn (string $key, string $sender, string $text): bool => (bool) $server($key)?->AdminMessage($text, $sender),
            closeInGame: static fn (string $key, string $closer, string $ckey, string $how, string $id): bool => (bool) $server($key)?->TicketClose($closer, $ckey, $how, $id),
            notify: static fn (string $user, string $text): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::USER_CURRENT_CHANNELS,
                ['recipient_id' => $user]
            )->then(static fn ($dm): PromiseInterface => $http->post(
                \Discord\Http\Endpoint::bind(\Discord\Http\Endpoint::CHANNEL_MESSAGES, (string) $dm->id),
                ['content' => mb_substr($text, 0, 2000), 'allowed_mentions' => $none]
            )),
            save: fn (array $state): bool => ($this->varSave)('tickets_state.json', $state),
            initialState: ($this->varLoad)('tickets_state.json'),
        );
    }

    private function ticketStaff(?Member $member): bool
    {
        if ($member === null) {
            return false;
        }
        $adminRole = ($this->roleId)('Admin');
        if ($adminRole !== null && $member->roles->has($adminRole)) {
            return true;
        }
        $perms = $member->getPermissions();

        return $perms !== null && ($perms->administrator || $perms->moderate_members || $perms->manage_threads);
    }
}
