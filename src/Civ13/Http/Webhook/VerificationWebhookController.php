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

namespace Civ13\Http\Webhook;

use Civ13\Character\CharacterRecords;
use Civ13\DiscordEntry;
use Civ13\GameServer;
use Civ13\Http\RequestContext;
use Civ13\InGameVerification;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use React\Http\Message\Response as HttpResponse;
use React\Promise\PromiseInterface;

use function React\Async\await;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Handles in-game verification, Discord-only play entry, page linking,
 * and sealed desktop-to-primary relay endpoints.
 */
final class VerificationWebhookController
{
    public const int DISCORD_ENTRY_RELAY_MAX_BYTES = 16384;
    public const int WEB_PROFILE_MAX_BYTES = 1048576;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly \Closure $option,
        private readonly \Closure $verifier,
        private readonly \Closure $discordEntry,
        private readonly \Closure $webProfiles,
        private readonly \Closure $browser,
    ) {
    }

    public function handleDiscordVerifyWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return self::settleSync($this->handleDiscordVerifyWebhookAsync($request, $gameserver), __FUNCTION__);
    }

    /**
     * @return PromiseInterface<HttpResponse>
     */
    public function handleDiscordVerifyWebhookAsync(ServerRequestInterface $request, GameServer $gameserver): PromiseInterface
    {
        $secret = ($this->option)('http_key', '');
        $headerKey = $request->getHeaderLine('X-Webhook-Key');
        if (! is_string($secret) || $secret === '' || $headerKey === '' || ! hash_equals($secret, $headerKey) || $gameserver->legacy_relay) {
            return resolve(new HttpResponse(HttpResponse::STATUS_FORBIDDEN));
        }
        if ($request->getMethod() !== 'POST') {
            return resolve(new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED));
        }
        $parsed = RequestContext::forRequest($request)->jsonBody(1024, 4);
        if (! is_array($parsed) || ! $valid = self::inGameVerifyRequest($parsed)) {
            return resolve(new HttpResponse(HttpResponse::STATUS_BAD_REQUEST));
        }
        $verifier = ($this->verifier)();
        if (! ($verifier->readOnly ?? false)) {
            return resolve(HttpResponse::json($verifier->redeemInGame($valid['ckey'], $valid['code'])));
        }

        return $this->relayInGameVerification($valid['ckey'], $valid['code'])->then(
            static fn (array $answer): HttpResponse => HttpResponse::json($answer)
        );
    }

    public function handleDiscordEntryWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return self::settleSync($this->handleDiscordEntryWebhookAsync($request, $gameserver), __FUNCTION__);
    }

    /**
     * @return PromiseInterface<HttpResponse>
     */
    public function handleDiscordEntryWebhookAsync(ServerRequestInterface $request, GameServer $gameserver): PromiseInterface
    {
        $secret = ($this->option)('http_key', '');
        $headerKey = $request->getHeaderLine('X-Webhook-Key');
        if (! is_string($secret) || $secret === '' || $headerKey === '' || ! hash_equals($secret, $headerKey) || $gameserver->legacy_relay) {
            return resolve(new HttpResponse(HttpResponse::STATUS_FORBIDDEN));
        }
        if ($request->getMethod() !== 'POST') {
            return resolve(new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED));
        }
        if (! $entry = DiscordEntry::parse(RequestContext::forRequest($request)->jsonBody(8192, 4))) {
            return resolve(new HttpResponse(HttpResponse::STATUS_BAD_REQUEST));
        }

        try {
            $promise = $this->discordEntryAnswer($entry['discord'], $entry['ask'], $entry['same_device']);
        } catch (\Throwable $e) {
            $this->logger->warning('Discord entry check failed: '.$e->getMessage());

            return resolve(new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE));
        }

        return $promise->then(
            static fn (array $answer): HttpResponse => HttpResponse::json($answer),
            function (\Throwable $e): HttpResponse {
                $this->logger->warning('Discord entry check failed: '.$e->getMessage());

                return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
            }
        );
    }

    public function handleDiscordLinkWebhook(ServerRequestInterface $request, GameServer $gameserver): HttpResponse
    {
        return self::settleSync($this->handleDiscordLinkWebhookAsync($request, $gameserver), __FUNCTION__);
    }

    /**
     * @return PromiseInterface<HttpResponse>
     */
    public function handleDiscordLinkWebhookAsync(ServerRequestInterface $request, GameServer $gameserver): PromiseInterface
    {
        $secret = ($this->option)('http_key', '');
        $headerKey = $request->getHeaderLine('X-Webhook-Key');
        if (! is_string($secret) || $secret === '' || $headerKey === '' || ! hash_equals($secret, $headerKey) || $gameserver->legacy_relay) {
            return resolve(new HttpResponse(HttpResponse::STATUS_FORBIDDEN));
        }
        if ($request->getMethod() !== 'POST') {
            return resolve(new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED));
        }
        $raw = RequestContext::forRequest($request)->jsonBody(8192, 4);
        $who = DiscordEntry::parse($raw);
        if (! $who || ! $link = self::pageLinkRequest($raw)) {
            return resolve(new HttpResponse(HttpResponse::STATUS_BAD_REQUEST));
        }
        $verifier = ($this->verifier)();
        $readOnly = isset($verifier->readOnly) && $verifier->readOnly;
        if ($verifier->seen($link['ckey'])) {
            $vouchedPromise = resolve(true);
        } else {
            try {
                $vouchedPromise = $this->discordEntryAnswer($who['discord'], false, $who['same_device'])->then(
                    static fn (array $answer): bool => ($answer['state'] ?? null) === 'yes',
                    function (\Throwable $e) use ($readOnly): bool {
                        $this->logger->warning('Discord entry check failed: '.$e->getMessage());
                        if ($readOnly) {
                            throw $e;
                        }

                        return false;
                    }
                );
            } catch (\Throwable $e) {
                $this->logger->warning('Discord entry check failed: '.$e->getMessage());
                if ($readOnly) {
                    return resolve(new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE));
                }
                $vouchedPromise = resolve(false);
            }
        }

        return $vouchedPromise->then(
            function (bool $vouched) use ($readOnly, $verifier, $link): PromiseInterface|HttpResponse {
                if ($readOnly) {
                    return $this->relayVerification($link + ['vouched' => $vouched])->then(
                        static fn (array $answer): HttpResponse => HttpResponse::json($answer)
                    );
                }

                return HttpResponse::json($verifier->linkFromPage($link['ckey'], $link['discord'], $link['check'], $vouched));
            },
            static fn (): HttpResponse => new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE)
        );
    }

    public function handleInGameVerifyRelay(ServerRequestInterface $request): HttpResponse
    {
        $secret = ($this->option)('ingame_verify_key', '');
        $verifier = ($this->verifier)();
        if (! is_string($secret) || $secret === '' || ($verifier->readOnly ?? false)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $opened = InGameVerification::open($secret, 'request', (string) $request->getBody());
        if ($opened === null) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($link = self::pageLinkRequest($opened['payload'])) {
            $answer = $verifier->linkFromPage($link['ckey'], $link['discord'], $link['check'], ($opened['payload']['vouched'] ?? null) === true);
        } elseif ($verify = self::inGameVerifyRequest($opened['payload'])) {
            $answer = $verifier->redeemInGame($verify['ckey'], $verify['code']);
        } else {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }

        return HttpResponse::plaintext(InGameVerification::seal($secret, 'response', $answer, $opened['nonce']))
            ->withHeader('Content-Type', 'application/json');
    }

    public function handleDiscordEntryRelay(ServerRequestInterface $request): HttpResponse
    {
        return self::settleSync($this->handleDiscordEntryRelayAsync($request), __FUNCTION__);
    }

    /**
     * @return PromiseInterface<HttpResponse>
     */
    public function handleDiscordEntryRelayAsync(ServerRequestInterface $request): PromiseInterface
    {
        $secret = ($this->option)('ingame_verify_key', '');
        $verifier = ($this->verifier)();
        if (! is_string($secret) || $secret === '' || (isset($verifier->readOnly) && $verifier->readOnly)) {
            return resolve(new HttpResponse(HttpResponse::STATUS_FORBIDDEN));
        }
        if ($request->getMethod() !== 'POST') {
            return resolve(new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED));
        }
        $opened = InGameVerification::open($secret, 'discord_entry_request', (string) $request->getBody(), null, null, self::DISCORD_ENTRY_RELAY_MAX_BYTES);
        if ($opened === null) {
            return resolve(new HttpResponse(HttpResponse::STATUS_FORBIDDEN));
        }
        if (! $entry = DiscordEntry::parse($opened['payload'])) {
            return resolve(new HttpResponse(HttpResponse::STATUS_BAD_REQUEST));
        }

        try {
            $promise = ($this->discordEntry)()->answer($entry['discord'], $entry['ask'], $entry['same_device']);
        } catch (\Throwable $e) {
            $this->logger->warning('Discord entry relay check failed: '.$e->getMessage());

            return resolve(new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE));
        }

        return $promise->then(
            static fn (array $answer): HttpResponse => HttpResponse::plaintext(
                InGameVerification::seal($secret, 'discord_entry_response', $answer, $opened['nonce'])
            )->withHeader('Content-Type', 'application/json'),
            function (\Throwable $e): HttpResponse {
                $this->logger->warning('Discord entry relay check failed: '.$e->getMessage());

                return new HttpResponse(HttpResponse::STATUS_SERVICE_UNAVAILABLE);
            }
        );
    }

    /**
     * Settles an async verification promise synchronously when already resolved or inside a Fiber.
     *
     * @param PromiseInterface<HttpResponse> $promise
     */
    private static function settleSync(PromiseInterface $promise, string $method): HttpResponse
    {
        $settled = false;
        $value = null;
        $error = null;
        $promise->then(
            static function (mixed $v) use (&$settled, &$value): void {
                $settled = true;
                $value = $v;
            },
            static function (\Throwable $e) use (&$settled, &$error): void {
                $settled = true;
                $error = $e;
            }
        );
        if ($settled) {
            if ($error !== null) {
                throw $error;
            }

            return $value;
        }
        if (\Fiber::getCurrent() === null) {
            throw new \LogicException("{$method}() requires an active Fiber when async I/O is pending; use {$method}Async() instead.");
        }

        return await($promise);
    }

    public function handleWebProfileRelay(ServerRequestInterface $request): HttpResponse
    {
        $secret = ($this->option)('ingame_verify_key', '');
        $verifier = ($this->verifier)();
        if (! is_string($secret) || $secret === '' || ($verifier->readOnly ?? false)) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if ($request->getMethod() !== 'POST') {
            return new HttpResponse(HttpResponse::STATUS_METHOD_NOT_ALLOWED);
        }
        $opened = InGameVerification::open($secret, 'web_profile', (string) $request->getBody(), null, null, self::WEB_PROFILE_MAX_BYTES, 8);
        if ($opened === null) {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        if (! ($this->webProfiles)()->receive($opened['payload'])) {
            return new HttpResponse(HttpResponse::STATUS_BAD_REQUEST);
        }

        return HttpResponse::plaintext(InGameVerification::seal($secret, 'web_profile_ok', ['ok' => true], $opened['nonce']))
            ->withHeader('Content-Type', 'application/json');
    }

    public function handleWebProfileRead(ServerRequestInterface $request, bool $whitelisted): HttpResponse
    {
        if (! $whitelisted || $request->getHeaderLine('X-Forwarded-For') !== '' || $request->getHeaderLine('X-Forwarded-Host') !== '') {
            return new HttpResponse(HttpResponse::STATUS_FORBIDDEN);
        }
        $ckey = strtolower(rawurldecode(substr($request->getUri()->getPath(), strlen('/profiles/'))));
        if (! CharacterRecords::validCkey($ckey)) {
            return HttpResponse::json(['error' => 'Not found'])->withStatus(HttpResponse::STATUS_NOT_FOUND);
        }
        $profile = ($this->webProfiles)()->get($ckey);

        return $profile ? HttpResponse::json($profile) : HttpResponse::json(['error' => 'Not found'])->withStatus(HttpResponse::STATUS_NOT_FOUND);
    }

    public function relayWebProfile(array $profile): PromiseInterface
    {
        $verifier = ($this->verifier)();
        $url = InGameVerification::relayUrl($verifier->verify_url ?? '');
        $secret = ($this->option)('ingame_verify_key', '');
        if ($url === null || ! is_string($secret) || $secret === '') {
            return reject(new \RuntimeException('No main bot to send website profiles to (verify_url or INGAME_VERIFY_TOKEN missing)'));
        }
        $url = substr($url, 0, -strlen('/ingame')).'/profiles';
        $sealed = InGameVerification::seal($secret, 'web_profile', $profile);
        $nonce = InGameVerification::nonceOf($sealed);

        return ($this->browser)()->withTimeout(20.0)->withRejectErrorResponse(false)->post(
            $url,
            ['Content-Type' => 'application/json'],
            $sealed
        )->then(static function (ResponseInterface $response) use ($secret, $nonce): bool {
            if ($response->getStatusCode() === 200 && InGameVerification::open($secret, 'web_profile_ok', (string) $response->getBody(), $nonce) !== null) {
                return true;
            }
            throw new \RuntimeException('The main bot refused the website profile (HTTP '.$response->getStatusCode().')');
        });
    }

    /**
     * @param  list<string>                                         $sameDevice
     * @return PromiseInterface<array{state:string,message:string}>
     */
    private function discordEntryAnswer(string $discordId, bool $ask, array $sameDevice): PromiseInterface
    {
        $verifier = ($this->verifier)();
        if (isset($verifier->readOnly) && $verifier->readOnly) {
            return $this->relayDiscordEntry($discordId, $ask, $sameDevice);
        }

        return ($this->discordEntry)()->answer($discordId, $ask, $sameDevice);
    }

    /**
     * @param  list<string>                                         $sameDevice
     * @return PromiseInterface<array{state:string,message:string}>
     */
    public function relayDiscordEntry(string $discordId, bool $ask = false, array $sameDevice = []): PromiseInterface
    {
        $verifier = ($this->verifier)();
        $verifyUrl = isset($verifier->verify_url) ? $verifier->verify_url : '';
        $url = InGameVerification::relayUrl($verifyUrl);
        $secret = ($this->option)('ingame_verify_key', '');
        if ($url === null || ! is_string($secret) || $secret === '') {
            return reject(new \RuntimeException('No main bot to check Discord-only play with (verify_url or INGAME_VERIFY_TOKEN missing)'));
        }
        $url = substr($url, 0, -strlen('/ingame')).'/discord_entry';
        $sealed = InGameVerification::seal($secret, 'discord_entry_request', [
            'discord' => $discordId,
            'ask' => $ask ? 1 : 0,
            'same_device' => array_values($sameDevice),
        ]);
        $nonce = InGameVerification::nonceOf($sealed);

        return ($this->browser)()->withTimeout(12.0)->withRejectErrorResponse(false)->post(
            $url,
            ['Content-Type' => 'application/json'],
            $sealed
        )->then(static function (ResponseInterface $response) use ($secret, $nonce): array {
            $opened = $response->getStatusCode() === 200
                ? InGameVerification::open($secret, 'discord_entry_response', (string) $response->getBody(), $nonce)
                : null;
            $answer = $opened['payload'] ?? null;
            if (is_array($answer) && in_array($answer['state'] ?? null, ['yes', 'review', 'asked', 'no'], true) && is_string($answer['message'] ?? null)) {
                return ['state' => $answer['state'], 'message' => mb_substr($answer['message'], 0, 400)];
            }
            throw new \RuntimeException('The main Civ13 bot refused the Discord entry check (HTTP '.$response->getStatusCode().')');
        });
    }

    public function relayInGameVerification(string $ckey, string $code): PromiseInterface
    {
        return $this->relayVerification(['ckey' => $ckey, 'code' => $code]);
    }

    private function relayVerification(array $fields): PromiseInterface
    {
        $verifier = ($this->verifier)();
        $url = InGameVerification::relayUrl($verifier->verify_url ?? '');
        $secret = ($this->option)('ingame_verify_key', '');
        if ($url === null || ! is_string($secret) || $secret === '') {
            return resolve(['ok' => false, 'message' => 'Verifying from this server is not set up yet. Use /civ verify in Discord instead.']);
        }
        $sealed = InGameVerification::seal($secret, 'request', $fields);
        $nonce = InGameVerification::nonceOf($sealed);

        return ($this->browser)()->withTimeout(isset($fields['discord']) ? 20.0 : 10.0)->withRejectErrorResponse(false)->post(
            $url,
            ['Content-Type' => 'application/json'],
            $sealed
        )->then(function (ResponseInterface $response) use ($secret, $nonce): array {
            $opened = $response->getStatusCode() === 200 ? InGameVerification::open($secret, 'response', (string) $response->getBody(), $nonce) : null;
            $answer = $opened['payload'] ?? null;
            if (is_array($answer) && is_bool($answer['ok'] ?? null) && is_string($answer['message'] ?? null)) {
                $token = $answer['token'] ?? null;

                return ['ok' => $answer['ok'], 'message' => mb_substr($answer['message'], 0, 400)]
                    + (is_string($token) && preg_match('/^[A-Za-z0-9]{1,64}$/D', $token) === 1 ? ['token' => $token] : []);
            }
            $this->logger->warning('In-game verification relay refused', ['status' => $response->getStatusCode()]);

            return ['ok' => false, 'message' => 'The main Civ13 bot refused the request. Try again later, or use /civ verify in Discord.'];
        }, function (\Throwable $error): array {
            $this->logger->warning('In-game verification relay unreachable', ['error' => $error->getMessage()]);

            return ['ok' => false, 'message' => 'The main Civ13 bot could not be reached. Try again later, or use /civ verify in Discord.'];
        });
    }

    public static function inGameVerifyRequest(array $data): ?array
    {
        if (
            ! is_string($data['ckey'] ?? null) || preg_match('/^[a-z0-9]{1,32}$/D', $data['ckey']) !== 1
            || ! is_string($data['code'] ?? null) || $data['code'] === '' || strlen($data['code']) > 32
        ) {
            return null;
        }

        return ['ckey' => $data['ckey'], 'code' => $data['code']];
    }

    public static function pageLinkRequest(mixed $data): ?array
    {
        if (
            ! is_array($data) || ! is_string($data['discord'] ?? null) || ! DiscordEntry::validId($data['discord'])
            || ! is_string($data['ckey'] ?? null) || preg_match('/^[a-z0-9]{1,32}$/D', $data['ckey']) !== 1
        ) {
            return null;
        }

        return ['discord' => $data['discord'], 'ckey' => $data['ckey'], 'check' => ! empty($data['check'])];
    }
}
