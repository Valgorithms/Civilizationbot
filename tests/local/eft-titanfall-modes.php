<?php

declare(strict_types=1);

// Offline contract test for Extraction Survival (EFT) and Titanfall Frontier status channels & Play links.
// No Composer, Discord, network sockets, or live bot bootstrap required.
require_once __DIR__.'/../../src/Civ13/ServerHeartbeat.php';
require_once __DIR__.'/../../src/Civ13/RegionRoster.php';
require_once __DIR__.'/../../src/Civ13/GameGroupSwitch.php';
require_once __DIR__.'/../../src/Civ13/PlayercountChannel.php';
require_once __DIR__.'/../../src/Civ13/ServerPlayLink.php';
require_once __DIR__.'/../../src/Civ13/StatusChannelWatcher.php';
require_once __DIR__.'/../../src/Civ13/Local/Profile.php';

use Civ13\ServerPlayLink;
use Civ13\StatusChannelWatcher;

function checkEft(bool $ok, string $message): void
{
    if (! $ok) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

final class EftSyncPromise
{
    public function __construct(private mixed $value = null) {}
    public function then(callable $onFulfilled): self
    {
        $onFulfilled($this->value);
        return $this;
    }
}

$eftLink = ServerPlayLink::fromConfig(['url' => 'https://civ13.com/extraction/'], 'extraction', 'byond');
$tfLink = ServerPlayLink::fromConfig(['url' => 'https://civ13.com/titanfall/'], 'titanfall', 'byond');
checkEft($eftLink !== null && $eftLink->url === 'https://civ13.com/extraction/', 'Extraction play link validates');
checkEft($tfLink !== null && $tfLink->url === 'https://civ13.com/titanfall/', 'Titanfall play link validates');

$root = sys_get_temp_dir().'/civ13_eft_tf_'.getmypid().'_'.bin2hex(random_bytes(4));
mkdir($root.'/extraction/extraction', 0700, true);
mkdir($root.'/titanfall/titanfall', 0700, true);

try {
    $eftGroup = $root.'/extraction.json';
    file_put_contents($eftGroup, json_encode([
        'group' => 'extraction',
        'root' => $root.'/extraction',
        'public_host' => 'civ13.com',
        'regions' => [
            ['id' => 'extraction', 'name' => 'Extraction Survival', 'kind' => 'ROUNDS', 'port' => 2061, 'keep_down' => true],
        ],
    ], JSON_PRETTY_PRINT));

    $tfGroup = $root.'/titanfall.json';
    file_put_contents($tfGroup, json_encode([
        'group' => 'titanfall',
        'root' => $root.'/titanfall',
        'public_host' => 'civ13.com',
        'regions' => [
            ['id' => 'titanfall', 'name' => 'Titanfall Frontier', 'kind' => 'ROUNDS', 'port' => 2081, 'keep_down' => true],
        ],
    ], JSON_PRETTY_PRINT));

    $watcher = new StatusChannelWatcher([
        ['channel' => '1586543192176852998', 'name' => 'Extraction Survival', 'region_group' => $eftGroup, 'play' => ['url' => 'https://civ13.com/extraction/']],
        ['channel' => '1586543192176852999', 'name' => 'Titanfall Frontier', 'region_group' => $tfGroup, 'play' => ['url' => 'https://civ13.com/titanfall/']],
    ], static fn (): float => 1000.0);

    $channels = [
        '1586543192176852998' => (object) ['id' => '1586543192176852998', 'name' => 'extraction-0', 'created' => true],
        '1586543192176852999' => (object) ['id' => '1586543192176852999', 'name' => 'titanfall-0', 'created' => true],
    ];
    $renames = [];
    $watcher->pollHeartbeats();
    $watcher->updateChannels(
        static fn (string $id) => $channels[$id] ?? null,
        static function (object $ch, string $name) use (&$renames) {
            $renames[$ch->id] = $name;
            $ch->name = $name;

            return new EftSyncPromise(null);
        }
    );

    checkEft(($renames['1586543192176852998'] ?? null) === 'extraction-offline', 'Kept-down extraction renames to extraction-offline');
    checkEft(($renames['1586543192176852999'] ?? null) === 'titanfall-offline', 'Kept-down titanfall renames to titanfall-offline');

    // Verify config/local.example.json still strictly obeys Civ13\Local\Profile (nomads + tdm only).
    $example = json_decode((string) file_get_contents(__DIR__.'/../../config/local.example.json'), true);
    checkEft(array_keys($example['servers']) === ['nomads', 'tdm'], 'local.example.json preserves Local\\Profile nomads/tdm contract');

    echo "EFT & Titanfall Discord status/play contracts passed\n";
} finally {
    foreach ([$root.'/extraction.json', $root.'/titanfall.json'] as $f) {
        if (is_file($f)) {
            @unlink($f);
        }
    }
    @rmdir($root.'/extraction/extraction');
    @rmdir($root.'/extraction');
    @rmdir($root.'/titanfall/titanfall');
    @rmdir($root.'/titanfall');
    @rmdir($root);
}
