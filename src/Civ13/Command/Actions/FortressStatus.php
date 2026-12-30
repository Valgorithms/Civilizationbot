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
use Civ13\Command\Tier;
use Civ13\World\AgentBridgeError;
use Civ13\World\FortressPlay;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

/**
 * `/civ fortress status [fortress]`: live summary via `fortress_summary` for
 * an awake PS13 fortress slot, falling back to FortressDirectory when parked.
 */
final class FortressStatus extends BaseAction
{
    public const KEY = 'fortress.status';
    public const ACCENT = 0x8b4513;

    public function __construct(private FortressPlay $fortress)
    {
    }

    public function path(): array
    {
        return ['fortress', 'status'];
    }

    public function category(): string
    {
        return 'Fortress';
    }

    public function label(): string
    {
        return 'Fortress status';
    }

    public function description(): string
    {
        return 'Live summary of a Fortress Mode hold (falls back to lobby info when asleep)';
    }

    public function tier(): Tier
    {
        return Tier::Everyone;
    }

    public function params(): array
    {
        return [Param::string('fortress', 'Fortress name or 8-character ID (leave out for the active one)', false, 64)];
    }

    public function ephemeral(): bool
    {
        return false;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $value = $invocation->arg('value');
        $raw = is_string($value) && $value !== '' && $value !== 'active' ? $value : $invocation->arg('fortress');
        $wanted = is_string($raw) ? trim($raw) : null;

        $prefix = CustomId::activePrefix();

        return $this->fortress->summary($wanted !== '' ? $wanted : null)->then(
            fn (array $data) => CustomId::withPrefix($prefix, static fn () => self::card($data, $invocation->source !== Invocation::SOURCE_SHARE)),
            fn (\Throwable $e) => self::failure($e)
        );
    }

    public static function card(array $data, bool $controls = true): Reply
    {
        $summary = $data['summary'];
        $live = ($data['source'] ?? '') === 'live';
        $id = (string) ($summary['id'] ?? '');
        $name = WorkOrders::escape((string) ($summary['name'] ?? 'Fortress'));
        $title = is_string($summary['title'] ?? null) && $summary['title'] !== ''
            ? ' · '.WorkOrders::escape($summary['title'])
            : '';

        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## $name$title".($id !== '' ? "\n-# ID `$id`" : '')));

        if (! $live) {
            $state = match ($summary['state'] ?? 'parked') {
                'running' => 'running (live summary unavailable)',
                'loading' => 'starting up',
                'queued' => 'waiting for a slot (#'.((int) ($summary['queue_number'] ?? 0)).' in line)',
                default => 'asleep',
            };
            $vis = ($summary['public'] ?? true) ? 'public' : 'private';
            $members = (int) ($summary['members'] ?? 0);
            $lines = [
                "⚪ **State** $state",
                '**Led by** '.WorkOrders::escape((string) ($summary['owner'] ?? 'unknown')),
                "**Members** $members ($vis)",
            ];
            if (is_string($summary['created'] ?? null) && $summary['created'] !== '') {
                $lines[] = '**Founded** '.WorkOrders::escape($summary['created']);
            }
            $note = ($summary['state'] ?? 'parked') === 'running'
                ? '-# Live summary is temporarily unavailable. Showing saved lobby info.'
                : '-# Join this fortress from the lobby for live stats.';
            $container->addComponent(Separator::new())
                ->addComponent(TextDisplay::new(implode("\n", $lines)))
                ->addComponent(TextDisplay::new($note));
        } else {
            $stats = [];
            $when = trim(($summary['season'] ?? '').(isset($summary['year']) && $summary['year'] !== null ? ', Year '.$summary['year'] : ''));
            if ($when !== '') {
                $stats[] = '**Date** '.WorkOrders::escape($when);
            }
            if ($summary['population'] !== null) {
                $stats[] = '**Population** '.$summary['population'];
            }
            if ($summary['players'] !== null) {
                $stats[] = '**Players online** '.$summary['players'];
            }
            if ($summary['wealth'] !== null) {
                $stats[] = '**Wealth** '.number_format((int) $summary['wealth']);
            }
            $container->addComponent(Separator::new())
                ->addComponent(TextDisplay::new($stats !== [] ? implode("\n", $stats) : '🟢 Running.'));

            $details = [];
            if (($stock = self::formatSummaryField($summary['stockpiles'] ?? null)) !== '') {
                $details[] = "**Stockpiles** $stock";
            }
            if (($squads = self::formatSummaryField($summary['squads'] ?? null)) !== '') {
                $details[] = "**Squads** $squads";
            }
            if (($threats = self::formatSummaryField($summary['threats'] ?? null)) !== '') {
                $details[] = "**Threats** $threats";
            }
            if ($details !== []) {
                $container->addComponent(TextDisplay::new(Reply::clip(implode("\n", $details), 1200)));
            }
            $chronicle = is_array($summary['chronicle_recent'] ?? null) ? $summary['chronicle_recent'] : [];
            if ($chronicle !== []) {
                $lines = array_map(static fn (string $line): string => '- '.WorkOrders::escape(Reply::clip($line, 200)), array_slice($chronicle, 0, 5));
                $container->addComponent(Separator::new())
                    ->addComponent(TextDisplay::new(Reply::clip("### Recent chronicle\n".implode("\n", $lines), 1200)));
            }
            $container->addComponent(TextDisplay::new('-# Live summary from the running fortress.'));
        }

        $components = [$container];
        if ($controls) {
            $token = $id !== '' && CustomId::validValue(strtolower($id)) ? strtolower($id) : 'active';
            $row = ActionRow::new()
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, $token))->setLabel('Refresh'));
            if ($live) {
                $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(FortressOrders::KEY, 'list'))->setLabel('Orders'));
                $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(FortressLook::KEY, 'dwarf'))->setLabel('Look'));
            }
            $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(FortressListAction::KEY))->setLabel('All fortresses'));
            $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::share(self::KEY, $token))->setLabel('Share'));
            $components[] = $row;
        }

        return Reply::v2($components);
    }

    public static function failure(\Throwable $e): Reply
    {
        if ($e instanceof AgentBridgeError && in_array($e->code_name, ['not_found', 'offline', 'refused', 'invalid_args'], true)) {
            return Reply::error($e->getMessage());
        }

        return Reply::error("Couldn't read fortress status right now. Try again in a moment.");
    }

    private static function formatSummaryField(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return WorkOrders::escape(Reply::clip(trim($value), 250));
        }
        if (! is_array($value) || $value === []) {
            return '';
        }
        $parts = [];
        $assoc = ! array_is_list($value);
        foreach (array_slice($value, 0, 6, true) as $k => $v) {
            if (is_scalar($v)) {
                $parts[] = $assoc ? WorkOrders::escape((string) $k).': '.WorkOrders::escape((string) $v) : WorkOrders::escape((string) $v);
            } elseif (is_array($v) && is_string($v['name'] ?? null)) {
                $extra = isset($v['count']) && is_scalar($v['count']) ? ' ('.$v['count'].')' : '';
                $parts[] = WorkOrders::escape($v['name']).$extra;
            }
        }
        if (count($value) > 6) {
            $parts[] = '+'.(count($value) - 6).' more';
        }

        return implode(', ', $parts);
    }
}
