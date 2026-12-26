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

use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\Thumbnail;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message\Poll\PollCreateRequest;

/**
 * What a command returns. Components V2 replies render in place inside the hub;
 * a legacy reply (one that carries files) is sent as its own private message.
 */
final class Reply
{
    /** Discord's text budget for one Components V2 message. */
    public const TEXT_LIMIT = 4000;

    /** Discord's total component count cap for one Components V2 message (recursive). */
    public const COMPONENT_LIMIT = 40;

    /** @param list<object> $components Top-level V2 components (Container, ActionRow, ...). */
    /** @var array<string, string> File name => bytes, sent with the message for `attachment://` URLs. */
    private array $files = [];
    /** @var list<self> Messages sent after this one, in order (a long answer in parts). */
    private array $more = [];
    /** Whether this is an error message (Reply::error). */
    private bool $error = false;
    /** Whether a click's answer goes under the card it came from, which stays as it is. */
    private bool $under = false;

    private function __construct(
        private readonly array $components,
        private readonly ?MessageBuilder $legacy = null,
    ) {
    }

    /** A copy that also sends a file, for `attachment://<name>` in thumbnails and galleries. */
    public function withFile(string $name, string $bytes): self
    {
        $copy = clone $this;
        $copy->files[$name] = $bytes;

        return $copy;
    }

    /** A copy followed by `$replies` as further messages, for text past one message's budget. */
    public function followedBy(self ...$replies): self
    {
        $copy = clone $this;
        $copy->more = [...$this->more, ...array_values($replies)];

        return $copy;
    }

    /** A copy that never takes the place of the card a click came from: that card stays, with its files and buttons. */
    public function under(): self
    {
        $copy = clone $this;
        $copy->under = true;

        return $copy;
    }

    public function isUnder(): bool
    {
        return $this->under;
    }

    /** @return list<self> */
    public function more(): array
    {
        return $this->more;
    }

    /**
     * Cuts Markdown into parts of at most `$limit` characters, at paragraph
     * breaks, then line breaks, then spaces. Pure.
     *
     * @return list<string>
     */
    public static function split(string $text, int $limit): array
    {
        $parts = [];
        $text = trim($text);
        while (mb_strlen($text) > $limit) {
            $head = mb_substr($text, 0, $limit);
            $cut = 0;
            foreach (["\n\n", "\n", ' '] as $break) {
                $at = mb_strrpos($head, $break);
                if ($at !== false && $at >= $limit / 3) {
                    $cut = $at;
                    break;
                }
            }
            $cut = $cut ?: $limit;
            $parts[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }
        if ($text !== '') {
            $parts[] = $text;
        }

        return $parts;
    }

    /** @return array<string, string> */
    public function files(): array
    {
        return $this->files;
    }

    /** @param list<object> $components */
    public static function v2(array $components): self
    {
        return new self(array_values($components));
    }

    /**
     * A Discord native poll reply. Kept off the Components V2 path because
     * Discord rejects `IS_COMPONENTS_V2` on messages carrying a `poll` payload.
     */
    public static function poll(PollCreateRequest $poll): self
    {
        return new self([], MessageBuilder::new()->setPoll($poll));
    }

    /** A single Container holding Markdown text, optionally with a heading. */
    public static function text(string $text, ?string $heading = null): self
    {
        $container = Container::new();
        if ($heading !== null) {
            $container->addComponent(TextDisplay::new('## '.$heading));
        }
        $container->addComponent(TextDisplay::new(self::clip($text, self::TEXT_LIMIT - 200)));

        return new self([$container]);
    }

    public static function error(string $text): self
    {
        $reply = new self([Container::new()->setAccentColor(0xd83c3e)->addComponent(TextDisplay::new(self::clip($text, 1000)))]);
        $reply->error = true;

        return $reply;
    }

    public function isError(): bool
    {
        return $this->error;
    }

    /**
     * Wraps a reply built for the old message path. Content and embeds become
     * V2 text, link buttons are kept; a reply with files stays legacy.
     */
    public static function fromLegacy(MessageBuilder $builder): self
    {
        if ($builder->getFiles()) {
            return new self([], $builder);
        }
        if ($builder->getFlags() & 32768) {
            return new self($builder->getComponents());
        }
        $container = Container::new();
        $budget = self::TEXT_LIMIT - 200;
        $add = function (string $text) use ($container, &$budget): void {
            if ($budget <= 0 || ($text = trim($text)) === '') {
                return;
            }
            $text = self::clip($text, $budget);
            $budget -= mb_strlen($text);
            $container->addComponent(TextDisplay::new($text));
        };
        $add((string) $builder->getContent());
        $first = true;
        $accentSet = false;
        foreach ($builder->getEmbeds() ?? [] as $embed) {
            $embed = json_decode(json_encode($embed), true) ?: [];
            if (! $accentSet && isset($embed['color']) && is_int($embed['color']) && $embed['color'] >= 0 && $embed['color'] <= 0xFFFFFF) {
                $container->setAccentColor($embed['color']);
                $accentSet = true;
            }
            if (! $first) {
                $container->addComponent(Separator::new());
            }
            $first = false;
            $lines = [];
            if (! empty($embed['title'])) {
                $lines[] = '### '.$embed['title'];
            }
            if (! empty($embed['description'])) {
                $lines[] = $embed['description'];
            }
            foreach ($embed['fields'] ?? [] as $field) {
                $lines[] = '**'.($field['name'] ?? '').'**'.PHP_EOL.($field['value'] ?? '');
            }
            if (! empty($embed['footer']['text'])) {
                $lines[] = '-# '.$embed['footer']['text'];
            }
            $text = trim(implode(PHP_EOL, $lines));
            $thumbUrl = isset($embed['thumbnail']['url']) && is_string($embed['thumbnail']['url']) ? trim($embed['thumbnail']['url']) : '';
            if ($text !== '' && $thumbUrl !== '' && $budget > 0) {
                $clipped = self::clip($text, $budget);
                $budget -= mb_strlen($clipped);
                $thumb = Thumbnail::new($thumbUrl);
                if (! empty($embed['title']) && is_string($embed['title'])) {
                    $thumb->setDescription(self::clip($embed['title'], 1024));
                }
                $container->addComponent(
                    Section::new()
                        ->addComponent(TextDisplay::new($clipped))
                        ->setAccessory($thumb)
                );
            } else {
                $add($text);
            }
        }
        $components = [$container];
        foreach ($builder->getComponents() as $row) {
            if ($row instanceof ActionRow) {
                $components[] = $row;
            }
        }

        return new self($components);
    }

    public function isLegacy(): bool
    {
        return $this->legacy !== null;
    }

    /** @return list<object> */
    public function components(): array
    {
        return $this->components;
    }

    /**
     * The message to send.
     *
     * @param list<object> $extra More top-level components, such as hub navigation.
     */
    public function toMessage(array $extra = []): MessageBuilder
    {
        if ($this->legacy !== null) {
            return $this->legacy;
        }
        // Mentions show but never ping: converted embed text would otherwise notify people.
        $builder = MessageBuilder::new()->setV2Flag()->setAllowedMentions(['parse' => []]);
        foreach ([...$this->components, ...$extra] as $component) {
            $builder->addComponent($component);
        }
        foreach ($this->files as $name => $bytes) {
            $builder->addFileFromContent($name, $bytes);
        }

        return $builder;
    }

    public static function clip(string $text, int $limit): string
    {
        return mb_strlen($text) <= $limit ? $text : rtrim(mb_substr($text, 0, max(0, $limit - 1))).'…';
    }

    /**
     * Recursively counts every component object in a V2 payload tree, matching
     * Discord's 40-component limit (including Section accessories, Collapsible
     * item children, OverflowMenu and MenuActionItem entries; excluding group
     * and CollapsibleItem wrappers).
     *
     * @param list<mixed> $components Builder objects or decoded payload arrays.
     */
    public static function countComponents(array $components): int
    {
        $decoded = json_decode((string) json_encode(array_values($components)), true);
        if (! is_array($decoded)) {
            return 0;
        }
        $walk = static function (array $list) use (&$walk): int {
            $total = 0;
            foreach ($list as $node) {
                if (! is_array($node)) {
                    continue;
                }
                ++$total;
                if (isset($node['components']) && is_array($node['components'])) {
                    $total += $walk($node['components']);
                }
                foreach (['accessory', 'leading_accessory', 'trailing_accessory'] as $accKey) {
                    if (isset($node[$accKey]) && is_array($node[$accKey])) {
                        $total += $walk([$node[$accKey]]);
                    }
                }
                if (($node['type'] ?? null) === 24 && isset($node['items']) && is_array($node['items'])) {
                    foreach ($node['items'] as $item) {
                        if (is_array($item) && isset($item['components']) && is_array($item['components'])) {
                            $total += $walk($item['components']);
                        }
                    }
                }
                if (($node['type'] ?? null) === 25 && isset($node['groups']) && is_array($node['groups'])) {
                    foreach ($node['groups'] as $group) {
                        if (is_array($group) && isset($group['components']) && is_array($group['components'])) {
                            $total += $walk($group['components']);
                        }
                    }
                }
            }

            return $total;
        };

        return $walk($decoded);
    }

    /**
     * Recursively counts combined TextDisplay (type 10) characters in a V2
     * component tree, matching Discord's 4,000-character message limit.
     *
     * @param list<mixed> $components Builder objects or decoded payload arrays.
     */
    public static function textLength(array $components): int
    {
        $decoded = json_decode((string) json_encode(array_values($components)), true);
        if (! is_array($decoded)) {
            return 0;
        }
        $walk = static function (array $list) use (&$walk): int {
            $total = 0;
            foreach ($list as $node) {
                if (! is_array($node)) {
                    continue;
                }
                if (($node['type'] ?? null) === 10 && is_string($node['content'] ?? null)) {
                    $total += mb_strlen($node['content']);
                }
                if (isset($node['components']) && is_array($node['components'])) {
                    $total += $walk($node['components']);
                }
                foreach (['accessory', 'leading_accessory', 'trailing_accessory'] as $accKey) {
                    if (isset($node[$accKey]) && is_array($node[$accKey])) {
                        $total += $walk([$node[$accKey]]);
                    }
                }
                if (($node['type'] ?? null) === 24 && isset($node['items']) && is_array($node['items'])) {
                    foreach ($node['items'] as $item) {
                        if (is_array($item) && isset($item['components']) && is_array($item['components'])) {
                            $total += $walk($item['components']);
                        }
                    }
                }
            }

            return $total;
        };

        return $walk($decoded);
    }
}
