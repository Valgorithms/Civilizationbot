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

use function React\Promise\resolve;

/**
 * `/civ fortress orders`: view, post, or cancel PS13 fortress work orders via
 * AgentBridge (`fortress_orders_list`, `fortress_orders_post`,
 * `fortress_orders_cancel`). Requires a verified Discord-linked BYOND key.
 */
final class FortressOrders extends BaseAction
{
    public const KEY = 'fortress.orders';
    public const ACCENT = 0xc9a227;

    public function __construct(private FortressPlay $fortress)
    {
    }

    public function path(): array
    {
        return ['fortress', 'orders'];
    }

    public function category(): string
    {
        return 'Fortress';
    }

    public function label(): string
    {
        return 'Fortress orders';
    }

    public function description(): string
    {
        return 'View, post, or cancel work orders in the running fortress';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function params(): array
    {
        return [
            Param::choice('action', 'What to do with fortress orders', [
                'View orders' => 'list',
                'Post order' => 'post',
                'Cancel order' => 'cancel',
            ]),
            Param::string('title', 'Order title when posting', false, 120),
            Param::choice('kind', 'Order category when posting', [
                'Craft' => 'craft',
                'Mine' => 'mine',
                'Build' => 'build',
                'Brew' => 'brew',
                'Smelt' => 'smelt',
                'Farm' => 'farm',
                'Haul' => 'haul',
                'Defend' => 'defend',
                'Other' => 'other',
            ], false),
            Param::string('order_id', 'Order ID to cancel', false, 32),
            Param::string('condition', 'Condition (prefix with repeat: to repeat)', false, 200),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('Fortress orders are private. Use `/civ fortress orders`.'));
        }
        $ckey = $this->fortress->ckeyFor($invocation->userId);
        if ($ckey === null) {
            return resolve(Reply::error("Your Discord account isn't linked to a BYOND key yet. Join the game and click **Verify Discord**, or use `/civ verify`."));
        }

        $value = $invocation->arg('value');
        $action = is_string($value) && in_array($value, ['list'], true) ? $value : strtolower((string) ($invocation->arg('action') ?? 'list'));
        $prefix = CustomId::activePrefix();

        return match ($action) {
            'list' => $this->fortress->ordersList($ckey)->then(
                fn (array $data) => CustomId::withPrefix($prefix, static fn () => self::card($data)),
                fn (\Throwable $e) => self::failure($e, 'order list')
            ),
            'post' => $this->post($ckey, $invocation, $prefix),
            'cancel' => $this->cancel($ckey, $invocation, $prefix),
            default => resolve(Reply::error('Choose `list`, `post`, or `cancel`.')),
        };
    }

    private function post(string $ckey, Invocation $invocation, string $prefix): PromiseInterface
    {
        $title = trim((string) ($invocation->arg('title') ?? ''));
        if ($title === '') {
            return resolve(Reply::error('Provide a `title` for the new work order.'));
        }
        $kind = (string) ($invocation->arg('kind') ?? 'other');
        [$repeat, $condition] = self::parseCondition((string) ($invocation->arg('condition') ?? ''));

        return $this->fortress->ordersPost($ckey, $title, $kind, $repeat, $condition)->then(
            function (array $posted) use ($ckey, $title, $prefix) {
                $idText = $posted['id'] !== null ? " #{$posted['id']}" : '';
                $notice = "✅ Posted order$idText: ".WorkOrders::escape($title).'.';

                return $this->fortress->ordersList($ckey)->then(
                    fn (array $fresh) => CustomId::withPrefix($prefix, static fn () => self::card($fresh, $notice)),
                    fn () => CustomId::withPrefix($prefix, static fn () => self::noticeCard($notice, $posted['target']['name']))
                );
            },
            fn (\Throwable $e) => self::failure($e, 'order')
        );
    }

    private function cancel(string $ckey, Invocation $invocation, string $prefix): PromiseInterface
    {
        $orderId = trim((string) ($invocation->arg('order_id') ?? ''));
        if ($orderId === '') {
            return resolve(Reply::error('Provide the `order_id` to cancel.'));
        }

        return $this->fortress->ordersCancel($ckey, $orderId)->then(
            function (array $result) use ($ckey, $prefix) {
                if (! $result['cancelled']) {
                    return Reply::error("Order #{$result['id']} was not cancelled.");
                }
                $notice = "✅ Cancelled order #{$result['id']}.";

                return $this->fortress->ordersList($ckey)->then(
                    fn (array $fresh) => CustomId::withPrefix($prefix, static fn () => self::card($fresh, $notice)),
                    fn () => CustomId::withPrefix($prefix, static fn () => self::noticeCard($notice, $result['target']['name']))
                );
            },
            fn (\Throwable $e) => self::failure($e, 'cancellation')
        );
    }

    /** @return array{0: bool, 1: string} [repeat, condition] */
    public static function parseCondition(string $raw): array
    {
        $raw = trim($raw);
        if ($raw === '') {
            return [false, ''];
        }
        if (strcasecmp($raw, 'repeat') === 0) {
            return [true, ''];
        }
        if (preg_match('/^repeat\s*:\s*(.*)$/is', $raw, $m) === 1) {
            return [true, trim($m[1])];
        }

        return [false, $raw];
    }

    public static function card(array $data, ?string $notice = null): Reply
    {
        $fortName = WorkOrders::escape((string) ($data['target']['name'] ?? 'Fortress'));
        $orders = is_array($data['orders'] ?? null) ? $data['orders'] : [];
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## Fortress orders · $fortName"));
        if ($notice !== null) {
            $container->addComponent(TextDisplay::new(Reply::clip($notice, 400)));
        }
        $container->addComponent(Separator::new());
        if ($orders === []) {
            $container->addComponent(TextDisplay::new('No active work orders right now.'));
        } else {
            $lines = [];
            $budget = 3000;
            foreach ($orders as $index => $order) {
                $id = WorkOrders::escape((string) ($order['id'] ?? '?'));
                $title = WorkOrders::escape((string) ($order['title'] ?? 'Untitled'));
                $kind = WorkOrders::escape((string) ($order['kind'] ?? 'other'));
                $status = WorkOrders::escape((string) ($order['status'] ?? 'open'));
                $meta = [$kind, $status];
                if (! empty($order['repeat'])) {
                    $meta[] = 'repeat';
                }
                if (is_string($order['condition'] ?? null) && $order['condition'] !== '') {
                    $meta[] = 'if '.WorkOrders::escape($order['condition']);
                }
                if (is_string($order['assigned'] ?? null) && $order['assigned'] !== '') {
                    $meta[] = 'assigned: '.WorkOrders::escape($order['assigned']);
                } elseif (is_string($order['author'] ?? null) && $order['author'] !== '') {
                    $meta[] = 'by '.WorkOrders::escape($order['author']);
                }
                $line = "**#$id** $title\n-# ".implode(' · ', $meta);
                if (mb_strlen($line) + 1 > $budget) {
                    $lines[] = '-# …and '.(count($orders) - $index).' more.';
                    break;
                }
                $budget -= mb_strlen($line) + 1;
                $lines[] = $line;
            }
            $container->addComponent(TextDisplay::new(implode("\n", $lines)));
        }
        $container->addComponent(TextDisplay::new('-# Only you see this. Use `/civ fortress orders action:post` or `action:cancel` to change orders.'));

        return Reply::v2([
            $container,
            ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'list'))->setLabel('Refresh')),
        ]);
    }

    private static function noticeCard(string $notice, string $fortName): Reply
    {
        return Reply::v2([
            Container::new()->setAccentColor(self::ACCENT)
                ->addComponent(TextDisplay::new('## Fortress orders · '.WorkOrders::escape($fortName)))
                ->addComponent(TextDisplay::new(Reply::clip($notice, 400)))
                ->addComponent(TextDisplay::new('-# Only you see this.')),
            ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'list'))->setLabel('Refresh')),
        ]);
    }

    public static function failure(\Throwable $e, string $what): Reply
    {
        if ($e instanceof \InvalidArgumentException) {
            return Reply::error($e->getMessage());
        }
        if ($e instanceof AgentBridgeError && in_array($e->code_name, WorkOrders::REFUSALS, true)) {
            return Reply::error('The fortress refused: '.$e->getMessage());
        }
        if ($e instanceof AgentBridgeError && in_array($e->code_name, ['offline', 'unauthorized', 'forbidden'], true)) {
            return Reply::error($e->code_name === 'offline' ? $e->getMessage() : "That fortress isn't set up to take orders from Discord yet. Nothing was changed.");
        }

        return Reply::error("No answer came back from the fortress, so the $what may or may not have gone through. Refresh with `/civ fortress orders action:list` before trying again.");
    }
}
