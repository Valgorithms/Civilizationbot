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
use Civ13\World\WorkBoards;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ orders cancel <order>`, or the Cancel select on the board card:
 * cancels an open order and returns its unused coins to the strongbox.
 */
final class WorkOrderCancel extends BaseAction
{
    public const KEY = 'orders.cancel';

    public function __construct(private WorkBoards $boards)
    {
    }

    public function path(): array
    {
        return ['orders', 'cancel'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Cancel a work order';
    }

    public function description(): string
    {
        return 'Officers: cancel an open order and refund its coins to the strongbox';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function params(): array
    {
        return [Param::integer('order', 'The order number, as shown on the board')];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if ($refusal = WorkOrders::privateOnly($invocation)) {
            return resolve($refusal);
        }
        $value = $invocation->arg('value');
        $picked = is_string($value) ? WorkBoards::parseOrderValue($value) : null;
        $order = $picked['order'] ?? $invocation->arg('order');
        if (! is_int($order) || $order < 1) {
            return resolve(Reply::error('Give the order number shown on the board.'));
        }

        $prefix = CustomId::activePrefix();

        return $this->boards->load($invocation->userId)->then(function (array $found) use ($invocation, $picked, $order, $prefix) {
            if ($picked === null && ($incomplete = WorkOrders::incomplete($found))) {
                return $incomplete;
            }
            $matches = array_values(array_filter($found['boards'], fn (array $board) => $board['officer']
                && ($picked === null || ($board['region'] === $picked['region'] && $board['slot'] === $picked['slot']))
                && in_array($order, array_column($board['orders'], 'id'), true)));
            if (! $matches) {
                return Reply::error("Order #$order isn't open on a board where one of your characters is an officer.");
            }
            // Two of the player's officers on one board are the same board.
            $byBoard = [];
            foreach ($matches as $board) {
                $byBoard[$board['region'].'|'.$board['faction']] ??= $board;
            }
            $matches = array_values($byBoard);
            if (count($matches) > 1) {
                return Reply::error("More than one of your boards has an order #$order. Use the Cancel menu on `/civ orders view`.");
            }
            $board = $matches[0];

            return $this->boards->bridge()->call($board['port'], 'orders_cancel', ['discord' => $invocation->userId, 'slot' => $board['slot'], 'order' => $order])->then(
                fn () => $this->boards->load($invocation->userId)->then(fn (array $fresh) => CustomId::withPrefix($prefix, static fn () => WorkOrders::card($fresh, "✅ Cancelled order #$order. Its unused coins went back to the strongbox."))),
                fn (\Throwable $e) => WorkOrders::failure($e, 'cancellation')
            );
        });
    }
}
