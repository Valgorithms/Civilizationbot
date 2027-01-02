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

namespace Civ13;

use Psr\Http\Message\ResponseInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

class IPToCountryResolver
{
    public bool $online = true;

    /**
     * @param bool $online Whether {@see __invoke()} should use the online ip-api
     *                     lookup rather than the bundled offline database.
     */
    public function __construct(bool $online = false)
    {
        $this->online = $online;
    }

    public static function validateIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * Non-blocking ip-api lookup using React\Http\Browser.
     *
     * @return PromiseInterface<array>
     */
    public static function onlineAsync(string $ip, Browser $browser): PromiseInterface
    {
        if (! self::validateIp($ip)) {
            return resolve([]);
        }

        return $browser
            ->withTimeout(5.0)
            ->withRejectErrorResponse(false)
            ->get('http://ip-api.com/json/' . rawurlencode($ip) . '?fields=21757750')
            ->then(
                static fn (ResponseInterface $response): array => $response->getStatusCode() === 200
                    ? self::parseResponse((string) $response->getBody())
                    : [],
                static fn (): array => []
            );
    }

    /**
     * Synchronous ip-api lookup for explicit non-loop callers.
     *
     * @param  string $ip The IP address to resolve.
     * @return array  An array containing the country code, region, and city of the IP address.
     */
    public static function Online(string $ip): array
    {
        if (! self::validateIp($ip)) {
            return [];
        }
        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, 'http://ip-api.com/json/' . rawurlencode($ip) . '?fields=21757750');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 5);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        $response = curl_exec($ch);

        return self::parseResponse($response);
    }

    /**
     * Decodes an ip-api JSON reply. Returns an empty array for a failed request,
     * a rate-limit or error reply, or anything that is not a successful lookup.
     *
     * The reply arrives over plain HTTP, so it is only ever decoded as JSON data
     * and never passed to unserialize().
     */
    public static function parseResponse(string|bool|null $response): array
    {
        if (! is_string($response) || $response === '') {
            return [];
        }
        $array = json_decode($response, true);
        if (! is_array($array) || ($array['status'] ?? null) !== 'success') {
            return [];
        }

        return $array;
    }

    /**
     * Resolves the country associated with the given IP address using an offline database.
     *
     * @param  string $ip The IP address to resolve.
     * @return string The country associated with the IP address, or 'unknown' if not found.
     */
    public static function Offline(string $ip): string
    {
        /** @var string[][] */
        $ranges = [];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return 'unknown';
        }
        $numbers = array_map('intval', explode('.', $ip));
        $file = 'ip_files/' . $numbers[0] . '.php';
        if (stream_resolve_include_path($file) === false || ! @include($file)) {
            return 'unknown';
        }
        $code = ($numbers[0] << 24) | ($numbers[1] << 16) | ($numbers[2] << 8) | $numbers[3];
        $country = array_reduce(array_keys($ranges), fn ($carry, $key) => ($key <= $code && $ranges[$key][0] >= $code) ? [...$carry, $ranges[$key][1]] : $carry, []);

        return reset($country) ?: 'unknown';
    }

    /**
     * Resolves `$ip` per the `online` flag: the ip-api `countryCode` (online) or
     * the offline database's `CC->REGION->CITY` string.
     */
    public function __invoke(string $ip): array|string
    {
        return $this->online ? self::Online($ip)['countryCode'] ?? 'unknown' : self::Offline($ip);
    }
}
