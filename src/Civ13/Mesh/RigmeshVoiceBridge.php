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
 * Opt-in bridge forwarding authoritative voice rosters, hearing matrices,
 * session grants, and immediate revocations to a local Rigmesh node's
 * ProximityVoiceRouter over RM01 IPC (`voice_router_*` ops).
 *
 * Fails cleanly back to Discord lobbies / text chat when Rigmesh is absent
 * or offline. Never logs session tokens, keys, or audio content.
 */
final class RigmeshVoiceBridge
{
    public const OP_ROSTER = 'voice_router_roster';
    public const OP_GRANT = 'voice_router_grant';
    public const OP_REVOKE = 'voice_router_revoke';
    public const OP_STATUS = 'voice_router_status';

    public const TRANSPORT_RIGMESH = 'rigmesh';
    public const TRANSPORT_HYBRID = 'hybrid';

    private readonly string $transportMode;

    public function __construct(
        private readonly ?RigmeshIpcClient $client,
        private readonly ?string $publicVoiceUrl = null,
        string $transportMode = self::TRANSPORT_RIGMESH,
    ) {
        if ($transportMode !== self::TRANSPORT_RIGMESH && $transportMode !== self::TRANSPORT_HYBRID) {
            throw new \InvalidArgumentException('Unsupported Rigmesh voice transport mode: '.$transportMode);
        }
        if ($publicVoiceUrl !== null && $publicVoiceUrl !== '' && strlen($publicVoiceUrl) > 256) {
            throw new \InvalidArgumentException('Rigmesh voice URL exceeds 256 bytes.');
        }
        $this->transportMode = $transportMode;
    }

    public static function fromStateDir(
        string $stateDir,
        ?string $publicVoiceUrl = null,
        string $transportMode = self::TRANSPORT_RIGMESH,
        ?LoopInterface $loop = null,
        ?ConnectorInterface $connector = null,
        float $timeoutSeconds = RigmeshIpcClient::DEFAULT_TIMEOUT_SECONDS,
    ): self {
        return new self(
            RigmeshIpcClient::fromStateDir($stateDir, $loop, $connector, $timeoutSeconds),
            $publicVoiceUrl,
            $transportMode,
        );
    }

    public function isConfigured(): bool
    {
        return $this->client !== null;
    }

    public function voiceUrl(): ?string
    {
        return ($this->publicVoiceUrl !== null && $this->publicVoiceUrl !== '') ? $this->publicVoiceUrl : null;
    }

    public function transportMode(): string
    {
        return $this->transportMode;
    }

    /**
     * @param list<array{ckey: string, user_id: string, team?: string}> $members
     * @param list<array{s: string, l: string, g: int, m?: int, c?: string}> $matrix
     * @return PromiseInterface<array<string, mixed>>
     */
    public function syncRoster(string $world, array $members, array $matrix, int $gen): PromiseInterface
    {
        return $this->dispatch(self::OP_ROSTER, [
            'world' => $world,
            'gen' => $gen,
            'members' => array_values($members),
            'matrix' => array_values($matrix),
        ]);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function grantSession(
        string $world,
        string $ckey,
        string $userId,
        string $sessionToken,
        int $ttlSeconds = 300,
    ): PromiseInterface {
        return $this->dispatch(self::OP_GRANT, [
            'world' => $world,
            'ckey' => $ckey,
            'user_id' => $userId,
            'session_token' => $sessionToken,
            'ttl_seconds' => max(1, min(86_400, $ttlSeconds)),
        ]);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function revokeMember(string $world, string $userId): PromiseInterface
    {
        return $this->dispatch(self::OP_REVOKE, [
            'world' => $world,
            'user_id' => $userId,
        ]);
    }

    /**
     * @return PromiseInterface<array<string, mixed>>
     */
    public function status(): PromiseInterface
    {
        return $this->dispatch(self::OP_STATUS, []);
    }

    /**
     * @param array<string, mixed> $params
     * @return PromiseInterface<array<string, mixed>>
     */
    private function dispatch(string $op, array $params): PromiseInterface
    {
        if ($this->client === null) {
            return resolve([
                'ok' => false,
                'available' => false,
                'fallback' => true,
                'op' => $op,
                'reason' => 'mesh_unconfigured',
            ]);
        }

        return $this->client->request($op, $params)->then(
            static function (array $reply) use ($op): array {
                $header = $reply['header'] ?? $reply;
                if (! is_array($header)) {
                    return [
                        'ok' => false,
                        'available' => true,
                        'fallback' => true,
                        'op' => $op,
                        'reason' => 'invalid_reply',
                    ];
                }

                return $header;
            },
            static function (\Throwable $e) use ($op): array {
                if ($e->getCode() === RigmeshIpcClient::ERROR_OFFLINE) {
                    return [
                        'ok' => false,
                        'available' => false,
                        'fallback' => true,
                        'op' => $op,
                        'reason' => 'mesh_offline',
                    ];
                }

                return [
                    'ok' => false,
                    'available' => false,
                    'fallback' => true,
                    'op' => $op,
                    'reason' => 'mesh_error',
                ];
            },
        );
    }
}
