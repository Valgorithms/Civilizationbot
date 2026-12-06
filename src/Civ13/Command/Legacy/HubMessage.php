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

namespace Civ13\Command\Legacy;

use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Stands in for the message an older `!` command expects when it is run from
 * the menu. Replies, edits and reactions are captured instead of sent, so the
 * menu can show them privately to the person who clicked. Everything else
 * (author, member, guild, channel) is the clicker's real context.
 */
final class HubMessage extends Message
{
    /** @var array<string, mixed> */
    private array $props = [];
    /** @var list<MessageBuilder> */
    public array $replies = [];
    /** @var list<string> */
    public array $reactions = [];

    /** @param array<string, mixed> $props Message fields such as author, member, guild, channel, content. */
    public static function make(array $props): self
    {
        /** @var self $message */
        $message = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $message->props = $props;

        return $message;
    }

    public function __get(string $key): mixed
    {
        return $this->props[$key] ?? null;
    }

    public function __isset(string $key): bool
    {
        return isset($this->props[$key]);
    }

    public function reply($message): PromiseInterface
    {
        $this->replies[] = $message instanceof MessageBuilder ? $message : MessageBuilder::new()->setContent((string) $message);

        return resolve($this);
    }

    public function edit(MessageBuilder $message): PromiseInterface
    {
        $this->replies[] = $message;

        return resolve($this);
    }

    public function react($emoticon): PromiseInterface
    {
        $this->reactions[] = (string) $emoticon;

        return resolve(null);
    }

    public function delete(?string $reason = null): PromiseInterface
    {
        return resolve(null);
    }
}
