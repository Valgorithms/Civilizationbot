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

namespace Civ13\Mesh;

use React\EventLoop\LoopInterface;
use React\Promise\PromiseInterface;
use React\Socket\ConnectorInterface;

use function React\Promise\resolve;

/**
 * Opt-in lifecycle adapter routing panel snapshots and region lifecycle actions
 * through a local Rigmesh node (`bsm.panel.snapshot` / `bsm.panel.action`).
 *
 * Enforces an explicit verb allowlist and strict `region_id` validation, never
 * executes shell commands, and emits an explicit offline fallback signal when
 * Rigmesh is unconfigured or unreachable rather than silently invoking legacy
 * host scripts.
 */
final class MeshLifecycleBridge
{
    public const WORKLOAD_SNAPSHOT = 'bsm.panel.snapshot';
    public const WORKLOAD_ACTION = 'bsm.panel.action';
    public const SNAPSHOT_SCHEMA = 'bsm.panel.snapshot.v1';
    public const ACTION_SCHEMA = 'bsm.panel.action.v1';

    public const ACTIONS = ['status', 'start', 'stop', 'restart', 'wake'];
    private const MUTATION_ACTIONS = ['start', 'stop', 'restart', 'wake'];

    public function __construct(
        private readonly ?RigmeshIpcClient $client,
        private readonly ?string $defaultRegion = null,
    ) {
        if ($defaultRegion !== null) {
            self::assertValidRegionId($defaultRegion);
        }
    }

    /**
     * Build a bridge from `<stateDir>/ipc.json`. When absent, returns an inert
     * bridge that reports `mesh_unconfigured` fallback signals without errors.
     */
    public static function fromStateDir(
        string $stateDir,
        ?string $defaultRegion = null,
        ?LoopInterface $loop = null,
        ?ConnectorInterface $connector = null,
        float $timeoutSeconds = RigmeshIpcClient::DEFAULT_TIMEOUT_SECONDS,
    ): self {
        return new self(
            RigmeshIpcClient::fromStateDir($stateDir, $loop, $connector, $timeoutSeconds),
            $defaultRegion,
        );
    }

    public function isConfigured(): bool
    {
        return $this->client !== null;
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function panelSnapshot(?string $regionId = null): PromiseInterface
    {
        $region = $regionId ?? $this->defaultRegion;
        if ($region !== null) {
            self::assertValidRegionId($region);
        }
        if ($this->client === null) {
            return resolve(self::offlineFallback(self::WORKLOAD_SNAPSHOT, 'status', $region, 'mesh_unconfigured'));
        }

        $body = ['schema' => self::SNAPSHOT_SCHEMA];
        if ($region !== null) {
            $body['region_id'] = $region;
        }
        $payload = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $this->client->run(self::WORKLOAD_SNAPSHOT, $payload)->then(
            static function (array $reply) use ($region): array {
                $data = self::decodeReplyPayload($reply);
                if (! ($data['ok'] ?? true)) {
                    return [
                        'ok' => false,
                        'available' => true,
                        'fallback' => false,
                        'op' => self::WORKLOAD_SNAPSHOT,
                        'action' => 'status',
                        'region_id' => $region,
                        'reason' => 'remote_refused',
                        'error' => self::boundedError($data['error'] ?? $data['refused'] ?? 'refused'),
                    ];
                }

                return [
                    'ok' => true,
                    'available' => true,
                    'fallback' => false,
                    'op' => self::WORKLOAD_SNAPSHOT,
                    'action' => 'status',
                    'region_id' => $region,
                    'snapshot' => $data,
                ];
            },
            static function (\Throwable $e) use ($region): array {
                if ($e->getCode() === RigmeshIpcClient::ERROR_OFFLINE) {
                    return self::offlineFallback(self::WORKLOAD_SNAPSHOT, 'status', $region, 'mesh_offline');
                }
                throw $e;
            },
        );
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function status(?string $regionId = null): PromiseInterface
    {
        $region = $this->requireRegionId($regionId);

        return $this->panelSnapshot($region);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function start(?string $regionId = null): PromiseInterface
    {
        return $this->action('start', $regionId);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function stop(?string $regionId = null): PromiseInterface
    {
        return $this->action('stop', $regionId);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function restart(?string $regionId = null): PromiseInterface
    {
        return $this->action('restart', $regionId);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function wake(?string $regionId = null): PromiseInterface
    {
        return $this->action('wake', $regionId);
    }

    /**
     * Dispatch an allowlisted lifecycle verb through `bsm.panel.snapshot` (for `status`)
     * or `bsm.panel.action` (for `start`, `stop`, `restart`, `wake`).
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function action(string $verb, ?string $regionId = null): PromiseInterface
    {
        if (! in_array($verb, self::ACTIONS, true)) {
            throw new \InvalidArgumentException('Unsupported mesh lifecycle action: '.$verb);
        }
        if ($verb === 'status') {
            return $this->status($regionId);
        }

        $region = $this->requireRegionId($regionId);
        if (! in_array($verb, self::MUTATION_ACTIONS, true)) {
            throw new \InvalidArgumentException('Unsupported mesh lifecycle mutation action.');
        }
        if ($this->client === null) {
            return resolve(self::offlineFallback(self::WORKLOAD_ACTION, $verb, $region, 'mesh_unconfigured'));
        }

        $payload = json_encode([
            'schema' => self::ACTION_SCHEMA,
            'action' => $verb,
            'region_id' => $region,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $this->client->run(self::WORKLOAD_ACTION, $payload)->then(
            static function (array $reply) use ($verb, $region): array {
                $data = self::decodeReplyPayload($reply);
                // Truthiness check accepts JSON true/false and BYOND 1/0.
                if (! ($data['ok'] ?? false)) {
                    return [
                        'ok' => false,
                        'available' => true,
                        'fallback' => false,
                        'op' => self::WORKLOAD_ACTION,
                        'action' => $verb,
                        'region_id' => $region,
                        'reason' => 'remote_refused',
                        'error' => self::boundedError($data['error'] ?? $data['refused'] ?? 'refused'),
                    ];
                }

                // Preserve accepted vs ready distinction without fabricating readiness.
                $result = [
                    'ok' => true,
                    'available' => true,
                    'fallback' => false,
                    'op' => self::WORKLOAD_ACTION,
                    'action' => $verb,
                    'region_id' => $region,
                    'accepted' => (bool) ($data['accepted'] ?? false),
                    'ready' => (bool) ($data['ready'] ?? false),
                ];
                if (isset($data['operation']) && is_string($data['operation'])) {
                    $result['operation'] = $data['operation'];
                }
                if (isset($data['state']) && is_string($data['state'])) {
                    $result['state'] = $data['state'];
                }

                return $result;
            },
            static function (\Throwable $e) use ($verb, $region): array {
                if ($e->getCode() === RigmeshIpcClient::ERROR_OFFLINE) {
                    return self::offlineFallback(self::WORKLOAD_ACTION, $verb, $region, 'mesh_offline');
                }
                throw $e;
            },
        );
    }

    public static function assertValidRegionId(string $regionId): void
    {
        if (preg_match('/^[a-z0-9_-]{1,32}$/D', $regionId) !== 1) {
            throw new \InvalidArgumentException('Invalid region_id: must match [a-z0-9_-]{1,32}.');
        }
    }

    private function requireRegionId(?string $regionId): string
    {
        $region = $regionId ?? $this->defaultRegion;
        if ($region === null) {
            throw new \InvalidArgumentException('Explicit region_id is required.');
        }
        self::assertValidRegionId($region);

        return $region;
    }

    /**
     * @param  array{header: array<string, mixed>, payload: string} $reply
     * @return array<string, mixed>
     */
    private static function decodeReplyPayload(array $reply): array
    {
        $raw = $reply['payload'];
        if ($raw === '') {
            throw new \RuntimeException('Rigmesh lifecycle reply payload is empty.', RigmeshIpcClient::ERROR_PROTOCOL);
        }
        try {
            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Rigmesh lifecycle reply payload is not valid JSON.', RigmeshIpcClient::ERROR_PROTOCOL, $e);
        }
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new \RuntimeException('Rigmesh lifecycle reply payload must be a JSON object.', RigmeshIpcClient::ERROR_PROTOCOL);
        }

        return $decoded;
    }

    /**
     * @return array{ok: false, available: false, fallback: true, op: string, action: string, region_id: ?string, reason: string}
     */
    private static function offlineFallback(string $op, string $action, ?string $region, string $reason): array
    {
        return [
            'ok' => false,
            'available' => false,
            'fallback' => true,
            'op' => $op,
            'action' => $action,
            'region_id' => $region,
            'reason' => $reason,
        ];
    }

    private static function boundedError(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return 'refused';
        }
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? 'refused';

        return substr(trim($clean), 0, 200);
    }
}
