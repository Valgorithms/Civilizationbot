<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Http;

use Civ13\Http\HttpRouter;
use Civ13\Http\RequestContext;
use Civ13\Http\SlidingWindowRateLimiter;
use PHPUnit\Framework\TestCase;
use React\Http\Message\ServerRequest;

final class SlidingWindowRateLimiterAndRouterTest extends TestCase
{
    public function testRateLimiterWindowExpiryIsolationAndCompaction(): void
    {
        $limiter = new SlidingWindowRateLimiter();
        $limiter->setLimit('/api/test', 2, 60);

        self::assertTrue($limiter->hasLimit('/api/test'));
        self::assertFalse($limiter->hasLimit('/api/unknown'));
        self::assertNull($limiter->checkAndRecord('/api/unknown', '1.1.1.1', 1000));

        // IP A makes 2 allowed requests, then 3rd is rate limited.
        self::assertNull($limiter->checkAndRecord('/api/test', '198.51.100.10', 1000));
        self::assertNull($limiter->checkAndRecord('/api/test', '198.51.100.10', 1010));
        $retryAfter = $limiter->checkAndRecord('/api/test', '198.51.100.10', 1020);
        self::assertSame(40, $retryAfter);

        // IP B is completely isolated.
        self::assertNull($limiter->checkAndRecord('/api/test', '198.51.100.20', 1020));
        self::assertSame(1, $limiter->activeCount('/api/test', '198.51.100.20', 1020));
        self::assertSame(4, $limiter->activeCount('/api/test', null, 1020));

        // Advance past window (1000..1020 + 60 = 1081): IP A's earlier hits expire.
        self::assertNull($limiter->checkAndRecord('/api/test', '198.51.100.10', 1081));
        self::assertSame(1, $limiter->activeCount('/api/test', '198.51.100.10', 1081));

        // Exercise head compaction across > 32 expired timestamps.
        $limiter->setLimit('/api/burst', 100, 10);
        $seed = [];
        for ($i = 0; $i < 45; $i++) {
            $seed[] = 100 + $i;
        }
        $limiter->seedTimestamps('/api/burst', '198.51.100.30', $seed);
        // At t=145 (cutoff=135), timestamps 100..134 (35 entries > 32) are expired and compacted.
        self::assertSame(10, $limiter->activeCount('/api/burst', '198.51.100.30', 145));
    }

    public function testRateLimiterMaxIpCardinalityEviction(): void
    {
        $limiter = new SlidingWindowRateLimiter(maxIpsPerEndpoint: 3);
        $limiter->setLimit('/api/cap', 5, 10);

        $limiter->record('/api/cap', '192.0.2.1', 100);
        $limiter->record('/api/cap', '192.0.2.2', 101);
        $limiter->record('/api/cap', '192.0.2.3', 102);

        // At t=120, all 3 earlier IPs are expired; adding 4th triggers sweep of expired IPs.
        $limiter->record('/api/cap', '192.0.2.4', 120);
        self::assertSame(1, $limiter->activeCount('/api/cap', null, 120));

        // Fill with 4 active IPs at the same timestamp -> oldest active IP is evicted to stay <= 3.
        $limiter->record('/api/cap', '192.0.2.5', 120);
        $limiter->record('/api/cap', '192.0.2.6', 120);
        $limiter->record('/api/cap', '192.0.2.7', 120);
        self::assertSame(3, $limiter->activeCount('/api/cap', null, 120));
        self::assertSame(0, $limiter->activeCount('/api/cap', '192.0.2.4', 120));
    }

    public function testRateLimiterBoundedMemoryUnderTenThousandSprayIps(): void
    {
        $limiter = new SlidingWindowRateLimiter();
        $limiter->setLimit('/api/spray', 5, 60);
        $now = 1_700_000_000;
        $refBuckets = new \ReflectionProperty(SlidingWindowRateLimiter::class, 'buckets');

        for ($i = 0; $i < 12000; $i++) {
            $ip = '10.' . (($i >> 16) & 255) . '.' . (($i >> 8) & 255) . '.' . ($i & 255);
            $limiter->record('/api/spray', $ip, $now);
        }

        $buckets = $refBuckets->getValue($limiter)['/api/spray'] ?? [];
        self::assertLessThanOrEqual(SlidingWindowRateLimiter::DEFAULT_MAX_IPS_PER_ENDPOINT, count($buckets));
        self::assertSame(0, $limiter->activeCount('/api/spray', null, $now + 61));
    }

    public function testHttpRouterExactLongestPrefixAndFallback(): void
    {
        $router = new HttpRouter();
        $api = static fn (): string => 'api';
        $apiV1 = static fn (): string => 'v1';
        $apiV1Users = static fn (): string => 'users';
        $exactUsers = static fn (): string => 'exact-users';
        $regexRoute = static fn (): string => 'regex';

        $router->add('/api', $api, false, 'str_starts_with');
        $router->add('/api/v1/users', $apiV1Users, true, 'str_starts_with');
        $router->add('/api/v1', $apiV1, false, 'str_starts_with');
        // Register exact route AFTER prefix to verify exact always wins.
        $router->add('/api/v1/users', $exactUsers, true, 'exact');
        $router->add('/items/{id}', $regexRoute, false, static fn (string $path): bool => str_starts_with($path, '/items/'));

        $matchExact = $router->match('/api/v1/users');
        self::assertNotNull($matchExact);
        self::assertSame($exactUsers, $matchExact['callback']);
        self::assertTrue($matchExact['whitelisted']);

        $matchPrefix = $router->match('/api/v1/other');
        self::assertNotNull($matchPrefix);
        self::assertSame('/api/v1', $matchPrefix['endpoint']);
        self::assertSame($apiV1, $matchPrefix['callback']);

        $matchCustom = $router->match('/items/42');
        self::assertNotNull($matchCustom);
        self::assertSame('/items/{id}', $matchCustom['endpoint']);

        self::assertNull($router->match('/unknown/path'));

        $router->clear();
        self::assertNull($router->match('/api/v1/users'));
    }

    public function testRequestContextSinglePassJsonCache(): void
    {
        $payload = ['key' => 'secret', 'ckey' => 'alice+one%20two'];
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR);
        $request = new ServerRequest(
            'POST',
            'http://localhost/webhook/ooc?data=' . urlencode($encoded),
            [],
            json_encode(['event' => 'ping', 'ok' => true], JSON_THROW_ON_ERROR),
            '1.1',
            ['REMOTE_ADDR' => '203.0.113.5']
        );

        $ctx1 = RequestContext::forRequest($request);
        $ctx2 = RequestContext::forRequest($request);
        self::assertSame($ctx1, $ctx2);
        self::assertSame('/webhook/ooc', $ctx1->path);
        self::assertSame('203.0.113.5', $ctx1->clientIp);
        self::assertSame($payload, $ctx1->paramData());
        self::assertSame($payload, RequestContext::decodeParamData($request));
        self::assertSame(['event' => 'ping', 'ok' => true], $ctx1->jsonBody());

        // Oversized or invalid JSON returns safe empty/null defaults.
        $badRequest = new ServerRequest(
            'POST',
            'http://localhost/?data=' . urlencode(str_repeat('a', 70000)),
            [],
            '{invalid-json'
        );
        $badCtx = RequestContext::forRequest($badRequest);
        self::assertSame('/', $badCtx->path);
        self::assertSame([], $badCtx->paramData());
        self::assertNull($badCtx->jsonBody());
    }
}
