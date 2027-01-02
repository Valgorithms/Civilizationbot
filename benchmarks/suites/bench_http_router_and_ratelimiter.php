<?php

declare(strict_types=1);

use Civ13\Benchmarks\BenchmarkFakeChannel;
use Civ13\Benchmarks\BenchmarkHarness;
use React\Http\Message\ServerRequest;

return static function (): array {
    $tempDir = BenchmarkHarness::createTempDir('civ13-bench-http');
    try {
        $oocNomads = BenchmarkFakeChannel::make('600000000000000001', 'ooc-nomads');
        $lobbyNomads = BenchmarkFakeChannel::make('600000000000000002', 'lobby-nomads');
        $discNomads = BenchmarkFakeChannel::make('600000000000000003', 'disc-nomads');
        $oocTdm = BenchmarkFakeChannel::make('600000000000000011', 'ooc-tdm');
        $lobbyTdm = BenchmarkFakeChannel::make('600000000000000012', 'lobby-tdm');
        $discTdm = BenchmarkFakeChannel::make('600000000000000013', 'disc-tdm');

        $discord = BenchmarkHarness::createFakeDiscord('468979034571931648', '999999999999999999', [
            '600000000000000001' => $oocNomads,
            '600000000000000002' => $lobbyNomads,
            '600000000000000003' => $discNomads,
            '600000000000000011' => $oocTdm,
            '600000000000000012' => $lobbyTdm,
            '600000000000000013' => $discTdm,
        ]);

        $civ13 = BenchmarkHarness::createBaseCiv13($tempDir, $discord);

        $nomads = BenchmarkHarness::createGameServer($civ13, 'nomads', 'Nomads', $tempDir . DIRECTORY_SEPARATOR . 'nomads', [
            'ooc' => '600000000000000001',
            'lobby' => '600000000000000002',
            'discussion' => '600000000000000003',
            'moderate' => false,
        ]);
        $tdm = BenchmarkHarness::createGameServer($civ13, 'tdm', 'TDM', $tempDir . DIRECTORY_SEPARATOR . 'tdm', [
            'ooc' => '600000000000000011',
            'lobby' => '600000000000000012',
            'discussion' => '600000000000000013',
            'moderate' => false,
        ]);

        $civ13->ready = true;
        $nomads->ready = true;
        $tdm->ready = true;

        $manager = $civ13->httpServiceManager;
        $handler = $manager->httpHandler;
        $handler->setRateLimit('global10minutes', 100000, 600);
        (new \ReflectionMethod($manager, '__generateServerEndpoints'))->invoke($manager);

        $routeCount = count($handler->get('handlers') ?? []);
        BenchmarkHarness::assertTrue($routeCount >= 40, "Expected >= 40 HTTP routes, got {$routeCount}");

        // Generate 1,000 simulated client IPs and populate active rate-limit windows
        $clientIps = [];
        for ($ipIdx = 0; $ipIdx < 1000; $ipIdx++) {
            $ip = '198.51.' . (($ipIdx >> 8) & 255) . '.' . ($ipIdx & 255);
            $clientIps[] = $ip;
            $warmReq = (new ServerRequest('GET', 'http://localhost/webhook/nomads/oocmessage', [], '', '1.1', ['REMOTE_ADDR' => $ip]))
                ->withQueryParams([
                    'key' => 'benchmark-secret-key',
                    'data' => json_encode(['ckey' => 'warmplayer', 'message' => 'warmup']),
                ]);
            $resp = $handler->handle($warmReq);
            BenchmarkHarness::assertTrue($resp->getStatusCode() === 202, 'Warmup request failed with ' . $resp->getStatusCode());
        }

        // Build 2,000 benchmark ServerRequest instances across the 1,000 IPs
        $requests = [];
        $oocPayload = json_encode(['ckey' => 'benchplayer', 'message' => 'Hello from game']);
        $lobbyPayload = json_encode(['ckey' => 'benchplayer', 'kind' => 'chat', 'message' => 'Lobby chat']);
        for ($i = 0; $i < 2000; $i++) {
            $ip = $clientIps[$i % 1000];
            $bucket = $i % 10;
            if ($bucket < 4) { // 800 valid OOC webhooks -> 202
                $requests[] = (new ServerRequest('GET', 'http://localhost/webhook/nomads/oocmessage', [], '', '1.1', ['REMOTE_ADDR' => $ip]))
                    ->withQueryParams(['key' => 'benchmark-secret-key', 'data' => $oocPayload]);
            } elseif ($bucket < 6) { // 400 valid Lobby webhooks -> 202
                $requests[] = (new ServerRequest('GET', 'http://localhost/webhook/tdm/lobbymessage', [], '', '1.1', ['REMOTE_ADDR' => $ip]))
                    ->withQueryParams(['key' => 'benchmark-secret-key', 'data' => $lobbyPayload]);
            } elseif ($bucket < 8) { // 400 valid round_start webhooks -> 202
                $requests[] = (new ServerRequest('GET', 'http://localhost/webhook/nomads/round_start', [], '', '1.1', ['REMOTE_ADDR' => $ip]))
                    ->withQueryParams(['key' => 'benchmark-secret-key', 'data' => json_encode(['round' => "round-{$i}"])]);
            } elseif ($bucket === 8) { // 200 404s (1 per IP across 200 IPs)
                $requests[] = (new ServerRequest('GET', 'http://localhost/webhook/nomads/nonexistent_' . $i, [], '', '1.1', ['REMOTE_ADDR' => $clientIps[$i % 200]]));
            } else { // 200 403s (spread across distinct IPs 200..399)
                $badIp = $clientIps[200 + ($i % 200)];
                $requests[] = (new ServerRequest('GET', 'http://localhost/webhook/tdm/oocmessage', [], '', '1.1', ['REMOTE_ADDR' => $badIp]))
                    ->withQueryParams(['key' => 'wrong-key', 'data' => $oocPayload]);
            }
        }

        $statusCounts = [];
        $reqCount = count($requests);

        $result = BenchmarkHarness::measure(
            name: 'bench_http_router_and_ratelimiter',
            iterations: $reqCount,
            opsPerCall: 1,
            fn: static function (int $i) use ($handler, $requests, &$statusCounts): void {
                $status = $handler->handle($requests[$i])->getStatusCode();
                $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
            },
            warmup: 0
        );

        BenchmarkHarness::assertTrue(($statusCounts[202] ?? 0) === 1600, 'Expected 1600 HTTP 202 responses, got ' . ($statusCounts[202] ?? 0));
        BenchmarkHarness::assertTrue(($statusCounts[404] ?? 0) === 200, 'Expected 200 HTTP 404 responses, got ' . ($statusCounts[404] ?? 0));
        BenchmarkHarness::assertTrue(($statusCounts[403] ?? 0) === 200, 'Expected 200 HTTP 403 responses, got ' . ($statusCounts[403] ?? 0));

        $result['assertions'] = [
            'registered_routes' => $routeCount,
            'active_client_ips' => count($clientIps),
            'requests_handled' => $reqCount,
            'status_counts' => $statusCounts,
        ];

        return $result;
    } finally {
        BenchmarkHarness::removeDir($tempDir);
    }
};
