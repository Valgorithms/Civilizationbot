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
 * `/civ orders post`: posts a funded order on the caller's faction board as
 * their officer character. The game re-checks everything and moves the coins
 * from the strongbox into the board's escrow, exactly as the board does.
 */
final class WorkOrderPost extends BaseAction
{
    public const KEY = 'orders.post';

    public function __construct(private WorkBoards $boards)
    {
    }

    public function path(): array
    {
        return ['orders', 'post'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Post a work order';
    }

    public function description(): string
    {
        return "Officers: post a funded order on your faction's work board";
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function params(): array
    {
        return [
            Param::choice('good', 'What the order asks for', array_flip(WorkOrders::GOODS)),
            Param::integer('quantity', 'How many, 1 to 100'),
            Param::integer('pay', 'Pay per unit, 1 to 50'),
            Param::choice('payment', 'Coins from the strongbox, or credit', ['Copper coins' => 'copper', 'Silver coins' => 'silver', 'Gold coins' => 'gold', 'Credit (tally sticks)' => 'credit']),
            Param::choice('priority', 'Urgent orders are listed first', ['Normal' => 'normal', 'Urgent' => 'urgent'], false),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if ($refusal = WorkOrders::privateOnly($invocation)) {
            return resolve($refusal);
        }
        $good = $invocation->arg('good');
        $quantity = $invocation->arg('quantity');
        $pay = $invocation->arg('pay');
        $payment = $invocation->arg('payment');
        if (! is_string($good) || ! isset(WorkOrders::GOODS[$good]) || ! is_int($quantity) || $quantity < 1 || $quantity > 100 || ! is_int($pay) || $pay < 1 || $pay > 50 || ! is_string($payment) || ! isset(WorkOrders::PAYMENTS[$payment])) {
            return resolve(Reply::error('Choose a good, a quantity from 1 to 100, pay from 1 to 50 and a payment.'));
        }
        $urgent = $invocation->arg('priority') === 'urgent';
        $prefix = CustomId::activePrefix();

        return $this->boards->load($invocation->userId)->then(function (array $found) use ($invocation, $good, $quantity, $pay, $payment, $urgent, $prefix) {
            if ($incomplete = WorkOrders::incomplete($found)) {
                return $incomplete;
            }
            $officerOf = array_values(array_filter($found['boards'], fn (array $board) => $board['officer']));
            if (! $officerOf) {
                return Reply::error("None of your characters in a land that's awake is the leader or treasurer of a faction with a work board.");
            }
            $places = array_unique(array_map(fn (array $board) => $board['region'].'|'.$board['faction'], $officerOf));
            if (count($places) > 1) {
                return Reply::error(Reply::clip('You are an officer on more than one board ('.implode(', ', array_map(fn (array $b) => WorkOrders::escape($b['faction']).' in '.WorkOrders::escape($b['land']), $officerOf)).'). Post this one at the board in game for now.', 1000));
            }
            $board = $officerOf[0];

            return $this->boards->bridge()->call($board['port'], 'orders_post', [
                'discord' => $invocation->userId, 'slot' => $board['slot'], 'commodity' => $good,
                'quantity' => $quantity, 'denomination' => $payment, 'pay' => $pay, 'urgent' => $urgent,
            ])->then(
                fn ($result) => $this->boards->load($invocation->userId)->then(fn (array $fresh) => CustomId::withPrefix($prefix, static fn () => WorkOrders::card($fresh, '✅ Posted'.(is_int($result['id'] ?? null) ? " order #{$result['id']}" : ' the order').": $quantity × ".WorkOrders::goods($good)." at $pay $payment each on the ".WorkOrders::escape($board['faction']).' board.'))),
                fn (\Throwable $e) => WorkOrders::failure($e, 'order')
            );
        });
    }
}
