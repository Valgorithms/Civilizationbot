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

use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\Connector;
use React\Socket\ConnectorInterface;

use function React\Promise\reject;

/**
 * Opt-in async RM01 loopback IPC client for a local Rigmesh node.
 *
 * Speaks the binary RM01 framing format (`"RM01"` + uint32BE header length +
 * uint32BE payload length + UTF-8 JSON header + raw payload) over `127.0.0.1`
 * only, with DNS disabled and bounded frame sizes. Reads `rigmesh.ipc.v1`
 * discovery metadata (`ipc.json`) and a 64-hex `ipc-token` file with strict
 * symlink checks. Never leaks the auth token in errors, getters, or debug output.
 */
final class RigmeshIpcClient
{
    public const SCHEMA = 'rigmesh.ipc.v1';
    public const INFO_FILE = 'ipc.json';
    public const TOKEN_FILE = 'ipc-token';
    public const MAGIC = 'RM01';
    public const PREFIX_BYTES = 12;
    public const LOOPBACK = '127.0.0.1';
    public const MAX_INFO_BYTES = 16384;
    public const MAX_TOKEN_BYTES = 256;
    public const DEFAULT_MAX_HEADER_BYTES = 262144; // 256 KiB
    public const DEFAULT_MAX_PAYLOAD_BYTES = 16777216; // 16 MiB
    public const DEFAULT_TIMEOUT_SECONDS = 5.0;

    public const ERROR_OFFLINE = 1;
    public const ERROR_REMOTE = 2;
    public const ERROR_PROTOCOL = 3;

    private readonly LoopInterface $loop;
    private readonly ConnectorInterface $connector;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $token,
        ?LoopInterface $loop = null,
        ?ConnectorInterface $connector = null,
        private readonly float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        private readonly int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        private readonly int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ) {
        if ($host !== self::LOOPBACK) {
            throw new \InvalidArgumentException('Rigmesh IPC host must be exactly 127.0.0.1 (loopback only).');
        }
        if ($port < 1 || $port > 65535) {
            throw new \InvalidArgumentException('Rigmesh IPC port must be between 1 and 65535.');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            throw new \InvalidArgumentException('Rigmesh IPC token must be 64 lowercase hexadecimal characters.');
        }
        if (! is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new \InvalidArgumentException('Rigmesh IPC timeout must be a positive finite number.');
        }
        if ($maxHeaderBytes <= 0 || $maxHeaderBytes > self::DEFAULT_MAX_HEADER_BYTES) {
            throw new \InvalidArgumentException('Rigmesh IPC max header bytes out of bounds.');
        }
        if ($maxPayloadBytes < 0 || $maxPayloadBytes > self::DEFAULT_MAX_PAYLOAD_BYTES) {
            throw new \InvalidArgumentException('Rigmesh IPC max payload bytes out of bounds.');
        }

        $this->loop = $loop ?? Loop::get();
        $this->connector = $connector ?? new Connector([
            'tcp' => true,
            'tls' => false,
            'unix' => false,
            'dns' => false,
            'timeout' => $this->timeoutSeconds,
        ], $this->loop);
    }

    /**
     * Build a client from `<stateDir>/ipc.json` and its referenced 64-hex token file.
     * Returns null when `ipc.json` (or `<stateDir>`) is absent so callers remain opt-in.
     * Throws when discovery files exist but fail schema, loopback, symlink, or token checks.
     */
    public static function fromStateDir(
        string $stateDir,
        ?LoopInterface $loop = null,
        ?ConnectorInterface $connector = null,
        float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): ?self {
        $info = self::readInfo($stateDir);
        if ($info === null) {
            return null;
        }

        $dir = self::assertNoSymlinkDir($stateDir);
        $tokenPath = $dir.DIRECTORY_SEPARATOR.$info['token_file'];
        $tokenRaw = self::readBoundedRegularFile($tokenPath, self::MAX_TOKEN_BYTES, $dir);
        $token = trim($tokenRaw);
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            throw new \RuntimeException('Rigmesh IPC token file must contain exactly 64 lowercase hex characters.');
        }

        return new self(
            $info['host'],
            $info['port'],
            $token,
            $loop,
            $connector,
            $timeoutSeconds,
            $maxHeaderBytes,
            $maxPayloadBytes,
        );
    }

    /**
     * Read and validate `<stateDir>/ipc.json` without exposing or reading the token.
     * Returns null when `<stateDir>` or `ipc.json` does not exist.
     *
     * @return array{schema: string, host: string, port: int, pid: int, token_file: string, php_version: string, started_unix: int}|null
     */
    public static function readInfo(string $stateDir): ?array
    {
        if ($stateDir === '' || str_contains($stateDir, "\0")) {
            throw new \InvalidArgumentException('Rigmesh IPC state directory must be a non-empty path.');
        }
        if (is_link($stateDir)) {
            throw new \RuntimeException('Rigmesh IPC state directory must not be a symlink.');
        }
        self::assertNoSymlinkAncestors($stateDir);
        if (! file_exists($stateDir)) {
            return null;
        }
        if (! is_dir($stateDir)) {
            throw new \RuntimeException('Rigmesh IPC state path is not a directory.');
        }

        $dir = self::assertNoSymlinkDir($stateDir);
        $infoPath = $dir.DIRECTORY_SEPARATOR.self::INFO_FILE;
        if (is_link($infoPath)) {
            throw new \RuntimeException('Rigmesh ipc.json must not be a symlink.');
        }
        if (! file_exists($infoPath)) {
            return null;
        }

        $raw = self::readBoundedRegularFile($infoPath, self::MAX_INFO_BYTES, $dir);
        try {
            $data = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Rigmesh ipc.json is not valid JSON.', self::ERROR_PROTOCOL, $e);
        }

        if (! is_array($data) || array_is_list($data)) {
            throw new \RuntimeException('Rigmesh ipc.json must be a JSON object.', self::ERROR_PROTOCOL);
        }
        if (($data['schema'] ?? null) !== self::SCHEMA) {
            throw new \RuntimeException('Unsupported Rigmesh IPC schema.', self::ERROR_PROTOCOL);
        }
        if (($data['host'] ?? null) !== self::LOOPBACK) {
            throw new \RuntimeException('Rigmesh IPC discovery host must be 127.0.0.1.', self::ERROR_PROTOCOL);
        }
        if (! is_int($data['port'] ?? null) || $data['port'] < 1 || $data['port'] > 65535) {
            throw new \RuntimeException('Invalid Rigmesh IPC discovery port.', self::ERROR_PROTOCOL);
        }
        if (! is_int($data['pid'] ?? null) || $data['pid'] < 1) {
            throw new \RuntimeException('Invalid Rigmesh IPC discovery pid.', self::ERROR_PROTOCOL);
        }
        $tokenFile = $data['token_file'] ?? null;
        if (! is_string($tokenFile) || ! self::isSafeTokenFileName($tokenFile)) {
            throw new \RuntimeException('Invalid Rigmesh IPC token_file entry.', self::ERROR_PROTOCOL);
        }

        return [
            'schema' => self::SCHEMA,
            'host' => self::LOOPBACK,
            'port' => $data['port'],
            'pid' => $data['pid'],
            'token_file' => $tokenFile,
            'php_version' => is_string($data['php_version'] ?? null) ? $data['php_version'] : '',
            'started_unix' => is_int($data['started_unix'] ?? null) ? $data['started_unix'] : 0,
        ];
    }

    public function host(): string
    {
        return $this->host;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function timeoutSeconds(): float
    {
        return $this->timeoutSeconds;
    }

    public function __debugInfo(): array
    {
        return [
            'host' => $this->host,
            'port' => $this->port,
            'token' => '[REDACTED]',
            'timeoutSeconds' => $this->timeoutSeconds,
            'maxHeaderBytes' => $this->maxHeaderBytes,
            'maxPayloadBytes' => $this->maxPayloadBytes,
        ];
    }

    /**
     * Send an RM01 RPC request and resolve with `['header' => array, 'payload' => string]`.
     *
     * Rejects with a RuntimeException whose code is one of:
     *   - ERROR_OFFLINE (connect refusal, timeout, socket error, premature close)
     *   - ERROR_REMOTE (server returned an `error` header field)
     *   - ERROR_PROTOCOL (malformed frame, bounds exceeded, invalid request)
     *
     * @param  array<string, mixed>                                          $params
     * @return PromiseInterface<array{header: array<string, mixed>, payload: string}>
     */
    public function request(string $op, array $params = [], string $payload = ''): PromiseInterface
    {
        if (preg_match('/^[a-zA-Z0-9._-]{1,64}$/D', $op) !== 1) {
            return reject(new \InvalidArgumentException('Invalid Rigmesh IPC operation name.', self::ERROR_PROTOCOL));
        }
        if (array_key_exists('op', $params) || array_key_exists('token', $params)) {
            return reject(new \InvalidArgumentException('Reserved RM01 header keys op/token cannot be overridden.', self::ERROR_PROTOCOL));
        }

        $header = ['op' => $op, 'token' => $this->token] + $params;
        try {
            $wire = self::encodeFrame($header, $payload, $this->maxHeaderBytes, $this->maxPayloadBytes);
        } catch (\Throwable $e) {
            return reject(new \RuntimeException($this->redact($e->getMessage()), self::ERROR_PROTOCOL, $e));
        }

        /** @var Deferred<array{header: array<string, mixed>, payload: string}> $deferred */
        $deferred = new Deferred();
        $settled = false;
        /** @var ConnectionInterface|null $activeConn */
        $activeConn = null;
        $timer = null;
        $maxBufferBytes = self::PREFIX_BYTES + $this->maxHeaderBytes + $this->maxPayloadBytes;

        $finishError = function (string $message, int $code) use (&$settled, &$activeConn, &$timer, $deferred): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
                $timer = null;
            }
            $conn = $activeConn;
            $activeConn = null;
            if ($conn !== null) {
                $conn->close();
            }
            $deferred->reject(new \RuntimeException($this->redact($message), $code));
        };

        $finishOk = function (array $frame) use (&$settled, &$activeConn, &$timer, $deferred): void {
            if ($settled) {
                return;
            }
            $settled = true;
            if ($timer !== null) {
                $this->loop->cancelTimer($timer);
                $timer = null;
            }
            $conn = $activeConn;
            $activeConn = null;
            if ($conn !== null) {
                $conn->close();
            }
            $deferred->resolve($frame);
        };

        $timer = $this->loop->addTimer($this->timeoutSeconds, static function () use ($finishError, $op): void {
            $finishError('Rigmesh IPC request timed out for op '.$op.'.', self::ERROR_OFFLINE);
        });

        try {
            $connectPromise = $this->connector->connect('tcp://'.$this->host.':'.$this->port);
        } catch (\Throwable $e) {
            $finishError('Rigmesh IPC connect failed: '.$e->getMessage(), self::ERROR_OFFLINE);

            return $deferred->promise();
        }

        $connectPromise->then(
            function (ConnectionInterface $conn) use (&$settled, &$activeConn, $wire, $maxBufferBytes, $finishOk, $finishError): void {
                if ($settled) {
                    $conn->close();

                    return;
                }
                $activeConn = $conn;
                $buffer = '';

                $conn->on('data', function (string $chunk) use (&$buffer, $maxBufferBytes, $finishOk, $finishError): void {
                    if (strlen($buffer) + strlen($chunk) > $maxBufferBytes) {
                        $finishError('Rigmesh IPC reply exceeded maximum frame buffer size.', self::ERROR_PROTOCOL);

                        return;
                    }
                    $buffer .= $chunk;
                    try {
                        $frames = self::decodeFrames($buffer, $this->maxHeaderBytes, $this->maxPayloadBytes);
                    } catch (\Throwable $e) {
                        $finishError('Invalid RM01 reply from Rigmesh IPC: '.$e->getMessage(), self::ERROR_PROTOCOL);

                        return;
                    }
                    if ($frames === []) {
                        return;
                    }
                    if (count($frames) > 1 || $buffer !== '') {
                        $finishError('Unexpected trailing data after RM01 reply frame.', self::ERROR_PROTOCOL);

                        return;
                    }
                    $reply = $frames[0];
                    if (isset($reply['header']['error'])) {
                        $err = $reply['header']['error'];
                        $detail = is_string($err) ? $err : 'remote error';
                        $finishError('Rigmesh IPC refused request: '.$detail, self::ERROR_REMOTE);

                        return;
                    }
                    $finishOk($reply);
                });

                $conn->on('error', static function (\Throwable $e) use ($finishError): void {
                    $finishError('Rigmesh IPC connection error: '.$e->getMessage(), self::ERROR_OFFLINE);
                });

                $conn->on('close', static function () use ($finishError): void {
                    $finishError('Rigmesh IPC closed connection before reply.', self::ERROR_OFFLINE);
                });

                $conn->write($wire);
            },
            static function (\Throwable $e) use ($finishError): void {
                $finishError('Rigmesh IPC unreachable: '.$e->getMessage(), self::ERROR_OFFLINE);
            },
        );

        return $deferred->promise();
    }

    /**
     * Invoke a Rigmesh IPC `run` workload (compatible with `Node::startLocalIpcServer`).
     *
     * @return PromiseInterface<array{header: array<string, mixed>, payload: string}>
     */
    public function run(string $workloadId, string $payload = ''): PromiseInterface
    {
        if (preg_match('/^[a-zA-Z0-9._-]{1,64}$/D', $workloadId) !== 1) {
            return reject(new \InvalidArgumentException('Invalid Rigmesh IPC workload identifier.', self::ERROR_PROTOCOL));
        }

        return $this->request('run', ['workload_id' => $workloadId], $payload);
    }

    /**
     * Encode a single RM01 frame compatible byte-for-byte with rigmesh-protocol FrameCodec.
     *
     * @param array<string, mixed> $header
     */
    public static function encodeFrame(
        array $header,
        string $payload = '',
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): string {
        if ($header === [] || array_is_list($header)) {
            throw new \InvalidArgumentException('RM01 frame header must be a non-empty JSON object.');
        }
        try {
            $headerJson = json_encode($header, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('RM01 frame header is not JSON-encodable.', self::ERROR_PROTOCOL, $e);
        }

        $headerLen = strlen($headerJson);
        $payloadLen = strlen($payload);
        if ($headerLen <= 0 || $headerLen > $maxHeaderBytes) {
            throw new \InvalidArgumentException("RM01 header length out of bounds ({$headerLen} > {$maxHeaderBytes}).");
        }
        if ($payloadLen > $maxPayloadBytes) {
            throw new \InvalidArgumentException("RM01 payload length out of bounds ({$payloadLen} > {$maxPayloadBytes}).");
        }

        return self::MAGIC.pack('NN', $headerLen, $payloadLen).$headerJson.$payload;
    }

    /**
     * Drain all complete RM01 frames from a streaming buffer, keeping trailing partial bytes.
     *
     * @return list<array{header: array<string, mixed>, payload: string}>
     */
    public static function decodeFrames(
        string &$buffer,
        int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        int $maxPayloadBytes = self::DEFAULT_MAX_PAYLOAD_BYTES,
    ): array {
        $frames = [];
        $offset = 0;
        $total = strlen($buffer);

        while ($total - $offset >= self::PREFIX_BYTES) {
            if (substr($buffer, $offset, 4) !== self::MAGIC) {
                throw new \RuntimeException('Invalid RM01 frame magic.', self::ERROR_PROTOCOL);
            }

            /** @var array{1: int, 2: int} $lengths */
            $lengths = unpack('N2', substr($buffer, $offset + 4, 8));
            $headerLen = $lengths[1];
            $payloadLen = $lengths[2];

            if ($headerLen <= 0 || $headerLen > $maxHeaderBytes) {
                throw new \RuntimeException('RM01 frame header length out of bounds.', self::ERROR_PROTOCOL);
            }
            if ($payloadLen < 0 || $payloadLen > $maxPayloadBytes) {
                throw new \RuntimeException('RM01 frame payload length out of bounds.', self::ERROR_PROTOCOL);
            }

            $remaining = $total - $offset - self::PREFIX_BYTES;
            if ($remaining < $headerLen || ($remaining - $headerLen) < $payloadLen) {
                break;
            }

            $headerRaw = substr($buffer, $offset + self::PREFIX_BYTES, $headerLen);
            $payload = substr($buffer, $offset + self::PREFIX_BYTES + $headerLen, $payloadLen);

            try {
                $decoded = json_decode($headerRaw, true, 64, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new \RuntimeException('Malformed RM01 JSON header.', self::ERROR_PROTOCOL, $e);
            }

            if (! is_array($decoded) || array_is_list($decoded)) {
                throw new \RuntimeException('RM01 frame header must decode to a JSON object.', self::ERROR_PROTOCOL);
            }

            $frames[] = ['header' => $decoded, 'payload' => $payload];
            $offset += self::PREFIX_BYTES + $headerLen + $payloadLen;
        }

        if ($offset > 0) {
            $buffer = substr($buffer, $offset);
        }

        return $frames;
    }

    /**
     * Assert that no existing component of `$path` up to filesystem root is a symlink.
     */
    public static function assertNoSymlinkAncestors(string $path): void
    {
        $current = rtrim($path, '/\\');
        if ($current === '') {
            return;
        }
        for ($i = 0; $i < 128; ++$i) {
            if (is_link($current)) {
                throw new \RuntimeException('Symlink path components are not permitted.');
            }
            $parent = dirname($current);
            if ($parent === $current) {
                return;
            }
            $current = $parent;
        }
        throw new \RuntimeException('Path depth exceeded symlink check limit.');
    }

    private static function assertNoSymlinkDir(string $stateDir): string
    {
        self::assertNoSymlinkAncestors($stateDir);
        $resolved = realpath($stateDir);
        if ($resolved === false || ! is_dir($resolved) || str_starts_with($resolved, '\\\\')) {
            throw new \RuntimeException('Rigmesh IPC state directory must resolve to a local directory.');
        }

        return $resolved;
    }

    private static function isSafeTokenFileName(string $name): bool
    {
        return $name !== ''
            && $name !== '.'
            && $name !== '..'
            && ! str_contains($name, "\0")
            && ! str_contains($name, '/')
            && ! str_contains($name, '\\')
            && $name === basename($name)
            && preg_match('/^[a-zA-Z0-9._-]{1,64}$/D', $name) === 1;
    }

    private static function readBoundedRegularFile(string $path, int $maxBytes, string $expectedDir): string
    {
        clearstatcache(true, $path);
        if (is_link($path)) {
            throw new \RuntimeException('Rigmesh IPC file must not be a symlink.');
        }
        $stat = @lstat($path);
        if (! is_array($stat) || ! is_int($stat['mode'] ?? null) || ($stat['mode'] & 0170000) !== 0100000) {
            throw new \RuntimeException('Rigmesh IPC file must be a regular file.');
        }
        $resolved = realpath($path);
        $expected = $expectedDir.DIRECTORY_SEPARATOR.basename($path);
        if ($resolved === false || ! self::samePath($resolved, $expected)) {
            throw new \RuntimeException('Rigmesh IPC file escapes state directory.');
        }
        if (! is_int($stat['size'] ?? null) || $stat['size'] < 0 || $stat['size'] > $maxBytes) {
            throw new \RuntimeException('Rigmesh IPC file exceeds size limit.');
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Unable to open Rigmesh IPC file.');
        }
        try {
            $opened = @fstat($stream);
            if (! is_array($opened) || ! is_int($opened['mode'] ?? null) || ($opened['mode'] & 0170000) !== 0100000) {
                throw new \RuntimeException('Rigmesh IPC file identity changed during open.');
            }
            $bytes = stream_get_contents($stream, $maxBytes + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) > $maxBytes) {
            throw new \RuntimeException('Rigmesh IPC file read failed or exceeded size limit.');
        }

        return $bytes;
    }

    private static function samePath(string $a, string $b): bool
    {
        $a = str_replace('\\', '/', $a);
        $b = str_replace('\\', '/', $b);

        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($a, $b) === 0 : $a === $b;
    }

    private function redact(string $message): string
    {
        return str_replace($this->token, '[REDACTED]', $message);
    }
}
