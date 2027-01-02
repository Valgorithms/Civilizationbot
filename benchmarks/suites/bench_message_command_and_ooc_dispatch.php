<?php

declare(strict_types=1);

use Civ13\Benchmarks\BenchmarkFakeMember;
use Civ13\Benchmarks\BenchmarkFakeMessage;
use Civ13\Benchmarks\BenchmarkFakeUser;
use Civ13\Benchmarks\BenchmarkHarness;
use Civ13\Civ13;
use Civ13\MessageServiceManager;

return static function (): array {
    $tempDir = BenchmarkHarness::createTempDir('civ13-bench-msg');
    try {
        $civ13 = BenchmarkHarness::createBaseCiv13($tempDir);

        // 4 enabled GameServers -> registers 70+ commands across global + per-server routes
        $servers = [];
        foreach (['nomads', 'tdm', 'ps13', 'east'] as $idx => $key) {
            $sDir = $tempDir . DIRECTORY_SEPARATOR . $key;
            $gs = BenchmarkHarness::createGameServer($civ13, $key, ucfirst($key), $sDir, [
                'ooc' => "30000000000000000{$idx}",
                'lobby' => "30000000000000001{$idx}",
            ]);
            file_put_contents($sDir . Civ13::bans, '');
            $gs->updateBanCache();
            $servers[] = $gs;
        }

        // 25 ooc_badwords rules across all ModerationMethod categories
        $badwords = [];
        for ($b = 0; $b < 15; $b++) {
            $badwords[] = ['word' => "slurword{$b}", 'method' => 'exact', 'category' => "cat_exact_{$b}"];
        }
        for ($b = 0; $b < 6; $b++) {
            $badwords[] = ['word' => "badlink{$b}.example", 'method' => 'str_contains', 'category' => "cat_contains_{$b}"];
        }
        $badwords[] = ['word' => 'spamstart', 'method' => 'str_starts_with', 'category' => 'cat_start'];
        $badwords[] = ['word' => 'spamend', 'method' => 'str_ends_with', 'category' => 'cat_end'];
        $badwords[] = ['word' => '', 'method' => 'russian', 'category' => 'cat_cyrillic'];
        $badwords[] = ['word' => '', 'method' => 'chinese', 'category' => 'cat_han'];
        $civ13->ooc_badwords = $badwords;

        $manager = new MessageServiceManager($civ13);
        $registeredCount = count($manager->messageHandler->toArray()['handlers'] ?? []);
        BenchmarkHarness::assertTrue($registeredCount >= 70, "Expected >= 70 commands, got {$registeredCount}");

        // Seed verified user + member
        $civ13->verifier->seed('relayplayer', '555000000000000001');
        $author = BenchmarkFakeUser::make('555000000000000001', 'RelayPlayer');
        $adminMember = BenchmarkFakeMember::make('555000000000000001', [
            $civ13->role_ids['Admin'],
            $civ13->role_ids['Verified'],
        ], 'RelayAdmin');
        $verifiedMember = BenchmarkFakeMember::make('555000000000000001', [
            $civ13->role_ids['Verified'],
        ], 'RelayPlayer');

        // Also add roles property to guild mock so OocAutoRelay channel/member lookups work cleanly
        $guild = $civ13->discord->fakeGuild;

        // Build 2,000 simulated messages:
        // - 300 exact command: !ping
        // - 200 exact command: !permitted
        // - 300 prefix command: !help
        // - 600 clean #ooc chat across the 4 servers
        // - 200 blocked #ooc badword chat
        // - 400 ignored general channel non-command messages
        $messages = [];
        for ($i = 0; $i < 2000; $i++) {
            $bucket = $i % 20;
            if ($bucket < 3) { // 300 !ping
                $messages[] = BenchmarkFakeMessage::make([
                    'id' => (string) (9000000 + $i),
                    'channel_id' => '400000000000000001',
                    'guild' => $guild,
                    'author' => $author,
                    'member' => $adminMember,
                    'user_id' => '555000000000000001',
                    'webhook_id' => null,
                    'content' => '!ping',
                    'mentions' => [],
                    'mention_roles' => [],
                    'attachments' => [],
                    'sticker_items' => [],
                ]);
            } elseif ($bucket < 5) { // 200 !permitted
                $messages[] = BenchmarkFakeMessage::make([
                    'id' => (string) (9000000 + $i),
                    'channel_id' => '400000000000000001',
                    'guild' => $guild,
                    'author' => $author,
                    'member' => $adminMember,
                    'user_id' => '555000000000000001',
                    'webhook_id' => null,
                    'content' => '!permitted',
                    'mentions' => [],
                    'mention_roles' => [],
                    'attachments' => [],
                    'sticker_items' => [],
                ]);
            } elseif ($bucket < 8) { // 300 !help
                $messages[] = BenchmarkFakeMessage::make([
                    'id' => (string) (9000000 + $i),
                    'channel_id' => '400000000000000001',
                    'guild' => $guild,
                    'author' => $author,
                    'member' => $verifiedMember,
                    'user_id' => '555000000000000001',
                    'webhook_id' => null,
                    'content' => '!help',
                    'mentions' => [],
                    'mention_roles' => [],
                    'attachments' => [],
                    'sticker_items' => [],
                ]);
            } elseif ($bucket < 14) { // 600 clean #ooc chat
                $srvIdx = $i % 4;
                $messages[] = BenchmarkFakeMessage::make([
                    'id' => (string) (9000000 + $i),
                    'channel_id' => "30000000000000000{$srvIdx}",
                    'guild' => $guild,
                    'author' => $author,
                    'member' => $verifiedMember,
                    'user_id' => '555000000000000001',
                    'webhook_id' => null,
                    'content' => "hello round world message {$i}",
                    'mentions' => [],
                    'mention_roles' => [],
                    'attachments' => [],
                    'sticker_items' => [],
                ]);
            } elseif ($bucket < 16) { // 200 badword #ooc chat
                $srvIdx = $i % 4;
                $badIdx = $i % 15;
                $messages[] = BenchmarkFakeMessage::make([
                    'id' => (string) (9000000 + $i),
                    'channel_id' => "30000000000000000{$srvIdx}",
                    'guild' => $guild,
                    'author' => $author,
                    'member' => $verifiedMember,
                    'user_id' => '555000000000000001',
                    'webhook_id' => null,
                    'content' => "you slurword{$badIdx} here",
                    'mentions' => [],
                    'mention_roles' => [],
                    'attachments' => [],
                    'sticker_items' => [],
                ]);
            } else { // 400 ignored general messages
                $messages[] = BenchmarkFakeMessage::make([
                    'id' => (string) (9000000 + $i),
                    'channel_id' => '400000000000000002',
                    'guild' => $guild,
                    'author' => $author,
                    'member' => $verifiedMember,
                    'user_id' => '555000000000000001',
                    'webhook_id' => null,
                    'content' => "just chatting in general {$i}",
                    'mentions' => [],
                    'mention_roles' => [],
                    'attachments' => [],
                    'sticker_items' => [],
                ]);
            }
        }

        $commandHandled = 0;
        $oocAttempted = 0;
        $msgCount = count($messages);

        $result = BenchmarkHarness::measure(
            name: 'bench_message_command_and_ooc_dispatch',
            iterations: $msgCount,
            opsPerCall: 1,
            fn: static function (int $i) use ($manager, $messages, &$commandHandled, &$oocAttempted): void {
                $msg = $messages[$i];
                if ($manager->handle($msg) !== null) {
                    $commandHandled++;
                } else {
                    $manager->relayOocMessage($msg);
                    $oocAttempted++;
                }
            },
            warmup: 0
        );

        // Count relayed OOC lines across the 4 discord2ooc.txt files
        $relayedLines = 0;
        foreach ($servers as $gs) {
            $path = $gs->basedir . Civ13::discord2ooc;
            if (is_file($path)) {
                $lines = array_filter(explode("\n", (string) file_get_contents($path)), static fn (string $l): bool => $l !== '');
                $relayedLines += count($lines);
            }
        }

        BenchmarkHarness::assertTrue($commandHandled === 800, "Expected 800 handled commands, got {$commandHandled}");
        BenchmarkHarness::assertTrue($oocAttempted === 1200, "Expected 1200 non-command messages, got {$oocAttempted}");
        BenchmarkHarness::assertTrue($relayedLines === 600, "Expected 600 relayed OOC lines (badwords & general ignored), got {$relayedLines}");

        $result['assertions'] = [
            'registered_commands' => $registeredCount,
            'messages_dispatched' => $msgCount,
            'commands_handled' => $commandHandled,
            'ooc_lines_relayed' => $relayedLines,
        ];

        return $result;
    } finally {
        BenchmarkHarness::removeDir($tempDir);
    }
};
