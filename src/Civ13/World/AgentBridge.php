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
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use React\Socket\ConnectorInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * The bot's `discordbot` agent on each region's loopback world/Topic
 * (Civ13 docs/agent-control.md, "Discord bridge"). The launcher's shard group
 * writes the agent line into every region and the token into
 * `<root>/discordbot-token.txt`; ports come from the host status file. Only
 * the `discord_bridge` actions are sent, only to 127.0.0.1, and the token is
 * never logged or shown. Everything is non-blocking.
 */
final class AgentBridge
{
    public const AGENT = 'discordbot';
    public const TOKEN_FILE = 'discordbot-token.txt';
    public const PS13_ACTIONS = ['fortress_summary', 'fortress_orders_list', 'fortress_orders_post', 'fortress_orders_cancel'];
    public const PS13_KINDS = ['PS13_LOBBY', 'PS13_FORT'];
    public const ACTIONS = ['orders_list', 'orders_post', 'orders_cancel', 'mail_list', 'mail_send', 'plans_list', 'plans_answer', 'ai_slots', 'ai_request', 'ai_result', 'discord_view', 'fortress_summary', 'fortress_orders_list', 'fortress_orders_post', 'fortress_orders_cancel'];
    public const TIMEOUT_SECONDS = 5.0;
    public const MAX_REPLY_BYTES = 65540;

    private ?string $token = null;
    private \Closure $root;

    /** @param callable(): PromiseInterface<?string> $root The shard group's root folder. */
    public function __construct(private LoopInterface $loop, private ConnectorInterface $connector, callable $root, private float $timeout = self::TIMEOUT_SECONDS)
    {
        $this->root = \Closure::fromCallable($root);
    }

    public function loop(): LoopInterface
    {
        return $this->loop;
    }

    public static function create(LoopInterface $loop, callable $root): self
    {
        return new self($loop, new Connector(['tcp' => true, 'tls' => false, 'unix' => false, 'dns' => false, 'timeout' => self::TIMEOUT_SECONDS], $loop), $root);
    }

    /**
     * The regions that are awake now, by id, with their name and loopback port.
     *
     * @return PromiseInterface<array<string, array{name: string, port: int}>>
     */
    public function regions(): PromiseInterface
    {
        return $this->snapshot()->then(fn ($snapshot) => $snapshot === null ? [] : self::awake($snapshot, time()));
    }

    /**
     * The host status snapshot as written by the host service, or null.
     *
     * @return PromiseInterface<mixed>
     */
    public function snapshot(): PromiseInterface
    {
        return ($this->root)()->then(fn (?string $root) => $root ? FileReader::json(rtrim($root, '/\\').'/'.WorldStatus::FILE, 8388608) : null);
    }

    /**
     * Lands that sleep now, by id: `cold` ones were shut down to disk and are
     * never started from Discord; the rest are suspended in memory.
     *
     * @return array<string, array{name: string, port: int, cold: bool}>
     */
    public static function sleeping(mixed $snapshot, int $now): array
    {
        $world = WorldStatus::parse($snapshot, $now);
        if (! $world || ! $world['fresh']) {
            return [];
        }
        $found = [];
        foreach ($world['regions'] as $id => $region) {
            $entry = $snapshot['status']['regions'][$id] ?? [];
            $state = $entry['state'] ?? null;
            $port = $entry['port'] ?? null;
            if (in_array($state, ['asleep', 'cold'], true) && empty($entry['keep_down']) && is_int($port) && $port > 0 && $port < 65536) {
                $found[$id] = ['name' => $region['name'], 'port' => $port, 'cold' => $state === 'cold'];
            }
        }

        return $found;
    }

    /**
     * Asks the host's doorman how the world on $port is now.
     *
     * @return PromiseInterface<array{state: string, cold: bool}>
     */
    public function hostState(string $regionId, int $port): PromiseInterface
    {
        return $this->doorman($regionId, 'host_status=1')->then(function (array $reply) use ($port) {
            foreach (is_array($reply['instances'] ?? null) ? $reply['instances'] : [] as $instance) {
                if (is_array($instance) && ($instance['port'] ?? null) === $port && is_string($instance['state'] ?? null)) {
                    return ['state' => $instance['state'], 'cold' => (bool) ($instance['cold'] ?? false)];
                }
            }

            throw new AgentBridgeError('not_found', "The host doesn't know that land.");
        });
    }

    /**
     * Asks the doorman to wake the world on $port. Callers check first that it
     * is suspended, not cold: the doorman would also start a cold one.
     *
     * @return PromiseInterface<array> The doorman's reply.
     */
    public function wake(string $regionId, int $port): PromiseInterface
    {
        return $this->doorman($regionId, 'wake=1&port='.$port)->then(function (array $reply) {
            if (! ($reply['ok'] ?? false)) {
                throw new AgentBridgeError('refused', match ($reply['error'] ?? null) {
                    'low memory' => "The host doesn't have the memory to wake that land right now.",
                    'byond signed out' => "The host can't wake lands right now.",
                    default => "The host wouldn't wake that land.",
                });
            }

            return $reply;
        });
    }

    /** One doorman request; its address comes from the region's own settings and must be loopback. */
    private function doorman(string $regionId, string $query): PromiseInterface
    {
        if (! WorldStatus::validId($regionId)) {
            return reject(new \InvalidArgumentException('Unknown land'));
        }

        return ($this->root)()
            ->then(fn (?string $root) => $root ? FileReader::json(rtrim($root, '/\\').'/'.$regionId.'/config/shard_region.json', 1048576) : null)
            ->then(function ($settings) use ($query) {
                $port = self::doormanPort($settings);
                if ($port === null) {
                    throw new AgentBridgeError('unconfigured', "The bot can't reach the host's doorman.");
                }

                return $this->topic($port, $query);
            })
            ->then(function (?string $reply) {
                $decoded = is_string($reply) ? json_decode($reply, true) : null;
                if (! is_array($decoded)) {
                    throw new AgentBridgeError('no_reply', "The host didn't answer.");
                }

                return $decoded;
            });
    }

    /** The doorman's loopback port from a region's shard_region.json, or null. */
    public static function doormanPort(mixed $settings): ?int
    {
        $address = is_array($settings) ? ($settings['doorman'] ?? null) : null;
        if (! is_string($address) || ! preg_match('/^127\.0\.0\.1:(\d{1,5})$/D', $address, $m) || (int) $m[1] < 1 || (int) $m[1] > 65535) {
            return null;
        }

        return (int) $m[1];
    }

    /**
     * Awake regions with a usable port from a decoded status snapshot.
     *
     * @return array<string, array{name: string, port: int}>
     */
    public static function awake(mixed $snapshot, int $now): array
    {
        $world = WorldStatus::parse($snapshot, $now);
        if (! $world) {
            return [];
        }
        $found = [];
        foreach ($world['regions'] as $id => $region) {
            $port = $snapshot['status']['regions'][$id]['port'] ?? null;
            if ($region['state'] === 'Online' && is_int($port) && $port > 0 && $port < 65536) {
                $found[$id] = ['name' => $region['name'], 'port' => $port];
            }
        }

        return $found;
    }

    /**
     * Awake PS13 Fortress Mode worlds (lobby and fortress slots), by id.
     *
     * @return PromiseInterface<array<string, array{name: string, port: int, kind: string, fortress_id: ?string, players: ?int}>>
     */
    public function fortressRegions(): PromiseInterface
    {
        return $this->snapshot()->then(fn ($snapshot) => $snapshot === null ? [] : self::fortresses($snapshot, time()));
    }

    /**
     * Awake PS13 Fortress Mode worlds (lobby and fortress slots) from a decoded host status snapshot.
     *
     * @return array<string, array{name: string, port: int, kind: string, fortress_id: ?string, players: ?int}>
     */
    public static function fortresses(mixed $snapshot, int $now): array
    {
        $status = is_array($snapshot) ? ($snapshot['status'] ?? null) : null;
        $sampled = is_array($snapshot) ? ($snapshot['sampled_at'] ?? null) : null;
        if (! is_array($snapshot) || ($snapshot['schema'] ?? null) !== 1 || ! is_int($sampled) || ! is_array($status) || ! is_array($status['regions'] ?? null)) {
            return [];
        }
        if ($sampled > $now + 60 || $now - $sampled > WorldStatus::MAX_AGE) {
            return [];
        }
        $found = [];
        foreach ($status['regions'] as $id => $entry) {
            if (! is_string($id) || ! WorldStatus::validId($id) || ! is_array($entry)) {
                continue;
            }
            $kind = is_string($entry['kind'] ?? null) ? strtoupper($entry['kind']) : '';
            if (! in_array($kind, self::PS13_KINDS, true)) {
                continue;
            }
            if (($entry['state'] ?? null) !== 'awake' || ! empty($entry['keep_down'])) {
                continue;
            }
            $port = $entry['port'] ?? null;
            if (! is_int($port) || $port < 1 || $port > 65535) {
                continue;
            }
            $name = is_string($entry['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', html_entity_decode($entry['name'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '') : '';
            if ($name === '' || mb_strlen($name) > 64) {
                $name = ucfirst($id);
            }
            $view = is_array($entry['region_view'] ?? null) && ! isset($entry['region_view']['error']) ? $entry['region_view'] : [];
            $fortressId = $entry['fortress_id'] ?? ($view['fortress_id'] ?? null);
            $fortressId = is_string($fortressId) && preg_match('/^[0-9a-f]{8}$/D', $fortressId) === 1 ? $fortressId : null;
            $players = $view['players'] ?? null;
            $found[$id] = [
                'name' => $name,
                'port' => $port,
                'kind' => $kind,
                'fortress_id' => $fortressId,
                'players' => is_int($players) && $players >= 0 && $players <= 10000 ? $players : null,
            ];
        }

        return $found;
    }

    /**
     * Runs one discord_bridge action on the region at $port.
     *
     * @return PromiseInterface<mixed> The action's result; rejects with an {@see AgentBridgeError}.
     */
    public function call(int $port, string $action, array $args, bool $swift = false): PromiseInterface
    {
        if (! in_array($action, self::ACTIONS, true) || $port < 1 || $port > 65535) {
            return reject(new \InvalidArgumentException('Unsupported bridge request'));
        }

        return $this->token()->then(function (?string $token) use ($port, $action, $args, $swift) {
            if ($token === null) {
                throw new AgentBridgeError('unconfigured', "The bot can't reach the game yet.");
            }
            $params = [
                'agent_control' => '1',
                'agent' => self::AGENT,
                'token' => $token,
                'action' => $action,
                'args' => json_encode($args === [] ? new \stdClass() : $args, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            ];
            if ($swift || in_array($action, self::PS13_ACTIONS, true)) {
                $params['swift'] = '1';
            }
            $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

            return $this->topic($port, $query)->then(function (?string $reply) {
                $decoded = is_string($reply) ? json_decode($reply, true) : null;
                if (! is_array($decoded)) {
                    throw new AgentBridgeError('no_reply', "That land didn't answer.");
                }
                if (! ($decoded['ok'] ?? false)) {
                    if (($decoded['error'] ?? null) === 'unauthorized') {
                        $this->token = null; // the launcher may have made a new one
                    }
                    throw new AgentBridgeError(is_string($decoded['error'] ?? null) ? $decoded['error'] : 'failed', is_string($decoded['detail'] ?? null) ? $decoded['detail'] : '');
                }

                return $decoded['result'] ?? null;
            });
        });
    }

    /** @return PromiseInterface<?string> */
    private function token(): PromiseInterface
    {
        if ($this->token !== null) {
            return resolve($this->token);
        }

        return ($this->root)()->then(fn (?string $root) => $root ? FileReader::read(rtrim($root, '/\\').'/'.self::TOKEN_FILE, 1024) : null)
            ->then(function (?string $text) {
                $text = $text === null ? '' : trim($text);
                $this->token = preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $text) === 1 ? $text : null;

                return $this->token;
            });
    }

    /** One BYOND world/Topic round trip to 127.0.0.1:$port; resolves to the reply text or null. */
    private function topic(int $port, string $query): PromiseInterface
    {
        $data = '?'.$query;
        if (strlen($data) + 6 > 0xFFFF) {
            return reject(new AgentBridgeError('too_large', 'That request is too large.'));
        }
        $packet = "\x00\x83".pack('n', strlen($data) + 6).str_repeat("\x00", 5).$data."\x00";
        $settled = false;
        $connection = null;
        $connecting = null;
        $timer = null;
        $deferred = new Deferred();
        $finish = function (?string $reply, ?\Throwable $error = null) use ($deferred, &$settled, &$connection, &$connecting, &$timer): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
            }
            if ($connection !== null) {
                $connection->close();
            } elseif ($connecting !== null) {
                $connecting->cancel();
            }
            $error === null ? $deferred->resolve($reply) : $deferred->reject($error);
        };
        $timer = $this->loop->addTimer($this->timeout, static fn () => $finish(null, new AgentBridgeError('timeout', "That land didn't answer in time.")));
        try {
            $connecting = $this->connector->connect('tcp://127.0.0.1:'.$port);
            $connecting->then(function (ConnectionInterface $stream) use (&$connection, &$settled, $finish, $packet): void {
                if ($settled) {
                    $stream->close();

                    return;
                }
                $connection = $stream;
                $buffer = '';
                $stream->on('data', static function ($chunk) use (&$buffer, $finish): void {
                    $buffer .= $chunk;
                    if (strlen($buffer) > self::MAX_REPLY_BYTES) {
                        $finish(null, new AgentBridgeError('too_large', 'That reply was too large.'));

                        return;
                    }
                    try {
                        $reply = self::decode($buffer);
                        if ($reply !== false) {
                            $finish($reply);
                        }
                    } catch (\Throwable $error) {
                        $finish(null, $error);
                    }
                });
                $stream->on('error', static fn (\Throwable $error) => $finish(null, new AgentBridgeError('offline', "That land isn't reachable right now.")));
                $stream->on('close', static fn () => $finish(null, new AgentBridgeError('no_reply', "That land didn't answer.")));
                $stream->write($packet);
            }, static fn () => $finish(null, new AgentBridgeError('offline', "That land isn't reachable right now.")));
        } catch (\Throwable) {
            $finish(null, new AgentBridgeError('offline', "That land isn't reachable right now."));
        }

        return $deferred->promise();
    }

    /**
     * Decodes a complete world/Topic reply packet: the reply text, null for an
     * empty or numeric reply, or false while more bytes are needed.
     */
    public static function decode(string $buffer): string|null|false
    {
        if (strlen($buffer) < 4) {
            return false;
        }
        if (substr($buffer, 0, 2) !== "\x00\x83") {
            throw new AgentBridgeError('no_reply', "That land didn't answer.");
        }
        $length = unpack('n', substr($buffer, 2, 2))[1];
        if (strlen($buffer) < 4 + $length) {
            return false;
        }
        $body = substr($buffer, 4, $length);
        if ($body === '' || $body[0] !== "\x06") {
            return null;
        }
        $text = substr($body, 1);
        $end = strpos($text, "\x00");

        return $end === false ? $text : substr($text, 0, $end);
    }
}
