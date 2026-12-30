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

/**
 * `/civ world overview`: every land and ocean with whether it is online, its
 * players and epoch, and a picker that opens one region's card. The same
 * public facts as the game's World Overview; nothing is woken.
 */
final class WorldOverview extends BaseAction
{
    public const ACCENT = 0x3b6e8f;
    public const KEY = 'world.overview';
    /** Text for both region sections, leaving room for the header within Discord's 4,000. */
    private const TEXT_BUDGET = 3600;
    private \Closure $load;

    /** @param callable(): (?array|PromiseInterface) $load The WorldStatus snapshot (or a promise of it), null when there is none. */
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
        $prefix = CustomId::activePrefix();

        return CharacterView::promise($this->load)->then(function (?array $world) use ($invocation, $prefix) {
            if (! $world || ! $world['regions']) {
                return Reply::text("The world's status isn't available right now. Try again in a few minutes.", 'World overview');
            }

            $page = $invocation->arg('value');

            return CustomId::withPrefix($prefix, static fn () => self::card($world, $invocation->source !== Invocation::SOURCE_SHARE, is_string($page) && ctype_digit($page) ? (int) $page : 0));
        });
    }

    /** @param int $page Which 25 regions the picker offers. */
    public static function card(array $world, bool $controls, int $page = 0): Reply
    {
        $ordered = self::ordered($world['regions'], $world['mainland']);
        $onlineRegions = 0;
        $totalPlayers = 0;
        foreach ($ordered as $region) {
            if (($region['state'] ?? '') === 'Online') {
                $onlineRegions++;
                $totalPlayers += max(0, (int) ($region['players'] ?? 0));
            }
        }
        $summary = '**'.$onlineRegions.' '.($onlineRegions === 1 ? 'region' : 'regions').' online · '.$totalPlayers.' '.($totalPlayers === 1 ? 'player' : 'players').'**';
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## World overview\n{$summary}\n".self::updated($world)));
        // Discord allows 4,000 characters of text across a whole message, so both
        // sections share one budget; lines that do not fit are counted instead.
        $budget = self::TEXT_BUDGET;
        foreach (['Land' => 'Lands', 'Ocean' => 'Oceans'] as $kind => $heading) {
            $lines = [];
            foreach ($ordered as $region) {
                if ($region['kind'] === $kind) {
                    $lines[] = self::line($region, $region['id'] === $world['mainland']);
                }
            }
            if (! $lines) {
                continue;
            }
            $text = "### $heading";
            foreach ($lines as $n => $line) {
                $more = count($lines) - $n;
                if (mb_strlen($text) + mb_strlen($line) + 40 > $budget) {
                    $text .= "\n-# and $more more".($controls ? ', in the picker below' : ', with /civ world overview');
                    break;
                }
                $text .= "\n$line";
            }
            $budget -= mb_strlen($text);
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($text));
        }
        $components = [$container];
        if ($controls) {
            $pages = max(1, (int) ceil(count($ordered) / Registry::MAX_OPTIONS));
            $page = max(0, min($page, $pages - 1));
            $select = StringSelect::new(CustomId::pick(WorldRegion::KEY))->setPlaceholder($pages > 1 ? 'Open a region (page '.($page + 1)." of $pages)" : 'Open a region');
            foreach (array_slice($ordered, $page * Registry::MAX_OPTIONS, Registry::MAX_OPTIONS, true) as $id => $region) {
                $select->addOption(SelectMenuOption::new(Reply::clip(str_replace('@', "@\u{200B}", $region['name']), 90), $id)->setDescription("{$region['kind']} · {$region['state']}"));
            }
            $components[] = ActionRow::new()->addComponent($select);
            $buttons = ActionRow::new()
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(self::KEY))->setLabel('Refresh'));
            if ($pages > 1) {
                $buttons->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, (string) (($page + 1) % $pages)))->setLabel('More regions'));
            }
            $buttons->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::share(self::KEY, 'all'))->setLabel('Share in this channel'));
            $components[] = $buttons;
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

    /**
     * Orders regions for display: Online first (most players descending, then mainland),
     * followed by Asleep, Offline, and Unknown, preserving snapshot order on ties.
     *
     * @param  array<string, array> $regions
     * @return array<string, array>
     */
    public static function ordered(array $regions, ?string $mainland = null): array
    {
        $rank = ['Online' => 0, 'Asleep' => 1, 'Offline' => 2];
        $indexed = [];
        $i = 0;
        foreach ($regions as $id => $region) {
            $indexed[] = ['id' => $id, 'index' => $i++, 'region' => $region];
        }
        usort($indexed, static function (array $a, array $b) use ($rank, $mainland): int {
            $ra = $rank[$a['region']['state'] ?? ''] ?? 3;
            $rb = $rank[$b['region']['state'] ?? ''] ?? 3;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            if ($ra === 0) {
                $players = ($b['region']['players'] ?? -1) <=> ($a['region']['players'] ?? -1);
                if ($players !== 0) {
                    return $players;
                }
                $main = ($b['id'] === $mainland ? 1 : 0) <=> ($a['id'] === $mainland ? 1 : 0);
                if ($main !== 0) {
                    return $main;
                }
            }

            return $a['index'] <=> $b['index'];
        });
        $out = [];
        foreach ($indexed as $item) {
            $out[$item['id']] = $item['region'];
        }

        return $out;
    }

    public static function updated(array $world): string
    {
        return $world['fresh']
            ? "-# Updated <t:{$world['sampled_at']}:R>"
            : "-# Last updated <t:{$world['sampled_at']}:R> · live status unavailable";
    }
}
