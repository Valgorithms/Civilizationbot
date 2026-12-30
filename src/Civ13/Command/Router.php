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

namespace Civ13\Command;

use Discord\Builders\Components\Container;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\PartInterface;
use Discord\Parts\User\Member;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Turns slash commands, hub clicks and form submits into {@see Invocation}s,
 * runs the {@see Action} and sends its {@see Reply} back the right way.
 *
 * Hub clicks are routed by `custom_id` alone ({@see CustomId}), never by
 * per-message listener closures, so old hub messages keep working after a
 * restart. Every run checks the {@see Gate} again.
 */
final class Router
{
    /** Discord message flag for messages only the caller can see. */
    private const EPHEMERAL = 64;

    public function __construct(
        private readonly Registry $registry,
        private readonly Hub $hub,
        private readonly Gate $gate,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** Handles any interaction; returns null when it is not one of ours. */
    public function handle(Interaction $interaction): ?PromiseInterface
    {
        if (! in_array($interaction->type, [Interaction::TYPE_MESSAGE_COMPONENT, Interaction::TYPE_MODAL_SUBMIT], true)) {
            return null;
        }
        $prefix = $this->registry->customIdPrefix;
        if (! $decoded = CustomId::decode((string) ($interaction->data->custom_id ?? ''), $prefix)) {
            return null;
        }
        $member = $this->member($interaction);
        try {
            switch ($decoded['kind']) {
                case 'home':
                    return $this->show($interaction, $this->hub->home($member)->toMessage());
                case 'select':
                    $values = $interaction->data->values ?? [];
                    $slug = (string) (is_array($values) ? reset($values) : '');

                    return $this->show($interaction, $this->hub->category($slug, 0, $member)->toMessage());
                case 'category':
                    return $this->show($interaction, $this->hub->category($decoded['category'], $decoded['page'], $member)->toMessage());
                case 'run':
                    return $this->runFromHub($interaction, $decoded['key']);
                case 'form':
                    return $this->submitForm($interaction, $decoded['key'], $decoded['value'] ?? null);
                case 'open':
                    return $this->openForm($interaction, $decoded['key'], $decoded['value']);
                case 'repost':
                    return $this->repost($interaction, $decoded['key']);
                case 'act':
                    return $this->runWithValue($interaction, $decoded['key'], $decoded['value'], false);
                case 'pick':
                    $values = $interaction->data->values ?? [];
                    $value = (string) (is_array($values) ? reset($values) : '');

                    return CustomId::validPick($value)
                        ? $this->runWithValue($interaction, $decoded['key'], $value, false)
                        : $this->show($interaction, Reply::error("That choice isn't valid.")->toMessage());
                case 'share':
                    return $this->runWithValue($interaction, $decoded['key'], $decoded['value'], true);
            }
        } catch (\Throwable $e) {
            $this->logger?->error("Command hub failed for `{$interaction->data->custom_id}`: {$e->getMessage()}");

            return $this->show($interaction, Reply::error('Something went wrong. Please try again.')->toMessage());
        }

        return null;
    }

    /** Runs a slash command for `$action`. */
    public function handleSlash(Interaction $interaction, Action $action): PromiseInterface
    {
        $member = $this->member($interaction);
        if (! $this->gate->allows($action, $member)) {
            return $interaction->respondWithMessage(Reply::error("You don't have permission to use that command.")->toMessage(), true);
        }
        try {
            $args = $this->coerce($action, self::slashOptions($interaction->data->options ?? []));
        } catch (\InvalidArgumentException $e) {
            return $interaction->respondWithMessage(Reply::error($e->getMessage())->toMessage(), true);
        }
        $invocation = $this->invocation(Invocation::SOURCE_SLASH, $interaction, $args);

        return $interaction->acknowledgeWithResponse($action->ephemeral())
            ->then(fn () => $this->execute($action, $invocation))
            ->then(fn (Reply $reply) => $this->sendRest($interaction, $reply, $interaction->updateOriginalResponse($reply->toMessage()), $action->ephemeral()));
    }

    /** Sends a reply's further parts as follow-up messages, in order, after `$first`. */
    private function sendRest(Interaction $interaction, Reply $reply, PromiseInterface $first, bool $ephemeral): PromiseInterface
    {
        foreach ($reply->more() as $part) {
            $first = $first->then(fn () => $interaction->sendFollowUpMessage($part->toMessage(), $ephemeral));
        }

        return $first;
    }

    /**
     * Runs a command for a prefix message and resolves to the {@see Reply}.
     *
     * @param array<string, string|null> $raw Raw arguments by parameter name.
     */
    public function runPrefix(Action $action, Invocation $base, array $raw): PromiseInterface
    {
        if (! $this->gate->allows($action, $base->member)) {
            return resolve(Reply::error("You don't have permission to use that command."));
        }
        try {
            $args = $this->coerce($action, $raw);
        } catch (\InvalidArgumentException $e) {
            return resolve(Reply::error($e->getMessage()));
        }

        return $this->execute($action, new Invocation(Invocation::SOURCE_PREFIX, $base->userId, $base->member, $args, $base->guildId, $base->channelId));
    }

    private function runFromHub(Interaction $interaction, string $key): PromiseInterface
    {
        $member = $this->member($interaction);
        $action = $this->registry->get($key);
        if (! $action || ! $this->gate->allows($action, $member)) {
            return $this->show($interaction, Reply::error("That command isn't available to you.")->toMessage(), $action);
        }
        if ($action->params()) {
            return $interaction->showModal($action->label(), CustomId::form($key, null, $this->registry->customIdPrefix), $this->hub->form($action));
        }

        return $this->deliver($interaction, $action, $this->invocation(Invocation::SOURCE_HUB, $interaction, []));
    }

    /** Opens a command's form whose submit carries `$value` (a follow-up to a card). */
    private function openForm(Interaction $interaction, string $key, string $value): PromiseInterface
    {
        $action = $this->registry->get($key);
        if (! $action || ! $action->params() || ! $this->gate->allows($action, $this->member($interaction))) {
            return $this->show($interaction, Reply::error("That command isn't available to you.")->toMessage(), $action);
        }

        return $interaction->showModal($action->label(), CustomId::form($key, $value, $this->registry->customIdPrefix), $this->hub->form($action));
    }

    /**
     * Posts the private card the button sits on in the channel as it is: its
     * text, without buttons or `-# ` notes, and without running the command again.
     */
    private function repost(Interaction $interaction, string $key): PromiseInterface
    {
        $action = $this->registry->get($key);
        $components = self::messageComponents($interaction->getRawAttributes()['message'] ?? null);
        $texts = self::cardTexts($components);
        if (! $action || ! $texts || ! $this->gate->allows($action, $this->member($interaction))) {
            return $this->show($interaction, Reply::error("There's nothing here to share.")->toMessage(), $action);
        }
        $container = Container::new();
        $accent = self::cardAccent($components);
        if ($accent !== null) {
            $container->setAccentColor($accent);
        }
        foreach ($texts as $i => $text) {
            if ($i > 0) {
                $container->addComponent(Separator::new());
            }
            $container->addComponent(TextDisplay::new($text));
        }

        return $interaction->acknowledgeWithResponse(false)
            ->then(function () use ($interaction, $container) {
                [$message, $credit] = self::credited(Reply::v2([$container]), $this->invocation(Invocation::SOURCE_SHARE, $interaction, [])->userId);
                $posted = $interaction->updateOriginalResponse($message);

                return $credit ? $posted->then(fn () => $interaction->sendFollowUpMessage($credit, false)) : $posted;
            });
    }

    /**
     * The line under every post a Share button puts in a channel, naming who
     * pressed it. The mention shows the name and never pings (see Reply::toMessage).
     */
    public static function sharedBy(string $userId): TextDisplay
    {
        return TextDisplay::new(ctype_digit($userId) ? "-# Shared by <@$userId>" : '-# Shared from a private answer');
    }

    /**
     * A shared reply's first message with the credit line under it, or, when
     * the credit would push it past Discord's text limit, the message as it is
     * and the credit as its own message to send after the last part.
     *
     * @return array{0: MessageBuilder, 1: ?MessageBuilder}
     */
    public static function credited(Reply $reply, string $userId): array
    {
        $credit = self::sharedBy($userId);
        $message = $reply->toMessage([$credit]);
        if ($reply->isLegacy() || self::textLength($message) <= Reply::TEXT_LIMIT) {
            return [$message, null];
        }

        return [$reply->toMessage(), Reply::v2([$credit])->toMessage()];
    }

    /** Characters of Text Display content in a message, which Discord caps at Reply::TEXT_LIMIT. */
    public static function textLength(MessageBuilder $message): int
    {
        $count = static function (mixed $components) use (&$count): int {
            $total = 0;
            foreach (is_array($components) ? $components : [] as $component) {
                if (is_array($component)) {
                    if (($component['type'] ?? null) === 10 && is_string($component['content'] ?? null)) {
                        $total += mb_strlen($component['content']);
                    }
                    $total += $count($component['components'] ?? []);
                }
            }

            return $total;
        };
        $decoded = json_decode((string) json_encode($message), true);

        return $count(is_array($decoded) ? ($decoded['components'] ?? []) : []);
    }

    /**
     * The components of the message a button sits on, as plain arrays. The
     * gateway hands the message over as a decoded object, or as a Message part
     * once something has read `$interaction->message`.
     *
     * @return list<array<string, mixed>>
     */
    public static function messageComponents(mixed $message): array
    {
        if ($message instanceof PartInterface) {
            $message = $message->getRawAttributes();
        }
        $components = is_array($message) ? ($message['components'] ?? null) : (is_object($message) ? ($message->components ?? null) : null);
        if ($components === null) {
            return [];
        }
        $decoded = json_decode((string) json_encode($components), true);

        return is_array($decoded) ? array_values($decoded) : [];
    }

    /**
     * The text of a received card's Text Displays, in order, leaving out `-# `
     * notes (private hints such as "Only you see this").
     *
     * @return list<string>
     */
    public static function cardTexts(mixed $components): array
    {
        $texts = [];
        foreach (is_array($components) ? $components : [] as $component) {
            $component = is_object($component) ? (array) $component : $component;
            if (! is_array($component)) {
                continue;
            }
            if (($component['type'] ?? null) === 10 && is_string($component['content'] ?? null)) {
                $lines = array_filter(explode("\n", $component['content']), fn (string $line): bool => ! str_starts_with($line, '-# '));
                if (trim($text = implode("\n", $lines)) !== '') {
                    $texts[] = $text;
                }
            }
            array_push($texts, ...self::cardTexts($component['components'] ?? []));
        }

        return $texts;
    }

    private static function cardAccent(mixed $components): ?int
    {
        foreach (is_array($components) ? $components : [] as $component) {
            $component = is_object($component) ? (array) $component : $component;
            if (is_array($component) && ($component['type'] ?? null) === 17 && is_int($component['accent_color'] ?? null)) {
                return $component['accent_color'];
            }
        }

        return null;
    }

    private function submitForm(Interaction $interaction, string $key, ?string $value = null): PromiseInterface
    {
        $member = $this->member($interaction);
        $action = $this->registry->get($key);
        if (! $action || ! $this->gate->allows($action, $member)) {
            $error = Reply::error("That command isn't available to you.")->toMessage();

            return $value !== null
                ? $interaction->respondWithMessage($error, true)
                : $this->show($interaction, $error, $action);
        }
        try {
            $args = $this->coerce($action, self::formValues($interaction->data->components ?? []));
        } catch (\InvalidArgumentException $e) {
            $error = Reply::error($e->getMessage())->toMessage(extra: $this->hub->resultNavigation($action));

            return $value !== null
                ? $interaction->respondWithMessage($error, true)
                : $this->show($interaction, $error, $action);
        }

        if ($value !== null) {
            $args['value'] = $value;
        }

        return $this->deliver($interaction, $action, $this->invocation(Invocation::SOURCE_HUB, $interaction, $args), $value !== null);
    }

    /**
     * Runs a command with a value from a card's button or select (`value` arg,
     * checked by the command itself). Private runs update the card in place;
     * a share posts the result as a new message in the channel.
     */
    private function runWithValue(Interaction $interaction, string $key, string $value, bool $public): PromiseInterface
    {
        $member = $this->member($interaction);
        $action = $this->registry->get($key);
        if (! $action || ! $this->gate->allows($action, $member)) {
            return $this->show($interaction, Reply::error("That command isn't available to you.")->toMessage(), $action);
        }
        $invocation = $this->invocation(Invocation::SOURCE_HUB, $interaction, ['value' => $value]);
        if (! $public) {
            return $this->deliver($interaction, $action, $invocation);
        }

        return $interaction->acknowledgeWithResponse(false)
            ->then(fn () => $this->execute($action, new Invocation(Invocation::SOURCE_SHARE, $invocation->userId, $invocation->member, $invocation->args, $invocation->guildId, $invocation->channelId)))
            // The first message names who shared it; an error stays as it is.
            ->then(function (Reply $reply) use ($interaction, $invocation) {
                [$message, $credit] = $reply->isError() ? [$reply->toMessage(), null] : self::credited($reply, $invocation->userId);
                $posted = $this->sendRest($interaction, $reply, $interaction->updateOriginalResponse($message), false);

                return $credit ? $posted->then(fn () => $interaction->sendFollowUpMessage($credit, false)) : $posted;
            });
    }

    /** Runs a command from the hub and puts the result where the click came from. */
    private function deliver(Interaction $interaction, Action $action, Invocation $invocation, bool $newMessage = false): PromiseInterface
    {
        $inPlace = ! $newMessage && $this->fromPrivateMessage($interaction);
        $ack = $inPlace ? $interaction->acknowledge() : $interaction->acknowledgeWithResponse(true);

        return $ack
            ->then(fn () => $this->execute($action, $invocation))
            ->then(function (Reply $reply) use ($interaction, $action, $inPlace) {
                if ($reply->isLegacy()) {
                    $message = $reply->toMessage();
                    if ($message->getPoll() !== null) {
                        if (! $inPlace) {
                            return $interaction->updateOriginalResponse(Reply::text('Poll posted.')->toMessage())
                                ->then(fn () => $interaction->sendFollowUpMessage($message, false));
                        }

                        return $interaction->sendFollowUpMessage($message, false);
                    }

                    return $interaction->sendFollowUpMessage($message, true);
                }
                $message = $reply->toMessage($reply->more() ? [] : $this->hub->resultNavigation($action));

                return $this->sendRest($interaction, $reply, $inPlace && $reply->isUnder() ? $interaction->sendFollowUpMessage($message, true) : $interaction->updateOriginalResponse($message), true);
            });
    }

    /**
     * Shows a hub view. Clicks on a private hub update it in place; clicks on a
     * public hub (a panel or a `!menu` reply) open a private copy for the clicker.
     */
    private function show(Interaction $interaction, MessageBuilder $builder, ?Action $action = null): PromiseInterface
    {
        return $this->fromPrivateMessage($interaction)
            ? $interaction->updateMessage($builder)
            : $interaction->respondWithMessage($builder, true);
    }

    private function fromPrivateMessage(Interaction $interaction): bool
    {
        $message = $interaction->message ?? null;

        return $message !== null && (((int) ($message->flags ?? 0)) & self::EPHEMERAL) === self::EPHEMERAL;
    }

    /** Runs an action, turning failures into an error reply. */
    private function execute(Action $action, Invocation $invocation): PromiseInterface
    {
        $prefix = $this->registry->customIdPrefix;
        try {
            $promise = CustomId::withPrefix($prefix, static fn () => $action->run($invocation));
        } catch (\Throwable $e) {
            $promise = \React\Promise\reject($e);
        }

        return $promise->then(
            fn ($reply) => $reply instanceof Reply ? $reply : Reply::error('That command returned nothing.'),
            function (\Throwable $e) use ($action) {
                $this->logger?->error('Command `'.Registry::key($action)."` failed: {$e->getMessage()}");

                return Reply::error($e instanceof \InvalidArgumentException ? $e->getMessage() : 'That command failed. Staff can find the details in the bot log.');
            }
        );
    }

    /**
     * @param  array<string, mixed> $raw
     * @return array<string, string|int|bool|null>
     */
    private function coerce(Action $action, array $raw): array
    {
        $args = [];
        foreach ($action->params() as $param) {
            $value = $raw[$param->name] ?? null;
            $args[$param->name] = $param->coerce($value === null ? null : (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value));
        }

        return $args;
    }

    /** @param array<string, string|int|bool|null> $args */
    private function invocation(string $source, Interaction $interaction, array $args): Invocation
    {
        $member = $this->member($interaction);
        $userId = (string) ($member->id ?? $interaction->user->id ?? '');

        return new Invocation($source, $userId, $member, $args, $interaction->guild_id ?? null, $interaction->channel_id ?? null);
    }

    /**
     * Leaf option values of a slash command, below any subcommand or group.
     *
     * @return array<string, mixed>
     */
    public static function slashOptions(iterable $options): array
    {
        $values = [];
        foreach ($options as $option) {
            if (in_array((int) ($option->type ?? 0), [1, 2], true)) {
                return self::slashOptions($option->options ?? []);
            }
            $values[(string) $option->name] = $option->value ?? null;
        }

        return $values;
    }

    /**
     * Submitted form values by field `custom_id`. Labels wrap one component;
     * older forms put inputs in action rows.
     *
     * @return array<string, string|null>
     */
    public static function formValues(iterable $components): array
    {
        $values = [];
        foreach ($components as $container) {
            $children = ($container->component ?? null) ? [$container->component] : ($container->components ?? []);
            foreach ($children as $component) {
                if (! isset($component->custom_id)) {
                    continue;
                }
                if (isset($component->values)) {
                    $list = is_array($component->values) ? $component->values : iterator_to_array($component->values);
                    $values[(string) $component->custom_id] = $list ? (string) reset($list) : null;
                } else {
                    $values[(string) $component->custom_id] = isset($component->value) ? (string) $component->value : null;
                }
            }
        }

        return $values;
    }

    /**
     * The member as Discord sent it with this interaction. The library prefers
     * its member cache, which can lag behind a role removal, so permission
     * checks read the roles in the interaction itself.
     */
    private function member(Interaction $interaction): ?Member
    {
        $raw = $interaction->getRawAttributes()['member'] ?? null;
        if ($raw instanceof Member) {
            return $raw;
        }
        if (is_object($raw) || is_array($raw)) {
            try {
                return $interaction->getDiscord()->getFactory()->part(Member::class, (array) $raw + ['guild_id' => $interaction->guild_id ?? null], true);
            } catch (\Throwable) {
                return null; // no member we can trust; staff actions are refused
            }
        }

        return $interaction->member ?? null;
    }
}
