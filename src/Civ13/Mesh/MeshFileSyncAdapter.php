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
 * Opt-in storage sync adapter pushing `admins.txt` (`front_door`),
 * `verified-access.json` (`front_door`), and confined `records/*` files via
 * `bsm.storage.sync` over {@see RigmeshIpcClient}.
 *
 * Enforces target allowlisting, symlink-free path confinement under an explicit
 * root directory for disk reads, bounded byte budgets, SHA-256 verification,
 * and never emits raw file contents or secrets in results or errors.
 */
final class MeshFileSyncAdapter
{
    public const WORKLOAD_SYNC = 'bsm.storage.sync';
    public const SYNC_SCHEMA = 'bsm.storage.sync.v1';

    public const TARGET_ADMINS = 'front_door/SQL/admins.txt';
    public const TARGET_VERIFIED_ACCESS = 'front_door/SQL/verified-access.json';
    public const RECORDS_PREFIX = 'records/';

    public const DEFAULT_MAX_BYTES = 4194304; // 4 MiB
    public const MAX_ALLOWED_BYTES = 12000000; // keeps base64 envelope under 16 MiB RM01 limit

    private readonly ?string $allowedRoot;

    public function __construct(
        private readonly ?RigmeshIpcClient $client,
        ?string $allowedRoot = null,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
        if ($maxBytes < 1 || $maxBytes > self::MAX_ALLOWED_BYTES) {
            throw new \InvalidArgumentException('Mesh sync maxBytes out of bounds.');
        }
        if ($allowedRoot !== null) {
            $this->allowedRoot = self::validateAllowedRoot($allowedRoot);
        } else {
            $this->allowedRoot = null;
        }
    }

    /**
     * Build an adapter from `<stateDir>/ipc.json`. Returns an inert adapter
     * reporting `mesh_unconfigured` fallback receipts when `ipc.json` is absent.
     */
    public static function fromStateDir(
        string $stateDir,
        ?string $allowedRoot = null,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
        ?LoopInterface $loop = null,
        ?ConnectorInterface $connector = null,
        float $timeoutSeconds = RigmeshIpcClient::DEFAULT_TIMEOUT_SECONDS,
    ): self {
        return new self(
            RigmeshIpcClient::fromStateDir($stateDir, $loop, $connector, $timeoutSeconds),
            $allowedRoot,
            $maxBytes,
        );
    }

    public function isConfigured(): bool
    {
        return $this->client !== null;
    }

    /**
     * Sync `admins.txt` to the `front_door` target.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function syncAdmins(string $content, ?callable $canCommit = null): PromiseInterface
    {
        if (str_contains($content, "\0")) {
            throw new \InvalidArgumentException('admins.txt content must not contain NUL bytes.');
        }

        return $this->syncBytes(self::TARGET_ADMINS, $content, $canCommit);
    }

    /**
     * Sync `verified-access.json` to the `front_door` target after validating JSON syntax.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function syncVerifiedAccess(string $jsonContent, ?callable $canCommit = null): PromiseInterface
    {
        try {
            $decoded = json_decode($jsonContent, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('verified-access.json content must be valid JSON.', 0, $e);
        }
        if (! is_array($decoded)) {
            throw new \InvalidArgumentException('verified-access.json content must decode to an object or array.');
        }

        return $this->syncBytes(self::TARGET_VERIFIED_ACCESS, $jsonContent, $canCommit);
    }

    /**
     * Sync a relative record path confined under `records/`.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function syncRecord(string $relativePath, string $content, ?callable $canCommit = null): PromiseInterface
    {
        if (str_starts_with($relativePath, '/') || str_starts_with($relativePath, '\\')) {
            throw new \InvalidArgumentException('Record path must be relative to records/.');
        }
        $target = self::RECORDS_PREFIX.$relativePath;
        self::assertValidTarget($target);

        return $this->syncBytes($target, $content, $canCommit);
    }

    /**
     * Read a confined regular local file (no symlinks, bounded size) and sync it to `$target`.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function syncFile(string $target, string $localPath, ?callable $canCommit = null): PromiseInterface
    {
        self::assertValidTarget($target);
        $bytes = $this->readConfinedFile($localPath);
        if ($target === self::TARGET_ADMINS && str_contains($bytes, "\0")) {
            throw new \InvalidArgumentException('admins.txt content must not contain NUL bytes.');
        }
        if ($target === self::TARGET_VERIFIED_ACCESS) {
            try {
                $decoded = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \InvalidArgumentException('verified-access.json file must contain valid JSON.', 0, $e);
            }
            if (! is_array($decoded)) {
                throw new \InvalidArgumentException('verified-access.json file must decode to an object or array.');
            }
        }

        return $this->syncBytes($target, $bytes, $canCommit);
    }

    /**
     * Send bounded bytes for an allowlisted target over `bsm.storage.sync`.
     * Never returns or logs raw file contents.
     *
     * @return PromiseInterface<array<string, mixed>>
     */
    public function syncBytes(string $target, string $bytes, ?callable $canCommit = null): PromiseInterface
    {
        self::assertValidTarget($target);
        $length = strlen($bytes);
        if ($length > $this->maxBytes) {
            throw new \InvalidArgumentException('Mesh sync payload exceeds configured byte budget.');
        }
        $sha256 = hash('sha256', $bytes);

        if ($canCommit !== null && ! self::guardAllows($canCommit)) {
            return resolve([
                'ok' => false,
                'available' => $this->client !== null,
                'fallback' => false,
                'state' => 'superseded',
                'target' => $target,
                'bytes' => $length,
                'sha256' => $sha256,
            ]);
        }
        if ($this->client === null) {
            return resolve([
                'ok' => false,
                'available' => false,
                'fallback' => true,
                'state' => 'offline',
                'reason' => 'mesh_unconfigured',
                'target' => $target,
                'bytes' => $length,
                'sha256' => $sha256,
            ]);
        }

        $scope = str_starts_with($target, 'front_door/') ? 'front_door' : 'records';
        $envelope = json_encode([
            'schema' => self::SYNC_SCHEMA,
            'target' => $target,
            'scope' => $scope,
            'bytes' => $length,
            'sha256' => $sha256,
            'content_base64' => base64_encode($bytes),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        if (strlen($envelope) > RigmeshIpcClient::DEFAULT_MAX_PAYLOAD_BYTES) {
            throw new \InvalidArgumentException('Encoded mesh sync envelope exceeds RM01 payload limit.');
        }

        return $this->client->run(self::WORKLOAD_SYNC, $envelope)->then(
            static function (array $reply) use ($target, $length, $sha256): array {
                $raw = $reply['payload'];
                if ($raw === '') {
                    throw new \RuntimeException('Rigmesh storage sync reply payload is empty.', RigmeshIpcClient::ERROR_PROTOCOL);
                }
                try {
                    $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new \RuntimeException('Rigmesh storage sync reply is not valid JSON.', RigmeshIpcClient::ERROR_PROTOCOL, $e);
                }
                if (! is_array($data) || array_is_list($data)) {
                    throw new \RuntimeException('Rigmesh storage sync reply must be a JSON object.', RigmeshIpcClient::ERROR_PROTOCOL);
                }
                if (! ($data['ok'] ?? false)) {
                    return [
                        'ok' => false,
                        'available' => true,
                        'fallback' => false,
                        'state' => 'blocked',
                        'reason' => self::boundedReason($data['error'] ?? $data['reason'] ?? 'sync_refused'),
                        'target' => $target,
                        'bytes' => $length,
                        'sha256' => $sha256,
                    ];
                }
                if (array_key_exists('sha256', $data) && (! is_string($data['sha256']) || ! hash_equals($sha256, strtolower($data['sha256'])))) {
                    throw new \RuntimeException('Rigmesh storage sync integrity digest mismatch.', RigmeshIpcClient::ERROR_PROTOCOL);
                }

                $state = is_string($data['state'] ?? null) && preg_match('/^[a-z0-9_-]{1,32}$/D', $data['state']) === 1
                    ? $data['state']
                    : 'synced';

                return [
                    'ok' => true,
                    'available' => true,
                    'fallback' => false,
                    'state' => $state,
                    'target' => $target,
                    'bytes' => $length,
                    'sha256' => $sha256,
                ];
            },
            static function (\Throwable $e) use ($target, $length, $sha256): array {
                if ($e->getCode() === RigmeshIpcClient::ERROR_OFFLINE) {
                    return [
                        'ok' => false,
                        'available' => false,
                        'fallback' => true,
                        'state' => 'offline',
                        'reason' => 'mesh_offline',
                        'target' => $target,
                        'bytes' => $length,
                        'sha256' => $sha256,
                    ];
                }
                throw $e;
            },
        );
    }

    /**
     * Validate an allowlisted logical sync target.
     */
    public static function assertValidTarget(string $target): void
    {
        if ($target === self::TARGET_ADMINS || $target === self::TARGET_VERIFIED_ACCESS) {
            return;
        }
        if ($target === '' || str_contains($target, "\0") || str_contains($target, '\\')) {
            throw new \InvalidArgumentException('Invalid mesh sync target.');
        }
        if (! str_starts_with($target, self::RECORDS_PREFIX)) {
            throw new \InvalidArgumentException('Mesh sync target is not allowlisted.');
        }
        $rel = substr($target, strlen(self::RECORDS_PREFIX));
        if ($rel === '' || str_ends_with($rel, '/')) {
            throw new \InvalidArgumentException('Invalid records sync target.');
        }
        $segments = explode('/', $rel);
        if (count($segments) > 4) {
            throw new \InvalidArgumentException('Records sync target exceeds maximum path depth.');
        }
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..'
                || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}$/D', $segment) !== 1) {
                throw new \InvalidArgumentException('Invalid segment in records sync target.');
            }
        }
    }

    private function readConfinedFile(string $localPath): string
    {
        if ($this->allowedRoot === null) {
            throw new \LogicException('An explicit allowedRoot is required before reading local files for mesh sync.');
        }
        if ($localPath === '' || str_contains($localPath, "\0") || ! self::isAbsolutePath($localPath)) {
            throw new \InvalidArgumentException('Local sync path must be an absolute filesystem path.');
        }
        clearstatcache(true, $localPath);
        RigmeshIpcClient::assertNoSymlinkAncestors($localPath);
        if (! file_exists($localPath)) {
            throw new \RuntimeException('Local sync file does not exist.');
        }
        $stat = @lstat($localPath);
        if (! is_array($stat) || ! is_int($stat['mode'] ?? null) || ($stat['mode'] & 0170000) !== 0100000) {
            throw new \RuntimeException('Local sync path must be a regular file.');
        }
        $resolved = realpath($localPath);
        if ($resolved === false || ! self::isInsideRoot($resolved, $this->allowedRoot)) {
            throw new \RuntimeException('Local sync path escapes the confined root directory.');
        }
        if (! is_int($stat['size'] ?? null) || $stat['size'] < 0 || $stat['size'] > $this->maxBytes) {
            throw new \RuntimeException('Local sync file exceeds byte budget.');
        }

        $stream = @fopen($resolved, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open local sync file.');
        }
        try {
            $opened = @fstat($stream);
            if (! is_array($opened) || ! is_int($opened['mode'] ?? null) || ($opened['mode'] & 0170000) !== 0100000
                || ($opened['dev'] ?? null) !== ($stat['dev'] ?? null)
                || ($opened['ino'] ?? null) !== ($stat['ino'] ?? null)) {
                throw new \RuntimeException('Local sync file identity changed during open.');
            }
            $bytes = stream_get_contents($stream, $this->maxBytes + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) > $this->maxBytes) {
            throw new \RuntimeException('Local sync file read failed or exceeded byte budget.');
        }

        return $bytes;
    }

    private static function validateAllowedRoot(string $root): string
    {
        if ($root === '' || str_contains($root, "\0") || ! self::isAbsolutePath($root)) {
            throw new \InvalidArgumentException('Mesh sync allowedRoot must be an absolute directory path.');
        }
        clearstatcache(true, $root);
        RigmeshIpcClient::assertNoSymlinkAncestors($root);
        $resolved = realpath($root);
        if ($resolved === false || ! is_dir($resolved) || str_starts_with($resolved, '\\\\')) {
            throw new \InvalidArgumentException('Mesh sync allowedRoot must be an existing local directory.');
        }

        return $resolved;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private static function isInsideRoot(string $resolvedPath, string $resolvedRoot): bool
    {
        $path = str_replace('\\', '/', $resolvedPath);
        $root = rtrim(str_replace('\\', '/', $resolvedRoot), '/').'/';

        return PHP_OS_FAMILY === 'Windows'
            ? str_starts_with(strtolower($path), strtolower($root))
            : str_starts_with($path, $root);
    }

    private static function guardAllows(callable $guard): bool
    {
        try {
            return $guard() === true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function boundedReason(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            return 'sync_refused';
        }
        $clean = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? 'sync_refused';

        return substr(trim($clean), 0, 120);
    }
}
