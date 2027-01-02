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

namespace Civ13\Http;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Per-request parsing cache backed by a WeakMap so `decodeParamData()` and JSON bodies
 * are decoded at most once per `ServerRequestInterface` without leaking memory.
 */
final class RequestContext
{
    /** @var ?\WeakMap<ServerRequestInterface, self> */
    private static ?\WeakMap $cache = null;

    /** @var ?array<string, mixed> */
    private ?array $paramData = null;

    /** @var ?array<string, mixed> */
    private ?array $jsonBody = null;
    private bool $jsonBodyParsed = false;

    public readonly string $path;
    public readonly string $clientIp;
    /** @var array<string, mixed> */
    public readonly array $queryParams;

    private function __construct(
        public readonly ServerRequestInterface $request,
    ) {
        $path = $request->getUri()->getPath();
        $this->path = $path !== '' ? $path : '/';
        $this->clientIp = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $this->queryParams = $request->getQueryParams();
    }

    public static function forRequest(ServerRequestInterface $request): self
    {
        self::$cache ??= new \WeakMap();

        return self::$cache[$request] ??= new self($request);
    }

    /**
     * Decodes the `data` query parameter once per request.
     *
     * @return array<string, mixed>
     */
    public function paramData(): array
    {
        if ($this->paramData !== null) {
            return $this->paramData;
        }

        $value = $this->queryParams['data'] ?? null;
        if (! is_string($value) || strlen($value) > 65536) {
            return $this->paramData = [];
        }

        // PSR query parsing normally decoded the URL once already. Preserve message %/plus bytes.
        $decoded = json_decode($value, true, 16);
        if (! is_array($decoded)) {
            $decoded = json_decode(urldecode($value), true, 16);
        }

        return $this->paramData = is_array($decoded) ? $decoded : [];
    }

    /**
     * Decodes a bounded JSON request body once per request.
     *
     * @return ?array<string, mixed>
     */
    public function jsonBody(int $maxBytes = 131072, int $depth = 16): ?array
    {
        if ($this->jsonBodyParsed) {
            return $this->jsonBody;
        }
        $this->jsonBodyParsed = true;

        $body = (string) $this->request->getBody();
        if ($body === '' || strlen($body) > $maxBytes) {
            return $this->jsonBody = null;
        }

        $decoded = json_decode($body, true, $depth);

        return $this->jsonBody = is_array($decoded) ? $decoded : null;
    }

    public static function decodeParamData(ServerRequestInterface $request): array
    {
        return self::forRequest($request)->paramData();
    }
}
