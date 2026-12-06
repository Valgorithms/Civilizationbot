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

namespace Civ13\World;

use React\Promise\PromiseInterface;

use function React\Promise\all;

/**
 * The faction work boards a Discord user can see, gathered from every land
 * that is awake (Civ13 `orders_list`). Each land answers for its own
 * characters, so a board shows once per character that belongs to it.
 */
final class WorkBoards
{
    public const MAX_ORDERS = 8;

    public function __construct(private AgentBridge $bridge)
    {
    }

    public function bridge(): AgentBridge
    {
        return $this->bridge;
    }

    /**
     * @return PromiseInterface<array{boards: list<array>, unreachable: list<string>, meta: ?array}>
     */
    public function load(string $discordId): PromiseInterface
    {
        return $this->bridge->regions()->then(function (array $regions) use ($discordId) {
            $calls = [];
            foreach ($regions as $id => $region) {
                $calls[$id] = $this->bridge->call($region['port'], 'orders_list', ['discord' => $discordId])
                    ->then(fn ($result) => ['ok' => true, 'result' => $result], fn (\Throwable $e) => ['ok' => false, 'error' => $e]);
            }

            return all($calls)->then(fn (array $replies) => self::collect($regions, $replies));
        });
    }

    /**
     * Pure: turns each land's `orders_list` reply into board rows.
     *
     * @param array<string, array{name: string, port: int}> $regions
     * @param array<string, array{ok: bool, result?: mixed, error?: \Throwable}> $replies
     */
    public static function collect(array $regions, array $replies): array
    {
        $boards = [];
        $unreachable = [];
        $meta = null;
        foreach ($replies as $id => $reply) {
            if (! isset($regions[$id])) {
                continue;
            }
            if (! $reply['ok'] || ! is_array($reply['result'] ?? null)) {
                $unreachable[] = $regions[$id]['name'];
                continue;
            }
            $result = $reply['result'];
            if ($meta === null && is_array($result['commodities'] ?? null)) {
                $meta = ['commodities' => $result['commodities'], 'currencies' => is_array($result['currencies'] ?? null) ? $result['currencies'] : [], 'limits' => is_array($result['limits'] ?? null) ? $result['limits'] : []];
            }
            foreach (is_array($result['characters'] ?? null) ? $result['characters'] : [] as $row) {
                if (! is_array($row) || ! is_int($row['slot'] ?? null) || $row['slot'] < 1 || $row['slot'] > 4 || ($row['board'] ?? false) !== true || ! is_string($row['faction'] ?? null)) {
                    continue;
                }
                $orders = [];
                foreach (is_array($row['orders'] ?? null) ? $row['orders'] : [] as $order) {
                    if (is_array($order) && is_int($order['id'] ?? null) && $order['id'] > 0 && is_string($order['item'] ?? null) && is_int($order['remaining'] ?? null) && is_int($order['pay'] ?? null) && is_string($order['coin'] ?? null)) {
                        $orders[] = ['id' => $order['id'], 'item' => $order['item'], 'remaining' => $order['remaining'], 'pay' => $order['pay'], 'coin' => $order['coin'], 'urgent' => ! empty($order['urgent'])];
                    }
                    if (count($orders) >= self::MAX_ORDERS) {
                        break;
                    }
                }
                $boards[] = [
                    'region' => $id,
                    'land' => $regions[$id]['name'],
                    'port' => $regions[$id]['port'],
                    'slot' => $row['slot'],
                    'name' => is_string($row['name'] ?? null) ? $row['name'] : "Character {$row['slot']}",
                    'faction' => $row['faction'],
                    'officer' => ($row['officer'] ?? false) === true,
                    'treasury' => ($row['treasury'] ?? null) === 'ready',
                    'orders' => $orders,
                ];
            }
        }

        return ['boards' => $boards, 'unreachable' => $unreachable, 'meta' => $meta];
    }

    /** The select value for one order: `<slot>-<order>-<region>`. */
    public static function orderValue(array $board, int $order): ?string
    {
        $value = $board['slot'].'-'.$order.'-'.$board['region'];

        return self::parseOrderValue($value) === ['slot' => $board['slot'], 'order' => $order, 'region' => $board['region']] ? $value : null;
    }

    /** @return ?array{slot: int, order: int, region: string} */
    public static function parseOrderValue(string $value): ?array
    {
        if (preg_match('/^([1-4])-([1-9][0-9]{0,8})-([a-z0-9_-]{1,24})$/D', $value, $m) !== 1) {
            return null;
        }

        return ['slot' => (int) $m[1], 'order' => (int) $m[2], 'region' => $m[3]];
    }
}
