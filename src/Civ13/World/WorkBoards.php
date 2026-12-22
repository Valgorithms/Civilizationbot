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

use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\all;
use function React\Promise\resolve;

/**
 * The faction work boards a Discord user can see, gathered from every land
 * that is awake (Civ13 `orders_list`). Each land answers for its own
 * characters, so a board shows once per character that belongs to it.
 */
final class WorkBoards
{
    public const MAX_ORDERS = 8;

    /** Seconds a woken land has to answer before the card says it is still waking. */
    public const WAKE_WAIT = 45.0;
    public const WAKE_POLL = 2.0;

    /** Seconds a woken land counts as awake while the status snapshot catches up. */
    public const WOKEN_GRACE = 120;

    private ?\Closure $characters;
    /** @var array<string, array{name: string, port: int, until: int}> */
    private array $woken = [];

    /**
     * @param null|callable(string): (array|PromiseInterface) $characters The caller's character sheets
     *        (their `region`), to offer waking a suspended land where one of them is.
     */
    public function __construct(private AgentBridge $bridge, ?callable $characters = null, private float $wakeWait = self::WAKE_WAIT, private float $wakePoll = self::WAKE_POLL)
    {
        $this->characters = $characters === null ? null : \Closure::fromCallable($characters);
    }

    public function bridge(): AgentBridge
    {
        return $this->bridge;
    }

    /**
     * @return PromiseInterface<array{boards: list<array>, unreachable: list<string>, meta: ?array}>
     */
    public function load(string $discordId, array $woken = []): PromiseInterface
    {
        return $this->ask('orders_list', $discordId, $woken, [self::class, 'collect']);
    }

    /**
     * What waits for the caller's approval on their factions' boards (Civ13 `plans_list`).
     *
     * @return PromiseInterface<array{boards: list<array>, unreachable: list<string>, unsupported: list<string>, sleeping: list<array>}>
     */
    public function requests(string $discordId, array $woken = []): PromiseInterface
    {
        return $this->ask('plans_list', $discordId, $woken, [self::class, 'collectRequests']);
    }

    /** Asks every awake land the same thing and collects the answers, with the caller's sleeping lands. */
    private function ask(string $action, string $discordId, array $woken, callable $collect): PromiseInterface
    {
        return $this->bridge->snapshot()->then(function ($snapshot) use ($action, $discordId, $woken, $collect) {
            $now = time();
            // A land just woken counts as awake before the next status snapshot says so.
            foreach ($this->woken as $id => $land) {
                if ($land['until'] < $now) {
                    unset($this->woken[$id]);
                } elseif (! isset($woken[$id])) {
                    $woken[$id] = ['name' => $land['name'], 'port' => $land['port']];
                }
            }
            $regions = ($snapshot === null ? [] : AgentBridge::awake($snapshot, $now)) + $woken;
            $calls = [];
            foreach ($regions as $id => $region) {
                $calls[$id] = $this->bridge->call($region['port'], $action, ['discord' => $discordId])
                    ->then(fn ($result) => ['ok' => true, 'result' => $result], fn (\Throwable $e) => ['ok' => false, 'error' => $e]);
            }
            $sleeping = array_diff_key($snapshot === null ? [] : AgentBridge::sleeping($snapshot, $now), $regions);

            return all([all($calls), $this->homes($discordId, $sleeping)])
                ->then(fn (array $both) => $collect($regions, $both[0]) + ['sleeping' => $both[1]]);
        });
    }

    /**
     * The sleeping lands where the caller has a character, from their sheets.
     *
     * @param  array<string, array{name: string, port: int, cold: bool}> $sleeping
     * @return PromiseInterface<list<array{region: string, land: string, cold: bool}>>
     */
    private function homes(string $discordId, array $sleeping): PromiseInterface
    {
        if ($this->characters === null || ! $sleeping) {
            return resolve([]);
        }
        try {
            $found = resolve(($this->characters)($discordId));
        } catch (\Throwable) {
            return resolve([]);
        }

        return $found->then(fn ($found) => self::homesFrom(is_array($found['slots'] ?? null) ? $found['slots'] : [], $sleeping), fn () => []);
    }

    /** Pure: sleeping lands named in the caller's character sheets. */
    public static function homesFrom(array $slots, array $sleeping): array
    {
        $out = [];
        foreach ($slots as $slot) {
            $region = is_array($slot['summary'] ?? null) ? ($slot['summary']['region'] ?? null) : null;
            if (is_string($region) && isset($sleeping[$region]) && ! isset($out[$region])) {
                $out[$region] = ['region' => $region, 'land' => $sleeping[$region]['name'], 'cold' => $sleeping[$region]['cold']];
            }
        }

        return array_values($out);
    }

    /**
     * Wakes a suspended land where the caller has a character, then waits for it
     * to answer. Never starts a land shut down to disk.
     *
     * @return PromiseInterface<array{land: string, awake: bool, region: array<string, array{name: string, port: int}>}> Rejects with InvalidArgumentException carrying a message for the user.
     */
    public function wake(string $discordId, string $regionId): PromiseInterface
    {
        return $this->bridge->snapshot()->then(function ($snapshot) use ($discordId, $regionId) {
            $sleeping = $snapshot === null ? [] : AgentBridge::sleeping($snapshot, time());
            $awake = $snapshot === null ? [] : AgentBridge::awake($snapshot, time());
            if (isset($awake[$regionId])) {
                return ['land' => $awake[$regionId]['name'], 'awake' => true, 'region' => [$regionId => $awake[$regionId]]];
            }
            if (! isset($sleeping[$regionId])) {
                throw new \InvalidArgumentException("That land isn't asleep, so it can't be woken from here.");
            }
            $land = $sleeping[$regionId];

            return $this->homes($discordId, [$regionId => $land])->then(function (array $homes) use ($regionId, $land) {
                if (! $homes) {
                    throw new \InvalidArgumentException("None of your characters is in {$land['name']}.");
                }

                return $this->bridge->hostState($regionId, $land['port']);
            })->then(function (array $state) use ($regionId, $land) {
                $region = [$regionId => ['name' => $land['name'], 'port' => $land['port']]];
                if ($state['state'] === 'awake') {
                    $this->woken[$regionId] = ['name' => $land['name'], 'port' => $land['port'], 'until' => time() + self::WOKEN_GRACE];

                    return ['land' => $land['name'], 'awake' => true, 'region' => $region];
                }
                if ($state['cold'] || ! in_array($state['state'], ['asleep', 'waking'], true)) {
                    throw new \InvalidArgumentException("{$land['name']} is shut down, not just asleep. It starts again when someone travels there in game.");
                }

                return ($state['state'] === 'waking' ? resolve(null) : $this->bridge->wake($regionId, $land['port']))
                    ->then(fn () => $this->awaitAwake($regionId, $land['port']))
                    ->then(function (bool $awake) use ($land, $region, $regionId) {
                        if ($awake) {
                            $this->woken[$regionId] = ['name' => $land['name'], 'port' => $land['port'], 'until' => time() + self::WOKEN_GRACE];
                        }

                        return ['land' => $land['name'], 'awake' => $awake, 'region' => $awake ? $region : []];
                    });
            });
        });
    }

    /** @return PromiseInterface<bool> Whether the land is awake before the wait runs out. */
    private function awaitAwake(string $regionId, int $port): PromiseInterface
    {
        $deferred = new Deferred();
        $loop = $this->bridge->loop();
        $deadline = microtime(true) + $this->wakeWait;
        $poll = function () use (&$poll, $deferred, $loop, $deadline, $regionId, $port): void {
            $this->bridge->hostState($regionId, $port)->then(
                fn (array $state) => $state['state'] === 'awake',
                fn () => false
            )->then(function (bool $awake) use (&$poll, $deferred, $loop, $deadline): void {
                if ($awake || microtime(true) + $this->wakePoll > $deadline) {
                    $deferred->resolve($awake);

                    return;
                }
                $loop->addTimer($this->wakePoll, $poll);
            });
        };
        $loop->addTimer($this->wakePoll, $poll);

        return $deferred->promise();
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

    /**
     * Pure: turns each land's `plans_list` reply into one row per board where the
     * caller may approve. Two of their characters on one board are one row.
     *
     * @param array<string, array{name: string, port: int}> $regions
     */
    public static function collectRequests(array $regions, array $replies): array
    {
        $boards = [];
        $unreachable = [];
        $unsupported = [];
        foreach ($replies as $id => $reply) {
            if (! isset($regions[$id])) {
                continue;
            }
            if (! $reply['ok'] && ($reply['error'] ?? null) instanceof AgentBridgeError && in_array($reply['error']->code_name, Mail::UNSUPPORTED, true)) {
                $unsupported[] = $regions[$id]['name']; // the land answered but has no requests for Discord yet
                continue;
            }
            if (! $reply['ok'] || ! is_array($reply['result'] ?? null)) {
                $unreachable[] = $regions[$id]['name'];
                continue;
            }
            foreach (is_array($reply['result']['characters'] ?? null) ? $reply['result']['characters'] : [] as $row) {
                if (! is_array($row) || ! is_int($row['slot'] ?? null) || $row['slot'] < 1 || $row['slot'] > 4 || empty($row['officer']) || ! is_string($row['faction'] ?? null)) {
                    continue;
                }
                $requests = [];
                foreach (is_array($row['requests'] ?? null) ? $row['requests'] : [] as $request) {
                    if (is_array($request) && is_string($request['id'] ?? null) && self::validTicket($request['id']) && is_string($request['name'] ?? null)) {
                        $requests[] = [
                            'id' => $request['id'],
                            'name' => mb_substr($request['name'], 0, 80),
                            'what' => is_string($request['what'] ?? null) ? mb_substr($request['what'], 0, 40) : '',
                            'wanted' => is_int($request['wanted'] ?? null) ? $request['wanted'] : 1,
                            'text' => is_string($request['text'] ?? null) ? mb_substr($request['text'], 0, 400) : '',
                        ];
                    }
                }
                $boards["$id|{$row['faction']}"] ??= [
                    'region' => $id,
                    'land' => $regions[$id]['name'],
                    'port' => $regions[$id]['port'],
                    'slot' => $row['slot'],
                    'faction' => $row['faction'],
                    'requests' => $requests,
                    'more' => is_int($row['more'] ?? null) && $row['more'] > 0 ? $row['more'] : 0,
                ];
            }
        }

        return ['boards' => array_values($boards), 'unreachable' => $unreachable, 'unsupported' => $unsupported];
    }

    /** A request's short name from the game: eight hex digits. */
    public static function validTicket(string $ticket): bool
    {
        return preg_match('/^[0-9a-f]{8}$/D', $ticket) === 1;
    }

    /** A button's value for one answer: `<a|d><slot><ticket><region>`, or null when it can't be one. */
    public static function answerValue(string $answer, int $slot, string $ticket, string $region): ?string
    {
        $value = ($answer === 'approve' ? 'a' : 'd').$slot.$ticket.$region;

        return \Civ13\Command\CustomId::validValue($value) && self::parseAnswerValue($value) === ['answer' => $answer, 'slot' => $slot, 'ticket' => $ticket, 'region' => $region] ? $value : null;
    }

    /** @return ?array{answer: string, slot: int, ticket: string, region: string} */
    public static function parseAnswerValue(string $value): ?array
    {
        if (preg_match('/^([ad])([1-4])([0-9a-f]{8})([a-z0-9_-]{1,24})$/D', $value, $m) !== 1) {
            return null;
        }

        return ['answer' => $m[1] === 'a' ? 'approve' : 'decline', 'slot' => (int) $m[2], 'ticket' => $m[3], 'region' => $m[4]];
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
