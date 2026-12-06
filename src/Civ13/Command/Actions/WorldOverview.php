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
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\SelectMenuOption;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ world overview`: every land and ocean with whether it is online, its
 * players and epoch, and a picker that opens one region's card. The same
 * public facts as the game's World Overview; nothing is woken.
 */
final class WorldOverview extends BaseAction
{
    public const ACCENT = 0x3b6e8f;
    public const KEY = 'world.overview';
    private \Closure $load;

    /** @param callable(): ?array $load The WorldStatus snapshot, or null when there is none. */
    public function __construct(callable $load)
    {
        $this->load = \Closure::fromCallable($load);
    }

    public function path(): array
    {
        return ['world', 'overview'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'World overview';
    }

    public function description(): string
    {
        return 'See every land and ocean: who is online, epochs and seasons';
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $world = ($this->load)();
        if (! $world || ! $world['regions']) {
            return resolve(Reply::text("The world's status isn't available right now. Try again in a few minutes.", 'World overview'));
        }

        return resolve(self::card($world, $invocation->source !== Invocation::SOURCE_SHARE));
    }

    public static function card(array $world, bool $controls): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## World overview\n".self::updated($world)));
        foreach (['Land' => 'Lands', 'Ocean' => 'Oceans'] as $kind => $heading) {
            $lines = [];
            foreach ($world['regions'] as $region) {
                if ($region['kind'] === $kind) {
                    $lines[] = self::line($region, $region['id'] === $world['mainland']);
                }
            }
            if ($lines) {
                $container->addComponent(Separator::new())->addComponent(TextDisplay::new(Reply::clip("### $heading\n".implode("\n", $lines), 3500)));
            }
        }
        $components = [$container];
        if ($controls) {
            $select = StringSelect::new(CustomId::pick(WorldRegion::KEY))->setPlaceholder('Open a region');
            foreach (array_slice($world['regions'], 0, Registry::MAX_OPTIONS, true) as $id => $region) {
                $select->addOption(SelectMenuOption::new(Reply::clip(str_replace('@', "@\u{200B}", $region['name']), 90), $id)->setDescription("{$region['kind']} · {$region['state']}"));
            }
            $components[] = ActionRow::new()->addComponent($select);
            $components[] = ActionRow::new()->addComponent(
                Button::new(Button::STYLE_SECONDARY, CustomId::share(self::KEY, 'all'))->setLabel('Share in this channel')
            );
        }

        return Reply::v2($components);
    }

    /** One region's line: state dot, name, then whatever is known. */
    public static function line(array $region, bool $mainland = false): string
    {
        $facts = [$region['state']];
        if ($region['players'] !== null) {
            $facts[] = $region['players'] === 1 ? '1 player' : "{$region['players']} players";
        }
        foreach (['epoch', 'season'] as $field) {
            if ($region[$field] !== null) {
                $facts[] = $region[$field];
            }
        }
        if ($region['stage'] !== null && ! $mainland) {
            $facts[] = $region['stage'].($region['paused'] ? ' (paused)' : '');
        }

        return self::dot($region['state']).' **'.self::name($region['name']).'**'.($mainland ? ' · mainland' : '').' · '.implode(' · ', $facts);
    }

    public static function dot(string $state): string
    {
        return ['Online' => '🟢', 'Asleep' => '🔵', 'Offline' => '⚫'][$state] ?? '⚪';
    }

    /** Region names come from the host's group file; still keep them plain. */
    public static function name(string $name): string
    {
        $name = str_replace(['@', '<', '>'], ["@\u{200B}", '‹', '›'], $name);

        return preg_replace('/([\\\\*_~`|#\[\]()-])/', '\\\\$1', $name) ?? '';
    }

    public static function updated(array $world): string
    {
        return $world['fresh']
            ? "-# Updated <t:{$world['sampled_at']}:R>"
            : "-# The host's last update was <t:{$world['sampled_at']}:R>, so states show as Unknown.";
    }
}
