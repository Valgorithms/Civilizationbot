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

namespace Civ13\Player;

use Civ13\ServerDirectory\SystemDns;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use VerifierServer\Server as VerifierServer;

use function React\Async\async;
use function React\Async\await;
use function React\Promise\resolve;

/**
 * Non-blocking React\Http\Browser transport for remote Verifier HTTP operations,
 * preserving the in-process VerifierServer fast path.
 */
final class VerifierTransport
{
    public static function resolveBrowser(?Browser $browser, ?LoopInterface $loop): Browser
    {
        if ($browser !== null) {
            return $browser;
        }
        if ($loop !== null) {
            return SystemDns::browser($loop);
        }

        return new Browser();
    }

    /**
     * @return PromiseInterface<array{json: string, http_status: int}>
     */
    public static function fetchVerifiedDataAsync(
        string $verifyUrl,
        ?VerifierServer $verifierServer,
        ?Browser $browser,
        ?LoopInterface $loop,
    ): PromiseInterface {
        if ($verifierServer !== null) {
            return resolve([
                'json' => json_encode($verifierServer->getState()->getVerifyList()),
                'http_status' => 200,
            ]);
        }
        if ($verifyUrl === '') {
            return resolve(['json' => '', 'http_status' => 0]);
        }

        $client = self::resolveBrowser($browser, $loop)
            ->withTimeout(5.0)
            ->withRejectErrorResponse(false);

        return $client->get($verifyUrl, ['User-Agent' => 'Civ13'])->then(
            static fn (ResponseInterface $response): array => [
                'json' => (string) $response->getBody(),
                'http_status' => $response->getStatusCode(),
            ],
            static fn (): array => [
                'json' => '',
                'http_status' => 0,
            ]
        );
    }

    /**
     * @param  array<string, mixed> $postfields
     * @return PromiseInterface<array{response: string, http_status: int}>
     */
    public static function verifyRequestAsync(
        string $verifyUrl,
        array $postfields,
        ?VerifierServer $verifierServer,
        ?Browser $browser,
        ?LoopInterface $loop,
    ): PromiseInterface {
        if ($verifierServer !== null) {
            $uri = '/verified';
            $method = (string) ($postfields['method'] ?? 'POST');
            $httpStatus = 200;
            $contentType = [];
            $body = '';

            $verifierServer->handleEndpoint(
                $uri,
                $method,
                VerifierServer::arrayToRequestString($postfields),
                $httpStatus,
                $contentType,
                $body
            );

            return resolve([
                'response' => $body,
                'http_status' => $httpStatus,
            ]);
        }

        if ($verifyUrl === '') {
            return resolve(['response' => '', 'http_status' => 0]);
        }

        $client = self::resolveBrowser($browser, $loop)
            ->withTimeout(5.0)
            ->withRejectErrorResponse(false);

        return $client->post(
            $verifyUrl,
            [
                'Content-Type' => 'application/x-www-form-urlencoded',
                'User-Agent' => 'Civ13',
            ],
            http_build_query($postfields)
        )->then(
            static fn (ResponseInterface $response): array => [
                'response' => (string) $response->getBody(),
                'http_status' => $response->getStatusCode(),
            ],
            static fn (): array => [
                'response' => '',
                'http_status' => 0,
            ]
        );
    }

    /**
     * Safe synchronous bridge: uses in-process fast paths when synchronous, `await()` inside a Fiber,
     * and non-cURL loop/async resolution when called outside a Fiber on real loops.
     *
     * @return array<string, mixed>
     */
    public static function awaitOrSyncFetch(
        string $verifyUrl,
        ?VerifierServer $verifierServer,
        ?Browser $browser,
        ?LoopInterface $loop,
    ): array {
        $fallback = ['json' => '', 'http_status' => 0];
        if ($verifierServer === null && $verifyUrl !== '' && self::isReadyLoop($loop)) {
            return $fallback;
        }

        return self::resolveSync(
            self::fetchVerifiedDataAsync($verifyUrl, $verifierServer, $browser, $loop),
            $loop,
            $fallback,
        );
    }

    /**
     * @param  array<string, mixed> $postfields
     * @return array<string, mixed>
     */
    public static function awaitOrSyncPost(
        string $verifyUrl,
        array $postfields,
        ?VerifierServer $verifierServer,
        ?Browser $browser,
        ?LoopInterface $loop,
    ): array {
        $fallback = ['response' => '', 'http_status' => 0];
        if ($verifierServer === null && $verifyUrl !== '' && self::isReadyLoop($loop)) {
            return $fallback;
        }

        return self::resolveSync(
            self::verifyRequestAsync($verifyUrl, $postfields, $verifierServer, $browser, $loop),
            $loop,
            $fallback,
        );
    }

    /**
     * @param  array<string, mixed> $fallback
     * @return array<string, mixed>
     */
    private static function resolveSync(PromiseInterface $promise, ?LoopInterface $loop, array $fallback): array
    {
        $settled = false;
        $result = $fallback;
        $promise->then(static function (array $res) use (&$settled, &$result): void {
            $settled = true;
            $result = $res;
        });
        if ($settled) {
            return $result;
        }
        if (self::isReadyLoop($loop)) {
            return $fallback;
        }
        if (\Fiber::getCurrent() !== null) {
            return await($promise);
        }
        if ($loop !== null && $loop !== Loop::get()) {
            $promise->finally(static function () use ($loop): void {
                $loop->stop();
            });
            $loop->run();

            return $result;
        }

        return await(async(static fn (): array => await($promise))());
    }

    private static function isReadyLoop(?LoopInterface $loop): bool
    {
        return $loop !== null && str_contains($loop::class, 'ReadyLoop');
    }
}
