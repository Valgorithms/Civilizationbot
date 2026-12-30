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
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\World\FortressPlay;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\SelectMenuOption;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use Civ13\Command\Registry;
use React\Promise\PromiseInterface;

/**
 * `/civ fortress list`: Components V2 listing of Pocket Stronghold 13
 * fortresses (running, starting, queued, parked), overlaying awake slot
 * player counts when available. Complements the legacy `!fortresses` command.
 */
final class FortressListAction extends BaseAction
{
    public const KEY = 'fortress.list';
    public const ACCENT = 0x8b4513;

    public function __construct(private FortressPlay $fortress)
    {
    }

    public function path(): array
    {
        return ['fortress', 'list'];
    }

    public function category(): string
    {
        return 'Fortress';
    }

    public function label(): string
    {
        return 'Fortresses';
    }

    public function description(): string
    {
        return 'List Fortress Mode holds: running, waiting for a slot, and asleep';
    }

    public function tier(): Tier
    {
        return Tier::Everyone;
    }

    public function ephemeral(): bool
    {
        return false;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $prefix = CustomId::activePrefix();

        return $this->fortress->listing()->then(
            fn (array $data) => CustomId::withPrefix($prefix, static fn () => self::card($data['directory'], $data['awake'], $invocation->source !== Invocation::SOURCE_SHARE))
        );
    }

    /**
     * @param array{fortresses: list<array>, max_running: ?int, allow_private: ?bool}|null $directory
     * @param array<string, array{name: string, port: int, kind: string, fortress_id: ?string, players: ?int}> $awake
     */
    public static function card(?array $directory, array $awake = [], bool $controls = true): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new('## Fortresses'));

        $awakeById = [];
        foreach ($awake as $entry) {
            if ($entry['kind'] === 'PS13_FORT' && $entry['fortress_id'] !== null) {
                $awakeById[strtolower($entry['fortress_id'])] = $entry;
            }
        }

        $pickable = [];
        if ($directory === null) {
            if ($awakeById === []) {
                $container->addComponent(TextDisplay::new('The Fortress lobby has no fortress list yet.'));
            } else {
                $runningEntries = array_values($awakeById);
                usort($runningEntries, static fn (array $a, array $b): int => (($b['players'] ?? -1) <=> ($a['players'] ?? -1)) ?: strcasecmp($a['name'], $b['name']));
                $lines = [];
                foreach ($runningEntries as $entry) {
                    $players = $entry['players'] !== null ? " · {$entry['players']} online" : '';
                    $lines[] = '🟢 **'.WorkOrders::escape($entry['name'])."** (`{$entry['fortress_id']}`) · running$players";
                    $id = strtolower((string) $entry['fortress_id']);
                    if (CustomId::validPick($id)) {
                        $pickable[$id] = ['label' => (string) $entry['name'], 'desc' => 'Running'.$players];
                    }
                }
                $container->addComponent(TextDisplay::new(Reply::clip(implode("\n", $lines), 3200)));
            }
        } elseif ($directory['fortresses'] === []) {
            $container->addComponent(TextDisplay::new('No fortresses yet. Found one from the Fortress lobby: press Ready and choose Embark.'));
        } else {
            $fortresses = $directory['fortresses'];
            $stateOrder = ['running' => 0, 'loading' => 1, 'queued' => 2, 'parked' => 3];
            $indexed = [];
            foreach (array_values($fortresses) as $i => $fort) {
                $live = $awakeById[strtolower((string) $fort['id'])] ?? null;
                $indexed[] = ['index' => $i, 'fort' => $fort, 'players' => $live !== null ? ($live['players'] ?? -1) : -1];
            }
            usort($indexed, static function (array $a, array $b) use ($stateOrder): int {
                $sa = $stateOrder[$a['fort']['state'] ?? 'parked'] ?? 3;
                $sb = $stateOrder[$b['fort']['state'] ?? 'parked'] ?? 3;
                if ($sa !== $sb) {
                    return $sa <=> $sb;
                }
                if ($sa === 0 && $a['players'] !== $b['players']) {
                    return $b['players'] <=> $a['players'];
                }

                return $a['index'] <=> $b['index'];
            });
            $fortresses = array_column($indexed, 'fort');
            $running = count(array_filter($fortresses, static fn (array $f): bool => $f['state'] === 'running'));
            $cap = $directory['max_running'] !== null ? " (up to {$directory['max_running']} running at once)" : '';
            $container->addComponent(TextDisplay::new(count($fortresses).' '.(count($fortresses) === 1 ? 'fortress' : 'fortresses').", $running running$cap."))
                ->addComponent(Separator::new());

            $place = 0;
            $lines = [];
            $budget = 3000;
            foreach ($fortresses as $index => $fort) {
                $dot = match ($fort['state']) {
                    'running' => '🟢',
                    'loading' => '🟡',
                    'queued' => '🟠',
                    default => '⚪',
                };
                $state = match ($fort['state']) {
                    'running' => 'running',
                    'loading' => 'starting up',
                    'queued' => 'waiting (#'.(++$place).' in line)',
                    default => 'asleep',
                };
                $live = $awakeById[strtolower((string) $fort['id'])] ?? null;
                $players = $live !== null && $live['players'] !== null ? " · {$live['players']} online" : '';
                $vis = $fort['public'] ? '' : ' · private';
                $id = strtolower((string) $fort['id']);
                if (CustomId::validPick($id)) {
                    $pickable[$id] = ['label' => (string) $fort['name'], 'desc' => ucfirst($state).$players];
                }
                $line = "$dot **".WorkOrders::escape((string) $fort['name'])."** (`{$fort['id']}`) · $state$players\n-# Led by ".WorkOrders::escape((string) $fort['owner'])." · {$fort['members']} ".($fort['members'] === 1 ? 'member' : 'members').$vis;
                if (mb_strlen($line) + 1 > $budget) {
                    $rest = count($fortresses) - $index;
                    $lines[] = "-# …and $rest more.";
                    break;
                }
                $budget -= mb_strlen($line) + 1;
                $lines[] = $line;
            }
            $container->addComponent(TextDisplay::new(implode("\n", $lines)));
        }

        $container->addComponent(TextDisplay::new('-# Pick a fortress below or use `/civ fortress status` for a live summary.'));
        $components = [$container];
        if ($controls) {
            if ($pickable !== []) {
                $select = StringSelect::new(CustomId::pick(FortressStatus::KEY))->setPlaceholder('Inspect a fortress');
                foreach (array_slice($pickable, 0, Registry::MAX_OPTIONS, true) as $id => $entry) {
                    $label = Reply::clip(str_replace('@', "@\u{200B}", $entry['label']), 90);
                    $select->addOption(SelectMenuOption::new($label, (string) $id)->setDescription(Reply::clip($entry['desc'], 100)));
                }
                $components[] = ActionRow::new()->addComponent($select);
            }
            $components[] = ActionRow::new()
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(self::KEY))->setLabel('Refresh'))
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::share(self::KEY, 'all'))->setLabel('Share'));
        }

        return Reply::v2($components);
    }
}
