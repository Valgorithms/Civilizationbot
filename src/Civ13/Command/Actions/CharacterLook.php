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

namespace Civ13\Command\Actions;

use Civ13\Command\BaseAction;
use Civ13\Command\CharacterSlots;
use Civ13\Command\Completes;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\World\AgentBridgeError;
use Civ13\World\ViewPictures;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\MediaGallery;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ character look [slot]`: a picture of the 15x15 tiles around the
 * caller's own character as the land is now. The world finds the character
 * through the caller's verified keys, so nobody can look around someone
 * else's character. Private, with no Share button: it shows where they are.
 */
final class CharacterLook extends BaseAction implements Completes
{
    public const KEY = 'character.look';
    public const ACCENT = 0x6b8e23;

    private ?\Closure $characters;

    /** @param null|callable(string): (array|PromiseInterface) $characters The caller's character sheets, for slot suggestions. */
    public function __construct(private ViewPictures $pictures, ?callable $characters = null)
    {
        $this->characters = $characters === null ? null : \Closure::fromCallable($characters);
    }

    public function complete(string $param, string $typed, string $userId): array|PromiseInterface
    {
        return $param === 'slot' ? CharacterSlots::suggest($this->characters, $userId, $typed) : [];
    }

    public function path(): array
    {
        return ['character', 'look'];
    }

    public function category(): string
    {
        return 'Character';
    }

    public function label(): string
    {
        return 'Look around';
    }

    public function description(): string
    {
        return 'See the 15x15 tiles around your character in game right now';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function params(): array
    {
        return [Param::integer('slot', 'A character slot, 1 to 4 (leave out for the one you play now)', false)->withAutocomplete()];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('Looking around is private. Use `/civ character look`.'));
        }
        $value = $invocation->arg('value');
        $slot = is_string($value) ? (preg_match('/^[1-4]$/D', $value) === 1 ? (int) $value : null) : $invocation->arg('slot');
        if ($slot !== null && (! is_int($slot) || $slot < 1 || $slot > 4)) {
            return resolve(Reply::error('Choose a character slot from 1 to 4, or leave it out for the character you play now.'));
        }

        $prefix = CustomId::activePrefix();

        return $this->pictures->view($invocation->userId, $slot)->then(
            fn (array $seen) => self::card($seen, CustomId::act(self::KEY, $slot === null ? 'now' : (string) $slot, $prefix), 'Only you see this.'),
            fn (\Throwable $e) => self::failure($e)
        );
    }

    /** The picture card, with a Refresh button when there is an id for one. */
    public static function card(array $seen, ?string $refresh, string $note): Reply
    {
        $name = self::flat($seen['name']);
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new('## Around '.self::escape($name)))
            ->addComponent(MediaGallery::new()->addItem('attachment://view.png', Reply::clip("The 15x15 tiles around $name", 200)))
            ->addComponent(TextDisplay::new('-# Drawn from the land as it is now. '.$note));
        $components = [$container];
        if ($refresh !== null) {
            $components[] = ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, $refresh)->setLabel('Refresh'));
        }

        return Reply::v2($components)->withFile('view.png', $seen['png']);
    }

    public static function failure(\Throwable $e): Reply
    {
        if ($e instanceof AgentBridgeError && in_array($e->code_name, ['refused', 'not_found', 'absent', 'invalid_args', 'offline', 'no_picture', 'too_large'], true)) {
            return Reply::error($e->getMessage());
        }

        return Reply::error("The game didn't answer. Try again in a moment.");
    }

    /** A game name for plain text: one line, no mentions. */
    public static function flat(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return Reply::clip(str_replace('@', "@\u{200B}", $text !== '' ? $text : 'Character'), 80);
    }

    public static function escape(string $text): string
    {
        return addcslashes($text, '\\*_~`|>#<[]()@:');
    }
}
