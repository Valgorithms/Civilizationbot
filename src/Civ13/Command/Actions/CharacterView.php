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

use Civ13\Async\FileReader;
use Civ13\Character\Portrait;
use Civ13\Character\WebProfiles;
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

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * `/civ character view`: the caller's own character card. Name, age, land,
 * faction, birth sign, flavour text, visible equipment (pick an item to see
 * its examine text) and skills from the last bed sleep, with the avatar
 * shown from all four sides. Private unless the owner presses Share.
 * Characters are found through the caller's Discord link only, so nobody
 * can open someone else's card.
 */
final class CharacterView extends BaseAction
{
    public const ACCENT = 0x6b8e23;
    private const SKILLS_SHOWN = 12;
    private \Closure $load;
    private ?WebProfiles $web;
    private bool $hasLook;
    private bool $hasWorld;

    /**
     * @param callable(string): (array{ckey: string, slots: array<int, array{summary: ?array, portraits: ?array, equipment?: ?array}>}|PromiseInterface) $load
     *        Characters for a Discord user ID, or a promise of them; throws or rejects with InvalidArgumentException carrying a message for the user.
     */
    public function __construct(callable $load, ?WebProfiles $web = null, bool $hasLook = false, bool $hasWorld = false)
    {
        $this->load = \Closure::fromCallable($load);
        $this->web = $web;
        $this->hasLook = $hasLook;
        $this->hasWorld = $hasWorld;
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
        $prefix = CustomId::activePrefix();

        return self::promise($this->load, $invocation->userId)->then(function (array $found) use ($invocation, $prefix) {
            $slots = $found['slots'];
            if (! $slots) {
                return Reply::text("No character sheet yet. Your sheet is saved each time your character sleeps in their own bed.", 'My character');
            }
            // "2" picks a character; "2-i3" also opens their third item's examine text;
            // "w2" shows or hides character 2 on the owner's civ13.com profile page.
            $wanted = $invocation->arg('value');
            $slot = array_key_first($slots);
            $item = null;
            $notice = null;
            if ($this->web && is_string($wanted) && preg_match('/^w(\d{1,2})$/D', $wanted, $match) && isset($slots[(int) $match[1]])
                && $invocation->source !== Invocation::SOURCE_SHARE) {
                $slot = (int) $match[1];
                $name = $slots[$slot]['summary']['name'] ?? "Character $slot";
                $on = $this->web->toggle($found['ckey'], $slot);
                $this->web->publish($found['ckey'], $slots);
                $notice = $on
                    ? "$name now shows on your profile page at civ13.com/profile/{$found['ckey']}. It updates about every half hour."
                    : "$name no longer shows on your profile page.";
            }
            if (is_string($wanted) && preg_match('/^(\d{1,2})(?:-i(\d{1,2}))?$/D', $wanted, $match) && isset($slots[(int) $match[1]])) {
                $slot = (int) $match[1];
                $item = isset($match[2]) && isset($slots[$slot]['equipment'][(int) $match[2]]) ? (int) $match[2] : null;
            }

            $shown = $this->web?->shown($found['ckey']);

            return CustomId::withPrefix($prefix, fn () => self::card($slot, $slots, $invocation->source !== Invocation::SOURCE_SHARE, $item, $shown, $notice, $this->hasLook, $this->hasWorld));
        });
    }

    /**
     * A loader's answer as a promise, whether it returned a value, a promise or threw.
     *
     * @return PromiseInterface<mixed>
     */
    public static function promise(\Closure $load, mixed ...$args): PromiseInterface
    {
        try {
            return resolve($load(...$args));
        } catch (\Throwable $e) {
            return reject($e);
        }
    }

    /**
     * The card, after drawing each portrait on its own loop tick so the
     * drawing never holds the event loop for long.
     *
     * @param  array<int, array{summary: ?array, portraits: ?array, equipment?: ?array}> $slots
     * @return PromiseInterface<Reply>
     */
    /** @param ?list<int> $shown Slots shown on the civ13.com profile page, or null when this bot can't show any. */
    public static function card(int $slot, array $slots, bool $controls, ?int $item = null, ?array $shown = null, ?string $notice = null, bool $hasLook = false, bool $hasWorld = false): PromiseInterface
    {
        $facings = self::facings($slots[$slot] ?? []);
        $jobs = [];
        if ($front = $facings['south'] ?? ($facings ? reset($facings) : null)) {
            $jobs['front.png'] = [$front, 4];
        }
        if (count($facings) > 1) {
            foreach (Portrait::FACINGS as $facing) {
                if (isset($facings[$facing])) {
                    $jobs["$facing.png"] = [$facings[$facing], 6];
                }
            }
        }
        $images = [];
        $chain = resolve(null);
        foreach ($jobs as $file => [$facing, $scale]) {
            // Plain closures, not fn(): an arrow function would capture $images by value.
            $chain = $chain->then(function () use (&$images, $file, $facing, $scale) {
                return FileReader::later(function () use (&$images, $file, $facing, $scale) {
                    if (($png = Portrait::png($facing, $scale)) !== null) {
                        $images[$file] = $png;
                    }
                });
            });
        }

        $prefix = CustomId::activePrefix();

        return $chain->then(function () use ($slot, $slots, $controls, $item, $shown, $notice, $hasLook, $hasWorld, &$images, $prefix) {
            return CustomId::withPrefix($prefix, static fn () => self::build($slot, $slots, $controls, $images, $item, $shown, $notice, $hasLook, $hasWorld));
        });
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function facings(array $entry): array
    {
        $facings = $entry['portraits'] ?? null;
        if (! $facings && ! empty($entry['summary']['portrait'])) {
            $facings = ['south' => $entry['summary']['portrait']]; // older sheets: front view only
        }

        return $facings ?: [];
    }

    /**
     * @param array<int, array{summary: ?array, portraits: ?array, equipment?: ?array}> $slots
     * @param array<string, string>                                  $images Drawn PNGs by file name.
     * @param ?int                                                   $item   The equipment entry being examined, if any.
     */
    private static function build(int $slot, array $slots, bool $controls, array $images, ?int $item = null, ?array $shown = null, ?string $notice = null, bool $hasLook = false, bool $hasWorld = false): Reply
    {
        $summary = $slots[$slot]['summary'] ?? [];
        $facings = self::facings($slots[$slot] ?? []);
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

        // The card's text, block by block; fit() keeps the whole card inside Discord's text limit.
        $blocks = ['header' => $header];
        if ($sign = self::plain($summary['sign'] ?? null)) {
            $text = self::plain(self::signDetail($summary['sign'] ?? '', $summary['sign_text'] ?? null));
            $blocks['sign'] = "**Born under $sign**".($text ? "\n$text" : '');
        }
        if ($flavor = self::plain($summary['flavor'] ?? null)) {
            // Placeholders like [hair color] were filled in by the game when the sheet was saved.
            $blocks['flavor'] = "### Flavour text\n$flavor";
        }
        $equipment = $slots[$slot]['equipment'] ?? [];
        if ($equipment) {
            $lines = [];
            foreach ($equipment as $n => $entry) {
                $line = '**'.ucfirst($entry['slot']).'** '.self::plain($entry['name']);
                $lines[] = $n === $item ? "▸ $line" : $line;
            }
            $blocks['equipment'] = "### Equipment\n".implode("\n", $lines);
            if ($item !== null && isset($equipment[$item])) {
                $blocks['item'] = '**'.self::plain($equipment[$item]['name'])."**\n".(self::plain($equipment[$item]['text']) ?? 'Nothing more to see.');
            }
        }
        if ($skills = array_slice($summary['skills'] ?? [], 0, self::SKILLS_SHOWN, true)) {
            $lines = [];
            foreach ($skills as $skill => $value) {
                $lines[] = '**'.ucwords(str_replace('_', ' ', $skill)).'** '.rtrim(rtrim(number_format($value, 1, '.', ''), '0'), '.');
            }
            $blocks['skills'] = "### Skills\n".implode(' · ', $lines);
        }
        $blocks = self::fit($blocks);

        $files = [];
        $container = Container::new()->setAccentColor(self::ACCENT);
        if (isset($images['front.png'])) {
            $files['front.png'] = $images['front.png'];
            $container->addComponent(Section::new()->addComponent(TextDisplay::new($blocks['header']))->setAccessory(Thumbnail::new('attachment://front.png')->setDescription((self::flat($summary['name'] ?? null) ?? "Character $slot") . ', front')));
        } else {
            $container->addComponent(TextDisplay::new($blocks['header']));
        }
        if (isset($blocks['sign'])) {
            $container->addComponent(TextDisplay::new($blocks['sign']));
        }
        if (isset($blocks['flavor'])) {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($blocks['flavor']));
        }
        if (isset($blocks['equipment'])) {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($blocks['equipment']));
        }
        // The opened item shows even when a long card left no room for the list.
        if (isset($blocks['item'])) {
            if (! isset($blocks['equipment'])) {
                $container->addComponent(Separator::new());
            }
            $container->addComponent(TextDisplay::new($blocks['item']));
        }
        if (isset($blocks['skills'])) {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($blocks['skills']));
        }

        if ($facings && count($facings) > 1) {
            $gallery = MediaGallery::new();
            foreach (Portrait::FACINGS as $facing) {
                if (isset($facings[$facing], $images["$facing.png"])) {
                    $files["$facing.png"] = $images["$facing.png"];
                    $gallery->addItem("attachment://$facing.png", "$name, ".strtolower(Portrait::LABELS[$facing]));
                }
            }
            if ($gallery->getItems()) { // a gallery may not be empty
                $container->addComponent(Separator::new())->addComponent(TextDisplay::new('### Avatar'))->addComponent($gallery);
            }
        }

        if ($controls && $notice !== null) {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new('-# '.self::plain($notice)));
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
            if ($equipment) {
                $examine = StringSelect::new(CustomId::pick($key, 'item'))->setPlaceholder('Examine an item');
                foreach (array_slice($equipment, 0, Registry::MAX_OPTIONS, true) as $n => $entry) {
                    $label = Reply::clip(self::flat($entry['name']) ?? 'Item', 90);
                    $option = SelectMenuOption::new($label, "$slot-i$n")->setDescription(ucfirst($entry['slot']));
                    if ($n === $item) {
                        $option->setDefault(true);
                    }
                    $examine->addOption($option);
                }
                $components[] = ActionRow::new()->addComponent($examine);
            }
            $row = ActionRow::new()->addComponent(
                Button::new(Button::STYLE_SECONDARY, CustomId::share($key, $item === null ? (string) $slot : "$slot-i$item"))->setLabel('Share in this channel')
            );
            if ($hasLook && $slot >= 1 && $slot <= 4) {
                $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(CharacterLook::KEY, (string) $slot))->setLabel('Look around'));
            }
            if ($hasWorld) {
                $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(WorldOverview::KEY))->setLabel('World'));
            }
            if ($shown !== null) {
                $on = in_array($slot, $shown, true);
                $row->addComponent(Button::new($on ? Button::STYLE_SUCCESS : Button::STYLE_SECONDARY, CustomId::act($key, "w$slot"))->setLabel($on ? 'Hide from website' : 'Show on website'));
            }
            $components[] = $row;
        }
        $reply = Reply::v2($components);
        foreach ($files as $file => $bytes) {
            $reply = $reply->withFile($file, $bytes);
        }

        return $reply;
    }

    /**
     * Clips the card's text blocks to one budget under Reply::TEXT_LIMIT, leaving
     * room for the avatar heading and alt text. An opened item, the header and the
     * sign are kept first; flavour text gives way last of all to the rest. Short
     * cards come back unchanged.
     *
     * @param  array<string, string> $blocks
     * @return array<string, string>
     */
    private static function fit(array $blocks): array
    {
        $budget = Reply::TEXT_LIMIT - 300;
        $out = [];
        foreach (['item', 'header', 'sign', 'skills', 'equipment', 'flavor'] as $key) {
            if (! isset($blocks[$key])) {
                continue;
            }
            if ($budget < 20) {
                continue;
            }
            $out[$key] = Reply::clip($blocks[$key], $budget);
            $budget -= mb_strlen($out[$key]);
        }

        return $out;
    }

    /**
     * The sign's description without a repeat of the heading: the game writes
     * "Born under the Owl, in early winter: ...", and the card already says
     * "Born under the Owl" above it.
     */
    private static function signDetail(string $sign, ?string $text): ?string
    {
        if ($text === null || ($sign = trim($sign)) === '') {
            return $text;
        }
        $prefix = '/^\s*born under\s+'.preg_quote($sign, '/').'\s*[,.:;-]?\s*/iu';
        $rest = preg_replace($prefix, '', $text, 1);
        if (! is_string($rest) || $rest === $text || trim($rest) === '') {
            return $text;
        }

        return mb_strtoupper(mb_substr($rest, 0, 1)).mb_substr($rest, 1);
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
