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

use Civ13\Http\HttpRouter;
use Civ13\Http\RequestContext;
use Civ13\Http\SlidingWindowRateLimiter;
use Civ13\Interfaces\HttpHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Browser;
use React\Http\Message\Response as HttpResponse;
use React\Promise\PromiseInterface;

use function React\Async\await;
use function React\Promise\resolve;

class HttpHandler extends CivHandler implements HttpHandlerInterface
{
    public string $external_ip = '127.0.0.1';
    private string $key = '';
    public string $last_ip = '';

    private ?HttpRouter $router = null;
    private ?SlidingWindowRateLimiter $rateLimiter = null;
    /** @var array<string, true> */
    private array $whitelistMap = [];

    /**
     * @param Civ13                   &$civ13    The Civ13 object.
     * @param array<string, callable> $handlers  An array of handlers.
     * @param array<int, string>      $whitelist An array of IP addresses to whitelist.
     * @param string                  $key       The key for authentication.
     */
    public function __construct(Civ13 &$civ13, array $handlers = [], array $whitelist = [], string $key = '')
    {
        parent::__construct($civ13, $handlers);
        $this->attributes['whitelisted'] = [];
        $this->attributes['match_methods'] = [];
        $this->attributes['descriptions'] = [];
        $this->attributes['whitelist'] = [];
        $this->attributes['ratelimits'] = [];

        if (isset($civ13->options['external_ip']) && ($configured = self::parseExternalIp($civ13->options['external_ip'])) !== null) {
            $this->external_ip = $configured;
        }
        foreach ($handlers as $endpoint => $callback) {
            if (is_callable($callback)) {
                $this->router()->add((string) $endpoint, $callback, false, 'exact');
            }
        }
        foreach ($whitelist as $ip) {
            $this->whitelist($ip);
        }
        $this->key = $key;
        $this->afterConstruct();
    }

    /**
     * Non-blocking external IP discovery via React\Http\Browser (replaces blocking file_get_contents on startup).
     */
    public function discoverExternalIpAsync(?Browser $browser = null): PromiseInterface
    {
        if (isset($this->civ13) && ! ($this->civ13->options['discover_external_ip'] ?? true)) {
            return resolve(null);
        }
        $client = $browser ?? (isset($this->civ13->browser) ? $this->civ13->browser : null);
        if (! $client instanceof Browser) {
            return resolve(null);
        }

        return $client->withTimeout(3.0)->withRejectErrorResponse(false)->get('http://ipecho.net/plain')->then(
            function (ResponseInterface $response): ?string {
                $ip = self::parseExternalIp((string) $response->getBody());
                if ($ip !== null) {
                    $this->external_ip = $ip;
                }

                return $ip;
            },
            static fn (): null => null
        );
    }

    /**
     * The address reported by the external IP lookup, or null when the reply is not a single IP address.
     */
    public static function parseExternalIp(string|false|null $response): ?string
    {
        if (! is_string($response)) {
            return null;
        }
        $ip = trim($response);

        return filter_var($ip, FILTER_VALIDATE_IP) === false ? null : $ip;
    }

    /** Applies the default rate limits via {@see __setDefaultRatelimits()}. */
    protected function afterConstruct(): void
    {
        $this->rateLimiter = new SlidingWindowRateLimiter();
        $this->__setDefaultRatelimits();
    }

    private function __setDefaultRatelimits(): void
    {
        $this->setRateLimit('global10minutes', 10000, 600);
        $this->setRateLimit('invalid', 10, 300);
        $this->setRateLimit('abuse', 100, 86400);
    }

    public function rateLimiter(): SlidingWindowRateLimiter
    {
        return $this->rateLimiter ??= new SlidingWindowRateLimiter();
    }

    private function router(): HttpRouter
    {
        if ($this->router !== null) {
            return $this->router;
        }

        $router = new HttpRouter();
        foreach ($this->attributes['handlers'] ?? [] as $endpoint => $callback) {
            if (is_callable($callback)) {
                $router->add(
                    (string) $endpoint,
                    $callback,
                    (bool) ($this->attributes['whitelisted'][$endpoint] ?? false),
                    $this->attributes['match_methods'][$endpoint] ?? 'str_starts_with',
                    (string) ($this->attributes['descriptions'][$endpoint] ?? ''),
                );
            }
        }

        return $this->router = $router;
    }

    /**
     * Handles the HTTP request synchronously or awaits an async response inside an active Fiber.
     */
    public function handle(ServerRequestInterface $request): HttpResponse
    {
        $result = $this->handleAsync($request);
        if ($result instanceof PromiseInterface) {
            if (\Fiber::getCurrent() === null) {
                throw new \LogicException('Async HTTP route requires an active Fiber; call handleAsync() instead.');
            }
            $result = await($result);
        }

        if ($result instanceof HttpResponse) {
            return $result;
        }

        return new HttpResponse(
            $result->getStatusCode(),
            $result->getHeaders(),
            (string) $result->getBody(),
            $result->getProtocolVersion(),
            $result->getReasonPhrase(),
        );
    }

    /**
     * Handles an incoming HTTP request and returns either a ResponseInterface or a PromiseInterface<ResponseInterface>.
     *
     * @return ResponseInterface|PromiseInterface<ResponseInterface>
     */
    public function handleAsync(ServerRequestInterface $request): ResponseInterface|PromiseInterface
    {
        $this->last_ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
        $now = time();

        if ($retryAfter = $this->isGlobalRateLimitedAt($this->last_ip, $now) ?? $this->isInvalidLimitedAt($this->last_ip, $now)) {
            return $this->rateLimitedResponse("You are being rate limited. Retry after $retryAfter seconds.");
        }

        $path = $request->getUri()->getPath();
        if ($path === '') {
            $path = '/';
        }
        if (str_starts_with($path, '/webhook/')) {
            $this->logger->debug("[WEBHOOK URL] $path");
        } elseif (! str_starts_with($path, '/ping')) {
            $this->logger->info("[WEBAPI URL] $path");
        }

        try {
            $match = $this->router()->match($path);
            if ($match === null) {
                return $this->__throwError("An endpoint for `$path` does not exist.", HttpResponse::STATUS_NOT_FOUND);
            }

            return $this->processCallback($match['callback'], $request, $match['endpoint'], $match['whitelisted'], $path, $now);
        } catch (\Throwable $e) {
            $this->logCallbackFailure($path, $e);

            return new HttpResponse(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }
    }

    public function validate(callable $callback): callable
    {
        return new HttpHandlerCallback($callback);
    }

    /**
     * @return ResponseInterface|PromiseInterface<ResponseInterface>
     */
    private function processCallback(
        callable $callback,
        ServerRequestInterface $request,
        string $endpoint,
        bool $endpointWhitelisted,
        string $path,
        int $now,
    ): ResponseInterface|PromiseInterface {
        $whitelisted = $this->__isWhitelisted($request, $this->last_ip);
        if (! $whitelisted && $endpointWhitelisted !== false) {
            return $this->__throwError('You do not have permission to access this endpoint.', HttpResponse::STATUS_FORBIDDEN);
        }

        if ($this->rateLimiter()->hasLimit($endpoint)) {
            if (($retryAfter = $this->rateLimiter()->checkAndRecord($endpoint, $this->last_ip, $now)) !== null) {
                $this->logger->info("HTTP Server: `{$this->last_ip}` is being rate limited for `$endpoint` for `$retryAfter` seconds.");

                return $this->rateLimitedResponse('The resource is being rate limited.');
            }
        }

        $result = $callback instanceof HttpHandlerCallback
            ? $callback->invokeAsync($request, $endpoint, $whitelisted)
            : $callback($request, $endpoint, $whitelisted);

        if ($result instanceof PromiseInterface) {
            $ip = $this->last_ip;

            return $result->then(
                fn (mixed $response): ResponseInterface => $response instanceof ResponseInterface
                    ? $this->finalizeResponse($response, $endpoint, $path, $ip, $now)
                    : $this->__throwError("Callback for the endpoint `$path` is disabled due to an invalid HttpResponse.", HttpResponse::STATUS_INTERNAL_SERVER_ERROR),
                function (\Throwable $e) use ($path): HttpResponse {
                    $this->logCallbackFailure($path, $e);

                    return new HttpResponse(HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
                }
            );
        }

        if (! $result instanceof ResponseInterface) {
            return $this->__throwError("Callback for the endpoint `$path` is disabled due to an invalid HttpResponse.", HttpResponse::STATUS_INTERNAL_SERVER_ERROR);
        }

        return $this->finalizeResponse($result, $endpoint, $path, $this->last_ip, $now);
    }

    private function finalizeResponse(ResponseInterface $response, string $endpoint, string $path, string $ip, int $now): ResponseInterface
    {
        $status = $response->getStatusCode();
        if (
            $this->rateLimiter()->hasLimit($endpoint)
            && in_array($status, [
                HttpResponse::STATUS_UNAUTHORIZED,
                HttpResponse::STATUS_FORBIDDEN,
                HttpResponse::STATUS_NOT_FOUND,
                HttpResponse::STATUS_TOO_MANY_REQUESTS,
                HttpResponse::STATUS_INTERNAL_SERVER_ERROR,
            ], true)
        ) {
            $this->rateLimiter()->record('invalid', $ip, $now);
        }

        if ($status === HttpResponse::STATUS_FORBIDDEN && str_starts_with($path, '/webhook/')) {
            $this->logger->warning("Webhook refused (403) on `$path` from `$ip`: check the game's WEBHOOK_KEY against the bot's WEBAPI_TOKEN.");
        }

        return $response;
    }

    private function logCallbackFailure(string $path, \Throwable $e): void
    {
        $this->logger->error("HTTP Server error: An endpoint for `$path` failed with error `{$e->getMessage()}`. Stack Trace:".PHP_EOL.str_replace('#', PHP_EOL.'#', $e->getTraceAsString()));
    }

    public function generateHelp(): string
    {
        $public = '';
        $restricted = '';
        $webhooks = '';
        $restrictedWebhooks = '';

        foreach (array_keys($this->attributes['handlers'] ?? []) as $command) {
            $whitelisted = (bool) ($this->attributes['whitelisted'][$command] ?? false);
            if (str_starts_with((string) $command, '/webhook/')) {
                if ($whitelisted) {
                    $restrictedWebhooks .= "`$command`, ";
                } else {
                    $webhooks .= "`$command`, ";
                }
            } elseif ($whitelisted) {
                $restricted .= "`$command`, ";
            } else {
                $public .= "`$command`, ";
            }
        }

        $result = '';
        if ($public !== '') {
            $result .= 'Public: '.rtrim($public, ', ').PHP_EOL;
        }
        if ($restricted !== '') {
            $result .= 'Whitelisted: '.rtrim($restricted, ', ').PHP_EOL;
        }
        if ($webhooks !== '') {
            $result .= 'Webhooks: '.rtrim($webhooks, ', ').PHP_EOL;
        }
        if ($restrictedWebhooks !== '') {
            $result .= 'Whitelisted Webhooks: '.rtrim($restrictedWebhooks, ', ').PHP_EOL;
        }

        return $result;
    }

    public function whitelist(string $ip): bool
    {
        if (! $this->__isValidIpAddress($ip)) {
            $this->logger->debug("HTTP Server error: `$ip` is not a valid IP address.");

            return false;
        }
        if (isset($this->whitelistMap[$ip]) || in_array($ip, $this->attributes['whitelist'] ?? [], true)) {
            $this->logger->debug("HTTP Server error: `$ip` is already whitelisted.");

            return false;
        }
        $this->logger->info("HTTP Server: `$ip` has been whitelisted.");
        $this->attributes['whitelist'][] = $ip;
        $this->whitelistMap[$ip] = true;

        return true;
    }

    public function unwhitelist(string $ip): bool
    {
        if (! $this->__isValidIpAddress($ip)) {
            $this->logger->debug("HTTP Server error: `$ip` is not a valid IP address.");

            return false;
        }
        $key = array_search($ip, $this->attributes['whitelist'] ?? [], true);
        if ($key === false) {
            $this->logger->debug("HTTP Server error: `$ip` is not already whitelisted.");

            return false;
        }
        unset($this->attributes['whitelist'][$key], $this->whitelistMap[$ip]);
        $this->logger->info("HTTP Server: `$ip` has been unwhitelisted.");

        return true;
    }

    public function setRateLimit(string $endpoint, int $limit, int $window): HttpHandler
    {
        $this->rateLimiter()->setLimit($endpoint, $limit, $window);
        $this->attributes['ratelimits'][$endpoint] = [
            'limit' => $limit,
            'window' => $window,
        ];

        return $this;
    }

    public function isGlobalRateLimited(string $ip): ?int
    {
        return $this->isGlobalRateLimitedAt($ip, time());
    }

    private function isGlobalRateLimitedAt(string $ip, int $now): ?int
    {
        $retryAfter = $this->rateLimiter()->checkAndRecord('global10minutes', $ip, $now);
        if ($retryAfter !== null) {
            $this->logger->info("HTTP Server: `$ip` is being rate limited for `global10minutes` for `$retryAfter` seconds.");
        }

        return $retryAfter;
    }

    public function isInvalidLimited(string $ip): ?int
    {
        return $this->isInvalidLimitedAt($ip, time());
    }

    private function isInvalidLimitedAt(string $ip, int $now): ?int
    {
        $expirations = [];
        foreach (['invalid', 'abuse'] as $endpoint) {
            $retryAfter = $this->rateLimiter()->getExpiration($endpoint, $ip, $now);
            if ($retryAfter !== null) {
                $this->logger->info("HTTP Server: `$ip` is being rate limited for `$endpoint` for `$retryAfter` seconds.");
                $expirations[] = $retryAfter;
            }
        }

        return $expirations === [] ? null : max($expirations);
    }

    public function isRateLimited(string $endpoint, string $ip): ?int
    {
        $now = time();
        $retryAfter = $this->rateLimiter()->checkAndRecord($endpoint, $ip, $now);
        if ($retryAfter !== null) {
            $this->logger->info("HTTP Server: `$ip` is being rate limited for `$endpoint` for `$retryAfter` seconds.");
        }

        return $retryAfter;
    }

    public function __getRateLimitExpiration(string $endpoint, string $ip): ?int
    {
        $retryAfter = $this->rateLimiter()->getExpiration($endpoint, $ip);
        if ($retryAfter !== null) {
            $this->logger->info("HTTP Server: `$ip` is being rate limited for `$endpoint` for `$retryAfter` seconds.");
        }

        return $retryAfter;
    }

    public function offsetGet(int|string $offset, ?string $name = null): mixed
    {
        if ($name !== null && $name !== '') {
            $attribute = $this->__offsetGet($name);
            if (! $attribute) {
                return null;
            }

            return $attribute[$offset] ?? null;
        }

        return [
            $this->attributes['handlers'][$offset] ?? null,
            $this->attributes['whitelisted'][$offset] ?? null,
            $this->attributes['match_methods'][$offset] ?? null,
            $this->attributes['descriptions'][$offset] ?? null,
        ];
    }

    public function offsetSet(int|string $offset, callable $callback, ?bool $whitelisted = false, ?string $method = 'exact', ?string $description = ''): HttpHandler
    {
        $validated = $this->validate($callback);
        $isWhitelisted = (bool) $whitelisted;
        $matchMethod = $method ?? 'exact';
        $desc = $description ?? '';

        $this->attributes['handlers'][$offset] = $validated;
        $this->attributes['whitelisted'][$offset] = $isWhitelisted;
        $this->attributes['match_methods'][$offset] = $matchMethod;
        $this->attributes['descriptions'][$offset] = $desc;
        $this->router()->add((string) $offset, $validated, $isWhitelisted, $matchMethod, $desc);

        return $this;
    }

    public function offsetSets(array $offsets, callable $callback, ?bool $whitelisted = false, ?string $method = 'exact', ?string $description = ''): HttpHandler
    {
        $validated = $this->validate($callback);
        $isWhitelisted = (bool) $whitelisted;
        $matchMethod = $method ?? 'exact';
        $desc = $description ?? '';
        $router = $this->router();

        foreach ($offsets as $offset) {
            $this->attributes['handlers'][$offset] = $validated;
            $this->attributes['whitelisted'][$offset] = $isWhitelisted;
            $this->attributes['match_methods'][$offset] = $matchMethod;
            $this->attributes['descriptions'][$offset] = $desc;
            $router->add((string) $offset, $validated, $isWhitelisted, $matchMethod, $desc);
        }

        return $this;
    }

    public function __isWhitelisted(ServerRequestInterface $request, string $ip): bool
    {
        $path = $request->getUri()->getPath();
        if (str_starts_with($path, '/webhook/')) {
            $headerKey = $request->getHeaderLine('X-Webhook-Key');
            if ($this->key !== '' && $headerKey !== '' && hash_equals($this->key, $headerKey)) {
                return true;
            }
            $outerKey = $request->getQueryParams()['key'] ?? null;

            return $this->key !== '' && is_string($outerKey) && hash_equals($this->key, $outerKey);
        }

        if ($this->key !== '') {
            $data = RequestContext::decodeParamData($request);
            if (isset($data['key']) && is_string($data['key']) && hash_equals($this->key, $data['key'])) {
                return true;
            }
        }

        return isset($this->whitelistMap[$ip]) || in_array($ip, $this->attributes['whitelist'] ?? [], true) || $this->__isLocal($ip);
    }

    public function __isLocal(string $ip): bool
    {
        if ($ip === $this->external_ip || $ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE) === false;
    }

    public function __isIPv4(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
    }

    public function __isIPv6(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
    }

    public function __isValidIpAddress(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /** @inheritDoc */
    public function __debugInfo(): array
    {
        return [
            'external_ip' => $this->external_ip,
            'key' => $this->key === '' ? '' : '[redacted]',
            'last_ip' => $this->last_ip,
            'attributes' => $this->attributes,
        ];
    }

    private function rateLimitedResponse(string $error): HttpResponse
    {
        return HttpResponse::json(['error' => $error])->withStatus(HttpResponse::STATUS_TOO_MANY_REQUESTS);
    }

    public function __throwError(string $error, int $status = HttpResponse::STATUS_INTERNAL_SERVER_ERROR): HttpResponse
    {
        if ($status === HttpResponse::STATUS_INTERNAL_SERVER_ERROR) {
            $this->logger->info("HTTP error for IP: `$this->last_ip`: `$error`");
        }
        $statusStr = (string) $status;
        if ($statusStr[0] === '4' || $statusStr[0] === '5') {
            $time = time();
            $this->rateLimiter()->record('invalid', $this->last_ip, $time);
            $this->rateLimiter()->record('abuse', $this->last_ip, $time);
        }

        return HttpResponse::json(['error' => $error])->withStatus($status);
    }
}
