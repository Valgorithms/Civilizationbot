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
use Civ13\World\AgentBridgeError;
use Civ13\World\WorkBoards;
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
 * `/civ orders view`: the faction work boards of the caller's characters in
 * every land that is awake, with Post and Cancel for officers. Faction-only,
 * so it only answers privately (never as a prefix reply or a share).
 */
final class WorkOrders extends BaseAction
{
    public const KEY = 'orders.view';
    public const ACCENT = 0xc9a227;
    /** Bridge errors where the game answered and changed nothing. */
    public const REFUSALS = ['refused', 'not_found', 'invalid_args'];

    /** Discord's limit on all text in one Components V2 message. */
    public const TEXT_BUDGET = 4000;
    private const FOOTER = '-# Deliveries are turned in and collected at the board in game. Only you see this.';
    private const NO_BOARDS = "None of your characters in a land that's awake belongs to a faction with a work board.\n-# Lands that are asleep don't answer until someone wakes them.";

    public const GOODS = ['logs' => 'Logs', 'planks' => 'Sawmill planks', 'flint' => 'Unworked flint'];
    public const PAYMENTS = ['copper' => 'copper', 'silver' => 'silver', 'gold' => 'gold', 'credit' => 'credit'];

    public function __construct(private WorkBoards $boards)
    {
    }

    public function path(): array
    {
        return ['orders', 'view'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Work orders';
    }

    public function description(): string
    {
        return "Your faction's work board: open orders, and post or cancel as an officer";
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if ($refusal = self::privateOnly($invocation)) {
            return resolve($refusal);
        }

        $prefix = CustomId::activePrefix();
        $value = $invocation->arg('value');
        if (is_string($value) && str_starts_with($value, 'w-')) {
            return $this->wake($invocation->userId, substr($value, 2), $prefix);
        }

        return $this->boards->load($invocation->userId)->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found)));
    }

    /** The Wake button: wakes a suspended land where the caller has a character, then shows the boards. */
    private function wake(string $userId, string $regionId, string $prefix): PromiseInterface
    {
        return $this->boards->wake($userId, $regionId)->then(
            fn (array $woke) => $this->boards->load($userId, $woke['region'])->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found, $woke['awake']
                ? self::escape($woke['land']).' is awake.'
                : self::escape($woke['land'])." is still waking. Press Refresh in a minute."))),
            fn (\Throwable $e) => $e instanceof \InvalidArgumentException || ($e instanceof AgentBridgeError && $e->code_name === 'refused')
                ? Reply::error($e->getMessage())
                : Reply::error("The host didn't answer, so the land may still be asleep. Try again in a moment.")
        );
    }

    /** A game refusal names its reason; a lost reply may still have been applied. */
    public static function failure(\Throwable $e, string $what): Reply
    {
        if ($e instanceof AgentBridgeError && in_array($e->code_name, self::REFUSALS, true)) {
            return Reply::error('The board refused: '.$e->getMessage());
        }
        if ($e instanceof AgentBridgeError && in_array($e->code_name, ['unauthorized', 'forbidden'], true)) {
            return Reply::error("That land isn't set up to take orders from Discord yet. Nothing was changed.");
        }

        return Reply::error("No answer came back from the land, so the $what may or may not have gone through. Refresh the board with `/civ orders view` before trying again.");
    }

    /** Before choosing a board on the player's behalf, every awake land must have answered. */
    public static function incomplete(array $found): ?Reply
    {
        return $found['unreachable'] ? Reply::error(Reply::clip('No answer from '.implode(', ', array_map([self::class, 'escape'], $found['unreachable'])).", so your boards there can't be checked. Try again in a moment, or use the Cancel menu on `/civ orders view`.", 1000)) : null;
    }

    /** Faction data goes only to the caller, in a reply only they see. */
    public static function privateOnly(Invocation $invocation): ?Reply
    {
        return in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true) ? null
            : Reply::error('Work orders are private to your faction. Use `/civ orders view` to see them.');
    }

    /** @param array{boards: list<array>, unreachable: list<string>, meta: ?array} $found */
    public static function card(array $found, ?string $notice = null): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)->addComponent(TextDisplay::new('## Work orders'));
        if ($notice !== null) {
            $container->addComponent(TextDisplay::new(Reply::clip($notice, 500)));
        }
        if (! $found['boards']) {
            $container->addComponent(TextDisplay::new(self::NO_BOARDS));
        }
        [$sleepText, $wakeRow] = self::sleepingLands($found['sleeping'] ?? []);
        if ($sleepText !== null) {
            $container->addComponent(TextDisplay::new($sleepText));
        }
        $silent = $found['unreachable'] ? Reply::clip('-# No answer from '.implode(', ', array_map([self::class, 'escape'], $found['unreachable'])).'.', 300) : null;
        // Every fixed line is counted first; boards share what is left.
        $budget = self::TEXT_BUDGET - mb_strlen('## Work orders') - mb_strlen(self::FOOTER) - 80
            - ($notice !== null ? mb_strlen(Reply::clip($notice, 500)) : 0) - ($silent !== null ? mb_strlen($silent) : 0)
            - (! $found['boards'] ? mb_strlen(self::NO_BOARDS) : 0) - ($sleepText !== null ? mb_strlen($sleepText) : 0);
        $omitted = 0;
        $cancel = StringSelect::new(CustomId::pick(WorkOrderCancel::KEY))->setPlaceholder('Cancel an order and refund its coins');
        $cancellable = 0;
        $officer = false;
        foreach ($found['boards'] as $board) {
            if ($budget < 200) {
                ++$omitted;
                continue;
            }
            $lines = ['### '.self::escape($board['faction']).' board · '.self::escape($board['land']),
                '-# As '.self::escape($board['name']).($board['officer'] ? ', an officer'.($board['treasury'] ? '' : '. The strongbox must be closed and on the board\'s level to pay for new orders.') : '')];
            if (! $board['orders']) {
                $lines[] = 'No open orders.';
            }
            foreach ($board['orders'] as $order) {
                $lines[] = self::orderLine($order);
                if ($board['officer'] && $cancellable < 25 && ($value = WorkBoards::orderValue($board, $order['id']))) {
                    $cancel->addOption(SelectMenuOption::new(Reply::clip("#{$order['id']} ".self::goods($order['item'])." · {$board['land']}", 100), $value));
                    ++$cancellable;
                }
            }
            $officer = $officer || $board['officer'];
            $text = Reply::clip(implode("\n", $lines), min(1500, $budget));
            $budget -= mb_strlen($text);
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($text));
        }
        if ($omitted) {
            $container->addComponent(TextDisplay::new("-# $omitted more board".($omitted === 1 ? '' : 's').' left out to fit Discord\'s message limit.'));
        }
        if ($silent !== null) {
            $container->addComponent(TextDisplay::new($silent));
        }
        $container->addComponent(TextDisplay::new(self::FOOTER));
        $components = [$container];
        $buttons = ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(self::KEY))->setLabel('Refresh'));
        if ($officer) {
            $buttons->addComponent(Button::new(Button::STYLE_PRIMARY, CustomId::run(WorkOrderPost::KEY))->setLabel('Post an order'));
        }
        $components[] = $buttons;
        if ($wakeRow !== null) {
            $components[] = $wakeRow;
        }
        if ($cancellable) {
            $components[] = ActionRow::new()->addComponent($cancel);
        }

        return Reply::v2($components);
    }

    /**
     * Lines and Wake buttons for sleeping lands where the caller has a character.
     * Only a land suspended in memory can be woken; one shut down to disk cannot.
     *
     * @param  list<array{region: string, land: string, cold: bool}> $sleeping
     * @return array{0: ?string, 1: ?ActionRow}
     */
    public static function sleepingLands(array $sleeping, string $key = self::KEY): array
    {
        if (! $sleeping) {
            return [null, null];
        }
        $lines = [];
        $row = ActionRow::new();
        foreach (array_slice($sleeping, 0, 5) as $land) {
            $name = self::escape($land['land']);
            if ($land['cold']) {
                $lines[] = "$name is shut down. It starts again when someone travels there in game.";
                continue;
            }
            $lines[] = "$name is asleep. Wake it to see your boards there.";
            if (CustomId::validValue('w-'.$land['region'])) {
                $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act($key, 'w-'.$land['region']))->setLabel(Reply::clip('Wake '.$land['land'], 80)));
            }
        }

        return [Reply::clip("-# ".implode("\n-# ", $lines), 600), $row->getComponents() ? $row : null];
    }

    public static function orderLine(array $order): string
    {
        $pay = $order['coin'] === 'credit' ? "{$order['pay']} credit" : "{$order['pay']} {$order['coin']}";

        return "**#{$order['id']}** {$order['remaining']} × ".self::goods($order['item'])." · $pay each".($order['urgent'] ? ' · **urgent**' : '');
    }

    public static function goods(string $item): string
    {
        return self::GOODS[$item] ?? self::escape(ucfirst(str_replace('_', ' ', $item)));
    }

    /** Game text in Markdown: no formatting, links or mentions. */
    public static function escape(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $text) ?? '';

        return str_replace('@', "@\u{200B}", preg_replace('/([\\\\*_~`|>#\[\]()<:-])/', '\\\\$1', $text) ?? '');
    }
}
