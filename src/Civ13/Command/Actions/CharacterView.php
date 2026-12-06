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

use Civ13\Character\Portrait;
use Civ13\Command\BaseAction;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\MediaGallery;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\SelectMenuOption;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\Thumbnail;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ character view`: the caller's own character card. Name, age, land,
 * faction, birth sign and skills from the last bed sleep, with the avatar
 * shown from all four sides. Private unless the owner presses Share.
 * Characters are found through the caller's Discord link only, so nobody
 * can open someone else's card.
 */
final class CharacterView extends BaseAction
{
    public const ACCENT = 0x6b8e23;
    private const SKILLS_SHOWN = 12;
    private \Closure $load;

    /**
     * @param callable(string): array{ckey: string, slots: array<int, array{summary: ?array, portraits: ?array}>} $load
     *        Characters for a Discord user ID; throws InvalidArgumentException with a message for the user.
     */
    public function __construct(callable $load)
    {
        $this->load = \Closure::fromCallable($load);
    }

    public function path(): array
    {
        return ['character', 'view'];
    }

    public function category(): string
    {
        return 'Character';
    }

    public function label(): string
    {
        return 'My character';
    }

    public function description(): string
    {
        return 'Show your character card: skills, sign and an avatar from all four sides';
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $found = ($this->load)($invocation->userId);
        $slots = $found['slots'];
        if (! $slots) {
            return resolve(Reply::text("No character sheet yet. Your sheet is saved each time your character sleeps in their own bed.", 'My character'));
        }
        $wanted = $invocation->arg('value');
        $slot = is_string($wanted) && ctype_digit($wanted) && isset($slots[(int) $wanted]) ? (int) $wanted : array_key_first($slots);

        return resolve(self::card($slot, $slots, $invocation->source !== Invocation::SOURCE_SHARE));
    }

    /** @param array<int, array{summary: ?array, portraits: ?array}> $slots */
    public static function card(int $slot, array $slots, bool $controls): Reply
    {
        $summary = $slots[$slot]['summary'] ?? [];
        $facings = $slots[$slot]['portraits'] ?? null;
        if (! $facings && ! empty($summary['portrait'])) {
            $facings = ['south' => $summary['portrait']]; // older sheets: front view only
        }
        $name = self::plain($summary['name'] ?? null) ?? "Character $slot";
        $facts = array_filter([
            isset($summary['age']) ? "{$summary['age']} years old" : null,
            self::plain($summary['faction'] ?? null),
            self::plain($summary['land'] ?? null),
        ]);
        $header = "## $name".($facts ? "\n".implode(' · ', $facts) : '');
        if ($saved = self::date($summary['at'] ?? '')) {
            $header .= "\n-# Saved $saved, at their last bed sleep";
        }

        $files = [];
        $front = $facings['south'] ?? ($facings ? reset($facings) : null);
        $container = Container::new()->setAccentColor(self::ACCENT);
        if ($front && ($png = Portrait::png($front, 4))) {
            $files['front.png'] = $png;
            $container->addComponent(Section::new()->addComponent(TextDisplay::new($header))->setAccessory(Thumbnail::new('attachment://front.png')->setDescription((self::flat($summary['name'] ?? null) ?? "Character $slot") . ', front')));
        } else {
            $container->addComponent(TextDisplay::new($header));
        }

        if ($sign = self::plain($summary['sign'] ?? null)) {
            $text = self::plain($summary['sign_text'] ?? null);
            $container->addComponent(TextDisplay::new("**Born under $sign**".($text ? "\n$text" : '')));
        }
        if ($skills = array_slice($summary['skills'] ?? [], 0, self::SKILLS_SHOWN, true)) {
            $lines = [];
            foreach ($skills as $skill => $value) {
                $lines[] = '**'.ucwords(str_replace('_', ' ', $skill)).'** '.rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
            }
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new("### Skills\n".implode(' · ', $lines)));
        }

        if ($facings && count($facings) > 1) {
            $gallery = MediaGallery::new();
            foreach (Portrait::FACINGS as $facing) {
                if (isset($facings[$facing]) && ($png = Portrait::png($facings[$facing], 6))) {
                    $files["$facing.png"] = $png;
                    $gallery->addItem("attachment://$facing.png", "$name, ".strtolower(Portrait::LABELS[$facing]));
                }
            }
            if ($gallery->getItems()) { // a gallery may not be empty
                $container->addComponent(Separator::new())->addComponent(TextDisplay::new('### Avatar'))->addComponent($gallery);
            }
        }

        $components = [$container];
        if ($controls) {
            $key = 'character.view';
            if (count($slots) > 1) {
                $select = StringSelect::new(CustomId::pick($key))->setPlaceholder('Show another character');
                foreach (array_slice($slots, 0, Registry::MAX_OPTIONS, true) as $n => $entry) {
                    $label = Reply::clip(self::flat($entry['summary']['name'] ?? null) ?? "Character $n", 90);
                    $option = SelectMenuOption::new($label, (string) $n)->setDescription("Slot $n");
                    if ($n === $slot) {
                        $option->setDefault(true);
                    }
                    $select->addOption($option);
                }
                $components[] = ActionRow::new()->addComponent($select);
            }
            $components[] = ActionRow::new()->addComponent(
                Button::new(Button::STYLE_SECONDARY, CustomId::share($key, (string) $slot))->setLabel('Share in this channel')
            );
        }
        $reply = Reply::v2($components);
        foreach ($files as $file => $bytes) {
            $reply = $reply->withFile($file, $bytes);
        }

        return $reply;
    }

    /** Game text as safe Markdown: no mentions, links or formatting from player-chosen names. */
    private static function plain(?string $text): ?string
    {
        if ($text === null || ($text = trim($text)) === '') {
            return null;
        }
        $text = str_replace(['@', '<', '>'], ["@\u{200B}", '‹', '›'], $text);

        return preg_replace('/([\\\\*_~`|#\[\]()-])/', '\\\\$1', $text);
    }

    /** Game text for plain-text fields (select labels, alt text): trimmed, no markdown escapes. */
    private static function flat(?string $text): ?string
    {
        if ($text === null || ($text = trim(preg_replace('/\s+/u', ' ', $text) ?? '')) === '') {
            return null;
        }

        return str_replace('@', "@\u{200B}", $text);
    }

    private static function date(string $unix): ?string
    {
        return ctype_digit($unix) && (int) $unix > 946684800 ? gmdate('j M Y', (int) $unix) : null;
    }
}
