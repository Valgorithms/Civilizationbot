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

use Civ13\Async\FileReader;
use Civ13\Civ13;
use Civ13\FortressDirectory;
use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Socket\Connector;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Pocket Stronghold 13 Fortress Mode Discord Play service.
 *
 * Uses {@see AgentBridge} with `swift=1` to talk to awake PS13 worlds
 * (`PS13_LOBBY` and `PS13_FORT` entries in `launcher-host-status.json`),
 * {@see FortressDirectory} when a fortress is parked or offline, and the
 * launcher's loopback picture renderer (`launcher-render.json`, shared with
 * {@see ViewPictures}) for 15x15 fortress snapshots.
 */
final class FortressPlay
{
    public const CENTERS = ['dwarf', 'embark'];
    public const DEFAULT_RADIUS = 7;
    public const MAX_RADIUS = 7;
    public const ORDER_KINDS = ['craft', 'mine', 'build', 'brew', 'smelt', 'farm', 'haul', 'defend', 'other'];

    private \Closure $root;
    private \Closure $lobbyDir;
    private \Closure $post;
    private ?\Closure $linkedCkey;
    private PromiseInterface $queue;

    /**
     * @param callable(): PromiseInterface<?string>                                                            $root       The PS13 fortress group root folder.
     * @param callable(): ?string                                                                              $lobbyDir   The lobby world directory for FortressDirectory reads.
     * @param callable(int, string, string): PromiseInterface<array{status: int, type: string, body: string}>  $post       Posts a view dump to the launcher picture renderer.
     * @param null|callable(string): ?string                                                                   $linkedCkey Returns the verified BYOND ckey for a Discord user ID, or null.
     */
    public function __construct(
        private AgentBridge $bridge,
        callable $root,
        callable $lobbyDir,
        callable $post,
        ?callable $linkedCkey = null,
    ) {
        $this->root = \Closure::fromCallable($root);
        $this->lobbyDir = \Closure::fromCallable($lobbyDir);
        $this->post = \Closure::fromCallable($post);
        $this->linkedCkey = $linkedCkey === null ? null : \Closure::fromCallable($linkedCkey);
        $this->queue = resolve(null);
    }

    public static function create(LoopInterface $loop, AgentBridge $bridge, callable $root, callable $lobbyDir, ?callable $linkedCkey = null): self
    {
        $browser = (new Browser(new Connector(['tcp' => true, 'tls' => false, 'unix' => false, 'dns' => false, 'timeout' => 5.0], $loop), $loop))
            ->withTimeout(ViewPictures::RENDER_SECONDS)
            ->withFollowRedirects(false)
            ->withRejectErrorResponse(false)
            ->withResponseBuffer(ViewPictures::MAX_PNG_BYTES);

        return new self(
            $bridge,
            $root,
            $lobbyDir,
            fn (int $port, string $token, string $body): PromiseInterface => $browser->post(
                "http://127.0.0.1:$port/render",
                ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json'],
                $body
            )->then(fn ($response) => [
                'status' => $response->getStatusCode(),
                'type' => $response->getHeaderLine('Content-Type'),
                'body' => (string) $response->getBody(),
            ]),
            $linkedCkey
        );
    }

    public function bridge(): AgentBridge
    {
        return $this->bridge;
    }

    /** Verified, canonicalized BYOND ckey for a Discord user ID, or null if unlinked. */
    public function ckeyFor(string $discordId): ?string
    {
        if ($this->linkedCkey === null) {
            return null;
        }
        $raw = ($this->linkedCkey)($discordId);
        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }
        $ckey = Civ13::sanitizeInput($raw);

        return self::validCkey($ckey) ? $ckey : null;
    }

    public static function validCkey(string $ckey): bool
    {
        return preg_match('/^[a-z0-9]{1,32}$/D', $ckey) === 1;
    }

    /**
     * Reads the lobby's fortress store, or null when unavailable.
     *
     * @return array{fortresses: list<array{id: string, name: string, owner: string, state: string, public: bool, members: int, created: ?string, queue_number: int}>, max_running: ?int, allow_private: ?bool}|null
     */
    public function directory(): ?array
    {
        $dir = ($this->lobbyDir)();
        if (! is_string($dir) || $dir === '') {
            return null;
        }

        return FortressDirectory::read($dir);
    }

    /**
     * Returns both the FortressDirectory listing and any awake PS13 worlds keyed by region id.
     *
     * @return PromiseInterface<array{directory: ?array, awake: array<string, array{name: string, port: int, kind: string, fortress_id: ?string, players: ?int}>}>
     */
    public function listing(): PromiseInterface
    {
        $directory = $this->directory();

        return $this->bridge->fortressRegions()->then(
            fn (array $awake) => ['directory' => $directory, 'awake' => $awake],
            fn () => ['directory' => $directory, 'awake' => []]
        );
    }

    /**
     * Resolves a single awake PS13 target world (by region id, fortress id, or name).
     *
     * @return PromiseInterface<array{id: string, name: string, port: int, kind: string, fortress_id: ?string, players: ?int}>
     */
    public function resolveTarget(?string $wanted = null, bool $fortOnly = false): PromiseInterface
    {
        $wanted = $wanted !== null ? trim($wanted) : '';

        return $this->bridge->fortressRegions()->then(function (array $regions) use ($wanted, $fortOnly) {
            $candidates = $fortOnly
                ? array_filter($regions, static fn (array $r): bool => $r['kind'] === 'PS13_FORT')
                : $regions;
            if ($candidates === []) {
                throw new AgentBridgeError('offline', $fortOnly
                    ? 'No fortress is running right now.'
                    : 'No Fortress Mode world is awake right now.');
            }
            if ($wanted !== '') {
                $needle = mb_strtolower($wanted);
                foreach ($candidates as $id => $entry) {
                    if (mb_strtolower($id) === $needle
                        || ($entry['fortress_id'] !== null && mb_strtolower($entry['fortress_id']) === $needle)
                        || mb_strtolower($entry['name']) === $needle) {
                        return ['id' => $id] + $entry;
                    }
                }
                throw new AgentBridgeError('not_found', 'No running fortress matched that name or ID.');
            }
            $forts = [];
            $lobbies = [];
            foreach ($candidates as $id => $entry) {
                if ($entry['kind'] === 'PS13_FORT') {
                    $forts[$id] = $entry;
                } else {
                    $lobbies[$id] = $entry;
                }
            }
            ksort($forts);
            ksort($lobbies);
            $picked = $forts !== [] ? $forts : $lobbies;
            $firstId = array_key_first($picked);

            return ['id' => $firstId] + $picked[$firstId];
        });
    }

    /**
     * Live `fortress_summary` from an awake PS13 fortress slot, falling back to
     * {@see FortressDirectory} when the fortress is parked, queued, loading, or offline.
     *
     * @return PromiseInterface<array{source: 'live'|'directory', target: ?array, summary: array}>
     */
    public function summary(?string $wanted = null): PromiseInterface
    {
        $wanted = $wanted !== null ? trim($wanted) : '';
        $fallback = function (?\Throwable $err) use ($wanted): array {
            $dir = $this->directory();
            if ($dir !== null && $dir['fortresses'] !== []) {
                $found = self::findInDirectory($dir['fortresses'], $wanted);
                if ($found !== null) {
                    return [
                        'source' => 'directory',
                        'target' => null,
                        'summary' => $found + ['max_running' => $dir['max_running']],
                    ];
                }
            }
            if ($err instanceof AgentBridgeError && $err->code_name === 'not_found') {
                throw $err;
            }
            if ($wanted !== '') {
                throw new AgentBridgeError('not_found', 'No fortress matched that name or ID.');
            }

            throw new AgentBridgeError('offline', 'No fortress is running or listed in the lobby yet.');
        };

        return $this->resolveTarget($wanted !== '' ? $wanted : null, true)->then(
            fn (array $target) => $this->bridge->call($target['port'], 'fortress_summary', [], true)->then(
                function ($result) use ($target) {
                    if (! is_array($result)) {
                        throw new AgentBridgeError('no_reply', 'That fortress did not send a valid summary.');
                    }

                    return ['source' => 'live', 'target' => $target, 'summary' => self::normalizeSummary($result, $target)];
                },
                $fallback
            ),
            $fallback
        );
    }

    /**
     * Lists work orders for an awake PS13 fortress slot (`fortress_orders_list`).
     *
     * @return PromiseInterface<array{target: array, orders: list<array>}>
     */
    public function ordersList(string $ckey, ?string $wanted = null): PromiseInterface
    {
        if (! self::validCkey($ckey)) {
            return reject(new \InvalidArgumentException('A valid BYOND key is required.'));
        }

        return $this->resolveTarget($wanted, true)->then(
            fn (array $target) => $this->bridge->call($target['port'], 'fortress_orders_list', ['ckey' => $ckey], true)->then(
                function ($result) use ($target) {
                    $raw = is_array($result) && is_array($result['orders'] ?? null) ? $result['orders'] : [];
                    $orders = [];
                    foreach ($raw as $row) {
                        if (is_array($row)) {
                            $orders[] = self::normalizeOrder($row);
                        }
                    }

                    return ['target' => $target, 'orders' => $orders];
                }
            )
        );
    }

    /**
     * Posts a work order to an awake PS13 fortress slot (`fortress_orders_post`).
     *
     * @return PromiseInterface<array{target: array, id: int|string|null, order: ?array}>
     */
    public function ordersPost(string $ckey, string $title, string $kind = 'other', bool $repeat = false, string $condition = '', ?string $wanted = null): PromiseInterface
    {
        $title = trim($title);
        $kind = strtolower(trim($kind));
        $condition = trim($condition);
        if (! self::validCkey($ckey)) {
            return reject(new \InvalidArgumentException('A valid BYOND key is required.'));
        }
        if ($title === '' || mb_strlen($title) > 120) {
            return reject(new \InvalidArgumentException('Order title must be between 1 and 120 characters.'));
        }
        if ($kind === '') {
            $kind = 'other';
        }
        if (! preg_match('/^[a-z0-9_-]{1,40}$/D', $kind)) {
            return reject(new \InvalidArgumentException('Order kind must use letters, numbers, dashes, or underscores.'));
        }
        if (mb_strlen($condition) > 200) {
            return reject(new \InvalidArgumentException('Order condition must be 200 characters or fewer.'));
        }

        return $this->resolveTarget($wanted, true)->then(
            fn (array $target) => $this->bridge->call($target['port'], 'fortress_orders_post', [
                'ckey' => $ckey,
                'title' => $title,
                'kind' => $kind,
                'repeat' => $repeat,
                'condition' => $condition,
            ], true)->then(function ($result) use ($target) {
                $id = is_array($result) && (is_int($result['id'] ?? null) || is_string($result['id'] ?? null)) ? $result['id'] : null;
                $order = is_array($result) && is_array($result['order'] ?? null) ? self::normalizeOrder($result['order']) : null;

                return ['target' => $target, 'id' => $id, 'order' => $order];
            })
        );
    }

    /**
     * Cancels a work order on an awake PS13 fortress slot (`fortress_orders_cancel`).
     *
     * @return PromiseInterface<array{target: array, cancelled: bool, id: int|string}>
     */
    public function ordersCancel(string $ckey, int|string $id, ?string $wanted = null): PromiseInterface
    {
        if (! self::validCkey($ckey)) {
            return reject(new \InvalidArgumentException('A valid BYOND key is required.'));
        }
        if (is_string($id)) {
            $id = trim($id);
            if (preg_match('/^\d{1,12}$/D', $id) === 1) {
                $id = (int) $id;
            } elseif (preg_match('/^[A-Za-z0-9_-]{1,32}$/D', $id) !== 1) {
                return reject(new \InvalidArgumentException('Invalid order ID.'));
            }
        } elseif ($id < 1) {
            return reject(new \InvalidArgumentException('Invalid order ID.'));
        }

        return $this->resolveTarget($wanted, true)->then(
            fn (array $target) => $this->bridge->call($target['port'], 'fortress_orders_cancel', [
                'ckey' => $ckey,
                'id' => $id,
            ], true)->then(function ($result) use ($target, $id) {
                $cancelled = is_array($result) && (bool) ($result['cancelled'] ?? false);
                $outId = is_array($result) && (is_int($result['id'] ?? null) || is_string($result['id'] ?? null)) ? $result['id'] : $id;

                return ['target' => $target, 'cancelled' => $cancelled, 'id' => $outId];
            })
        );
    }

    /**
     * Renders a 15x15 snapshot around the player's dwarf or embark point from an
     * awake PS13 fortress slot via `discord_view` (`swift=1`) and `launcher-render.json`.
     *
     * @return PromiseInterface<array{name: string, png: string, target: array}>
     */
    public function look(string $ckey, string $center = 'dwarf', int $radius = self::DEFAULT_RADIUS, ?string $wanted = null): PromiseInterface
    {
        $center = strtolower(trim($center));
        if (! self::validCkey($ckey)) {
            return reject(new \InvalidArgumentException('A valid BYOND key is required.'));
        }
        if (! in_array($center, self::CENTERS, true)) {
            return reject(new \InvalidArgumentException('Center must be `dwarf` or `embark`.'));
        }
        if ($radius < 1 || $radius > self::MAX_RADIUS) {
            return reject(new \InvalidArgumentException('Radius must be between 1 and '.self::MAX_RADIUS.'.'));
        }
        $wanted = $wanted !== null ? trim($wanted) : '';
        $args = ['ckey' => $ckey, 'center' => $center, 'radius' => $radius];

        $run = fn () => $this->bridge->fortressRegions()->then(function (array $regions) use ($wanted, $args) {
            $forts = [];
            foreach ($regions as $id => $entry) {
                if ($entry['kind'] === 'PS13_FORT') {
                    $forts[$id] = ['id' => $id] + $entry;
                }
            }
            if ($wanted !== '') {
                $needle = mb_strtolower($wanted);
                $matched = [];
                foreach ($forts as $id => $entry) {
                    if (mb_strtolower($id) === $needle
                        || ($entry['fortress_id'] !== null && mb_strtolower($entry['fortress_id']) === $needle)
                        || mb_strtolower($entry['name']) === $needle) {
                        $matched[$id] = $entry;
                    }
                }
                if ($matched === []) {
                    throw new AgentBridgeError('not_found', 'No running fortress matched that name or ID.');
                }
                $forts = $matched;
            }
            ksort($forts);

            return $this->firstFort(array_values($forts), $args, null);
        })->then(fn (array $found) => $this->draw($found['name'], $found['dump'], $found['target']));

        $next = $this->queue->then($run, $run);
        $this->queue = $next->then(fn () => null, fn () => null);

        return $next;
    }

    /** @param list<array{id: string, name: string, port: int, kind: string, fortress_id: ?string, players: ?int}> $targets */
    private function firstFort(array $targets, array $args, ?\Throwable $last): PromiseInterface
    {
        $target = array_shift($targets);
        if ($target === null) {
            if ($last instanceof AgentBridgeError && $last->code_name === 'absent') {
                return reject(new AgentBridgeError('absent', 'Your dwarf is not in a running fortress right now. Try `center: embark` or join from the lobby.'));
            }

            return reject($last ?? new AgentBridgeError('offline', 'No fortress is running right now.'));
        }

        return $this->bridge->call($target['port'], 'discord_view', $args, true)->then(
            function ($first) use ($target, $args) {
                $part = ViewPictures::part($first, 1, null);
                $name = is_string($first['name'] ?? null) && $first['name'] !== '' ? $first['name'] : $target['name'];

                return $this->rest($target['port'], $args['ckey'], $part, [$part['text']])
                    ->then(fn (string $dump) => ['name' => $name, 'dump' => $dump, 'target' => $target]);
            },
            fn (\Throwable $e) => $e instanceof AgentBridgeError && in_array($e->code_name, ViewPictures::FINAL, true)
                ? reject($e)
                : $this->firstFort($targets, $args, $e)
        );
    }

    /** @param list<string> $texts */
    private function rest(int $port, string $ckey, array $first, array $texts): PromiseInterface
    {
        $at = count($texts) + 1;
        if ($at > $first['parts']) {
            return resolve(implode('', $texts));
        }

        return $this->bridge->call($port, 'discord_view', ['ckey' => $ckey, 'part' => $at, 'view' => $first['view']], true)->then(
            function ($reply) use ($port, $ckey, $first, $texts, $at) {
                $texts[] = ViewPictures::part($reply, $at, $first)['text'];

                return $this->rest($port, $ckey, $first, $texts);
            }
        );
    }

    private function draw(string $name, string $dump, array $target): PromiseInterface
    {
        return ($this->root)()
            ->then(fn (?string $root) => $root ? FileReader::json(rtrim($root, '/\\').'/'.ViewPictures::ANNOUNCE_FILE, 4096) : null)
            ->then(null, fn () => null)
            ->then(function ($announce) use ($name, $dump, $target) {
                if (! is_array($found = ViewPictures::service($announce))) {
                    throw new AgentBridgeError('no_picture', "The host's picture service isn't running, so the fortress view can't be drawn right now.");
                }

                return ($this->post)($found['port'], $found['token'], $dump)->then(
                    fn (array $answer) => ['name' => $name, 'png' => ViewPictures::png($answer), 'target' => $target],
                    fn (\Throwable $e) => throw $e instanceof AgentBridgeError ? $e : new AgentBridgeError('no_picture', "The host's picture service didn't answer. Try again in a moment.")
                );
            });
    }

    /**
     * @param  list<array> $fortresses
     * @return array|null
     */
    private static function findInDirectory(array $fortresses, string $wanted): ?array
    {
        if ($wanted === '') {
            return $fortresses[0] ?? null;
        }
        $needle = mb_strtolower($wanted);
        foreach ($fortresses as $fort) {
            if (mb_strtolower((string) ($fort['id'] ?? '')) === $needle || mb_strtolower((string) ($fort['name'] ?? '')) === $needle) {
                return $fort;
            }
        }

        return null;
    }

    private static function normalizeSummary(array $raw, array $target): array
    {
        $str = static fn (mixed $v, string $fallback = ''): string => is_string($v) ? trim($v) : (is_int($v) || is_float($v) ? (string) $v : $fallback);
        $num = static fn (mixed $v): ?int => is_int($v) ? $v : (is_float($v) ? (int) $v : (is_string($v) && is_numeric($v) ? (int) $v : null));
        $chronicle = [];
        foreach (is_array($raw['chronicle_recent'] ?? null) ? array_slice($raw['chronicle_recent'], 0, 5) : [] as $entry) {
            if (is_string($entry) && trim($entry) !== '') {
                $chronicle[] = trim($entry);
            } elseif (is_array($entry) && is_string($entry['text'] ?? null) && trim($entry['text']) !== '') {
                $date = is_string($entry['date'] ?? null) && trim($entry['date']) !== '' ? trim($entry['date']).': ' : '';
                $chronicle[] = $date.trim($entry['text']);
            }
        }

        return [
            'name' => $str($raw['name'] ?? null, $target['name']),
            'id' => $str($raw['id'] ?? null, (string) ($target['fortress_id'] ?? $target['id'])),
            'title' => $str($raw['title'] ?? null),
            'season' => $str($raw['season'] ?? null),
            'year' => $num($raw['year'] ?? null),
            'population' => $num($raw['population'] ?? null),
            'players' => $num($raw['players'] ?? $target['players']),
            'wealth' => $num($raw['wealth'] ?? null),
            'stockpiles' => $raw['stockpiles'] ?? null,
            'squads' => $raw['squads'] ?? null,
            'threats' => $raw['threats'] ?? null,
            'chronicle_recent' => $chronicle,
        ];
    }

    private static function normalizeOrder(array $row): array
    {
        return [
            'id' => is_int($row['id'] ?? null) || is_string($row['id'] ?? null) ? $row['id'] : '?',
            'title' => is_string($row['title'] ?? null) ? trim($row['title']) : 'Untitled order',
            'kind' => is_string($row['kind'] ?? null) ? trim($row['kind']) : 'other',
            'status' => is_string($row['status'] ?? null) ? trim($row['status']) : 'open',
            'repeat' => (bool) ($row['repeat'] ?? false),
            'condition' => is_string($row['condition'] ?? null) ? trim($row['condition']) : '',
            'author' => is_string($row['author'] ?? null) ? trim($row['author']) : '',
            'assigned' => is_string($row['assigned'] ?? null) ? trim($row['assigned']) : '',
        ];
    }
}
