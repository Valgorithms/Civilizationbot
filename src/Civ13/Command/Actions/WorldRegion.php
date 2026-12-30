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
use Civ13\Command\Param;
use Civ13\Command\Reply;
use Civ13\World\WorldStatus;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ world region <region>`: one land or ocean. Its state, players,
 * epoch, local time, season and settlement stage, plus which of the caller's
 * own characters last slept there (left out when shared).
 */
final class WorldRegion extends BaseAction
{
    public const KEY = 'world.region';
    private \Closure $load;
    private ?\Closure $characters;

    /**
     * @param callable(): (?array|PromiseInterface)        $load       The WorldStatus snapshot (or a promise of it), or null.
     * @param ?callable(string): (array|PromiseInterface)  $characters The caller's characters (CharacterView's loader); optional.
     */
    public function __construct(callable $load, ?callable $characters = null)
    {
        $this->load = \Closure::fromCallable($load);
        $this->characters = $characters ? \Closure::fromCallable($characters) : null;
    }

    public function path(): array
    {
        return ['world', 'region'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Region info';
    }

    public function description(): string
    {
        return 'One land or ocean: status, epoch, local time, season and settlement';
    }

    public function params(): array
    {
        return [Param::string('region', 'The land or ocean, by name', true, 64)];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $prefix = CustomId::activePrefix();

        return CharacterView::promise($this->load)->then(function (?array $world) use ($invocation, $prefix) {
            if (! $world || ! $world['regions']) {
                return Reply::text("The world's status isn't available right now. Try again in a few minutes.", 'Region info');
            }
            $wanted = $invocation->arg('value') ?? $invocation->arg('region');
            $id = is_string($wanted) ? WorldStatus::find($world['regions'], $wanted) : null;
            if ($id === null) {
                $names = array_map(fn (array $region): string => WorldOverview::name($region['name']), $world['regions']);

                return Reply::error(Reply::clip("There's no land or ocean by that name. Try one of: ".implode(', ', $names).'.', 1000));
            }
            // Character names only go in private replies: slash commands and hub clicks
            // answer ephemerally, while a prefix reply or a share posts in the channel.
            $private = in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true);
            $mine = $private ? $this->charactersIn($invocation->userId, $world['regions'][$id]['name']) : resolve([]);

            return $mine->then(fn (array $names) => CustomId::withPrefix($prefix, static fn () => self::card($world, $id, $names, $invocation->source !== Invocation::SOURCE_SHARE)));
        });
    }

    /** @param list<string> $mine Names of the caller's characters who last slept here. */
    public static function card(array $world, string $id, array $mine, bool $controls): Reply
    {
        $region = $world['regions'][$id];
        $mainland = $id === $world['mainland'];
        $header = '## '.WorldOverview::name($region['name'])."\n".WorldOverview::dot($region['state'])." {$region['kind']}".($mainland ? ' · mainland' : '')." · {$region['state']}";
        $facts = [];
        if ($region['players'] !== null) {
            $facts[] = '**Players online** '.$region['players'];
        }
        if ($region['epoch'] !== null) {
            $facts[] = '**Epoch** '.$region['epoch'];
        }
        if ($region['clock'] !== null) {
            $facts[] = '**Local time** '.$region['clock'].($region['phase'] !== null ? " ({$region['phase']})" : '');
        }
        if ($region['season'] !== null) {
            $facts[] = '**Season** '.$region['season'];
        }
        if ($region['stage'] !== null) {
            $facts[] = '**Settlement** '.$region['stage'].($region['paused'] ? ', new starts paused' : '');
        }
        if (! $facts) {
            $facts[] = $region['state'] === 'Online' ? 'No details yet.' : 'Details show while it is online.';
        }
        $container = Container::new()->setAccentColor(WorldOverview::ACCENT)
            ->addComponent(TextDisplay::new($header."\n".WorldOverview::updated($world)))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(implode("\n", $facts)));
        if ($mine) {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new(Reply::clip('### Your characters here'."\n".implode(', ', array_map([WorldOverview::class, 'name'], $mine))."\n-# Where each last slept in their bed. Only you see this.", 1500)));
        }
        $components = [$container];
        if ($controls) {
            $components[] = ActionRow::new()
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(WorldOverview::KEY, 'all'))->setLabel('All regions'))
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::share(self::KEY, $id))->setLabel('Share in this channel'));
        }

        return Reply::v2($components);
    }

    /** @return PromiseInterface<list<string>> */
    private function charactersIn(string $userId, string $regionName): PromiseInterface
    {
        if (! $this->characters) {
            return resolve([]);
        }

        return CharacterView::promise($this->characters, $userId)->then(function (array $found) use ($regionName) {
            $names = [];
            foreach ($found['slots'] ?? [] as $slot => $entry) {
                $land = $entry['summary']['land'] ?? null;
                if (is_string($land) && mb_strtolower(html_entity_decode($land, ENT_QUOTES | ENT_HTML5, 'UTF-8')) === mb_strtolower($regionName)) {
                    $names[] = is_string($entry['summary']['name'] ?? null) ? $entry['summary']['name'] : "Character $slot";
                }
            }

            return $names;
        }, fn () => []); // not linked or no records: the card still shows the region
    }
}
