<?php

declare(strict_types=1);

use Civ13\Benchmarks\BenchmarkFakeChannel;
use Civ13\Benchmarks\BenchmarkFakeMember;
use Civ13\Benchmarks\BenchmarkHarness;
use Civ13\Command\CommandService;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\MessageBuilder;
use Discord\Parts\User\Member;

return static function (): array {
    $tempDir = BenchmarkHarness::createTempDir('civ13-bench-cv2');
    try {
        $channels = [];
        for ($i = 0; $i < 4; $i++) {
            $chId = "70000000000000000{$i}";
            $channels[$chId] = BenchmarkFakeChannel::make($chId, "playercount-{$i}");
        }
        $discord = BenchmarkHarness::createFakeDiscord('468979034571931648', '999999999999999999', $channels);
        $civ13 = BenchmarkHarness::createBaseCiv13($tempDir, $discord);

        // Create 2 shard directories for a multi-region shard group with 20 players total
        $shard1Dir = $tempDir . DIRECTORY_SEPARATOR . 'shard_eu';
        $shard2Dir = $tempDir . DIRECTORY_SEPARATOR . 'shard_na';
        mkdir($shard1Dir, 0700, true);
        mkdir($shard2Dir, 0700, true);

        $ckeys1 = implode('&', array_map(static fn (int $n): string => "euplayer{$n}", range(0, 9)));
        $ckeys2 = implode('&', array_map(static fn (int $n): string => "naplayer{$n}", range(0, 9)));
        $makeServerdata = static fn (int $rt, string $timer, string $ckeys, int $count): string =>
            "<b>Server Status</b>: Online;<b>Address</b>: byond://127.0.0.1:1714;<b>Map</b>: Gaia;<b>Gamemode</b>: Persistent;<b>Players</b>: {$count};"
            . "realtime={$rt};world.address=127.0.0.1;round_timer={$timer};map=Gaia;epoch=5000 B.C.;season=Fall;ckey_list={$ckeys};allow_vote_restart=0;";

        file_put_contents($shard1Dir . \Civ13\Civ13::serverdata, $makeServerdata(100, '00:10', $ckeys1, 10));
        file_put_contents($shard2Dir . \Civ13\Civ13::serverdata, $makeServerdata(100, '00:10', $ckeys2, 10));

        $servers = [];
        foreach (['nomads', 'tdm', 'ps13', 'east'] as $idx => $key) {
            $sDir = $tempDir . DIRECTORY_SEPARATOR . $key;
            $overrides = [
                'playercount' => "70000000000000000{$idx}",
                'port' => (string) (1714 + $idx),
            ];
            if ($idx === 0) {
                $overrides['shards'] = [$shard1Dir, $shard2Dir];
            }
            $gs = BenchmarkHarness::createGameServer($civ13, $key, ucfirst($key), $sDir, $overrides);
            file_put_contents($sDir . \Civ13\Civ13::serverdata, $makeServerdata(100, '00:10', $idx === 0 ? '' : "p{$idx}_1&p{$idx}_2", $idx === 0 ? 0 : 2));
            $gs->current_round = "round-{$idx}-1";
            $gs->rounds = [
                "round-{$idx}-1" => [
                    'start' => '[10:00:00]',
                    'end' => null,
                    'players' => ['euplayer0' => true, 'naplayer0' => true],
                    'log' => "/2026/01/01/round-{$idx}-1.txt",
                ],
            ];
            $servers[] = $gs;
        }

        // Seed verifier for players in rounds
        $civ13->verifier->seed('euplayer0', '555000000000000010');
        $civ13->verifier->seed('naplayer0', '555000000000000011');

        $primaryGs = $servers[0];
        $primarySdPath = $primaryGs->basedir . \Civ13\Civ13::serverdata;

        $admin = BenchmarkFakeMember::make('555000000000000010', [$civ13->role_ids['Admin']], 'AdminUser');
        $hasRank = static fn (Member $m, array $ranks): bool => $m === $admin && in_array('Admin', $ranks, true);
        $service = new CommandService($hasRank, [
            'status' => static fn (): MessageBuilder => $civ13->createServerstatusCard(),
            'lookup' => static fn (string $id): ?array => ['ss13' => 'euplayer0'],
            'prefix' => '!',
        ]);

        // Pre-populate repo for reconcile()
        $civSchema = $service->registry->schema(\Civ13\Command\Registry::ROOT);
        $staffSchema = $service->registry->schema(\Civ13\Command\Registry::STAFF_ROOT);
        $repo = new class($civSchema, $staffSchema) {
            public array $commands = [];

            public function __construct(array $civ, array $staff)
            {
                $this->commands['civ'] = json_decode(json_encode($civ + ['id' => '900', 'version' => '1']), false, 64, JSON_THROW_ON_ERROR);
                $this->commands['civstaff'] = json_decode(json_encode($staff + ['id' => '901', 'version' => '1']), false, 64, JSON_THROW_ON_ERROR);
            }

            public function get(string $key, string $value): mixed
            {
                return $this->commands[$value] ?? null;
            }
        };

        // Parity check before loop
        $initialBoard = $civ13->createServerstatusCard();
        $boardJson = json_encode($initialBoard, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        BenchmarkHarness::assertTrue(str_contains($boardJson, 'Nomads') && str_contains($boardJson, 'East'), 'Serverstatus card missing server names');
        $primaryGs->updateCurrentRoundEmbedMessageBuilder();
        BenchmarkHarness::assertTrue($channels['700000000000000000']->sends === 1, 'Initial round embed did not send');
        $homeJson = json_encode($service->hub->home($admin)->toMessage(), JSON_THROW_ON_ERROR);
        BenchmarkHarness::assertTrue(str_contains($homeJson, 'moderation') && str_contains($homeJson, 'general'), 'Hub home missing expected categories');

        $savedCount = 0;
        $keptCount = 0;
        $saveFn = static function (array $s) use (&$savedCount): \React\Promise\PromiseInterface {
            $savedCount++;

            return \React\Promise\resolve(null);
        };
        $keptFn = static function (string $root) use (&$keptCount): void {
            $keptCount++;
        };

        $realtime = 100;
        $iterations = 500;

        $result = BenchmarkHarness::measure(
            name: 'bench_cv2_status_and_command_hub',
            iterations: $iterations,
            opsPerCall: 4,
            fn: static function (int $i) use (
                $civ13,
                $primaryGs,
                $primarySdPath,
                $shard1Dir,
                $makeServerdata,
                $ckeys1,
                $service,
                $admin,
                $repo,
                $saveFn,
                $keptFn,
                &$realtime
            ): void {
                // Every 5th iteration mutates heartbeat state to exercise changed vs unchanged paths
                if ($i % 5 === 0) {
                    $realtime += 15;
                    $min = str_pad((string) (10 + ($i % 50)), 2, '0', STR_PAD_LEFT);
                    file_put_contents($primarySdPath, $makeServerdata($realtime, "00:{$min}", '', 0));
                    file_put_contents($shard1Dir . \Civ13\Civ13::serverdata, $makeServerdata($realtime, "00:{$min}", $ckeys1, 10));
                }
                $civ13->createServerstatusCard();
                $primaryGs->updateCurrentRoundEmbedMessageBuilder();
                $service->hub->home($admin)->toMessage();
                $service->reconcile($repo, $saveFn, $keptFn);
            },
            warmup: 0
        );

        $ch0 = $channels['700000000000000000'];
        BenchmarkHarness::assertTrue($ch0->sends === 1, 'Expected exactly 1 initial send');
        BenchmarkHarness::assertTrue($ch0->edits === 0 || $ch0->stored->edits === 100, "Expected 100 in-place edits for changed iterations, got {$ch0->stored->edits}");
        BenchmarkHarness::assertTrue($keptCount === 1000 && $savedCount === 0, "Expected 1000 kept roots and 0 saves, got kept={$keptCount}, saved={$savedCount}");

        $result['assertions'] = [
            'iterations' => $iterations,
            'round_card_edits' => $ch0->stored->edits,
            'reconcile_kept_roots' => $keptCount,
            'reconcile_saved_roots' => $savedCount,
        ];

        return $result;
    } finally {
        BenchmarkHarness::removeDir($tempDir);
    }
};
