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
use Discord\Parts\Channel\Message;

/**
 * Single-pass parsed representation of an incoming Discord message.
 * Avoids calling `Civ13::filterMessage()` redundantly across dispatch, handler, and OOC relay stages.
 */
final readonly class MessageContext
{
    public function __construct(
        public bool $called,
        public string $content,
        public string $contentLower,
        public string $firstToken,
        public bool $ownGuild,
        public bool $isBotOrWebhook,
    ) {
    }

    public static function fromMessage(Message $message, Civ13 $civ13): self
    {
        $filtered = $civ13->filterMessage($message);
        $content = (string) ($filtered['message_content'] ?? '');
        $lower = (string) ($filtered['message_content_lower'] ?? '');
        $called = (bool) ($filtered['called'] ?? false);

        $firstToken = '';
        if ($lower !== '') {
            $pos = strcspn($lower, " \t\r\n");
            $firstToken = $pos === strlen($lower) ? $lower : substr($lower, 0, $pos);
        }

        $ownGuild = $message->guild !== null && $message->guild->owner_id === $civ13->owner_id;
        $isBotOrWebhook = (bool) ($message->author->bot ?? false) || (bool) $message->webhook_id;

        return new self(
            called: $called,
            content: $content,
            contentLower: $lower,
            firstToken: $firstToken,
            ownGuild: $ownGuild,
            isBotOrWebhook: $isBotOrWebhook,
        );
    }

    /**
     * @return array{message_content: string, message_content_lower: string, called: bool}
     */
    public function toFilteredArray(): array
    {
        return [
            'message_content' => $this->content,
            'message_content_lower' => $this->contentLower,
            'called' => $this->called,
        ];
    }
}
