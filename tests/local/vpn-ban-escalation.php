<?php

declare(strict_types=1);

require $argv[1];
spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'Civ13\\')) {
        $file = __DIR__.'/../../src/Civ13/'.str_replace('\\', '/', substr($class, 6)).'.php';
        if (is_file($file)) {
            require_once $file;
        }
    }
}, true, true);
require_once __DIR__.'/../../src/Civ13/Civ13.php';
require_once __DIR__.'/../../src/Civ13/GameServer.php';
require_once __DIR__.'/../../src/Civ13/OSFunctions.php';

use React\Promise\PromiseInterface;
use function React\Promise\resolve;

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

final class VpnBanCivFixture extends \Civ13\Civ13
{
    public array $ipResponses = [];
    public array $bansIssued = [];
    public array $messagesSent = [];

    public function getIpData(string $ip): array
    {
        return $this->ipResponses[$ip] ?? [];
    }

    public function ban(array $array, ?string $admin = null, string|int|null $server = null, bool $permanent = false): string
    {
        $this->bansIssued[] = [
            'array' => $array,
            'admin' => $admin,
            'server' => $server,
            'permanent' => $permanent,
        ];

        return "Banned {$array['ckey']} for {$array['duration']}";
    }

    public function sendMessage(
        \Discord\Parts\Channel\Channel|\Discord\Parts\Thread\Thread|string|int $channel,
        string|\Discord\Builders\MessageBuilder $message,
        ?string $file_name = 'message.txt',
        ?bool $prevent_mentions = false,
        ?int $max_length = 2000
    ): PromiseInterface {
        $this->messagesSent[] = ['channel' => $channel, 'message' => $message];

        return resolve(null);
    }
}

final class VpnBanDiscordFixture extends \Discord\Discord
{
    public ?\Discord\Parts\Channel\Channel $staffChannel = null;

    public function getChannel($channel_id): ?\Discord\Parts\Channel\Channel
    {
        return $channel_id === 'staff-bot-channel' ? $this->staffChannel : null;
    }
}

$root = sys_get_temp_dir().'/bot-vpn-ban-'.bin2hex(random_bytes(6));
mkdir($root, 0777, true);
try {
    $civ13 = (new ReflectionClass(VpnBanCivFixture::class))->newInstanceWithoutConstructor();
    $civ13->filecache_path = $root.'/';
    $civ13->logger = new \Monolog\Logger('vpn-ban-test');
    $civ13->channel_ids = ['staff_bot' => 'staff-bot-channel'];
    $civ13->permitted = ['allowedplayer' => true];
    $civ13->vpn_bans = [];
    $civ13->ipResponses = [
        '198.51.100.10' => ['proxy' => true, 'hosting' => false],
        '198.51.100.11' => ['proxy' => false, 'hosting' => true],
        '203.0.113.20' => ['proxy' => false, 'hosting' => false],
    ];

    $discord = (new ReflectionClass(VpnBanDiscordFixture::class))->newInstanceWithoutConstructor();
    $discord->staffChannel = (new ReflectionClass(\Discord\Parts\Channel\Channel::class))->newInstanceWithoutConstructor();

    $server = (new ReflectionClass(\Civ13\GameServer::class))->newInstanceWithoutConstructor();
    $server->civ13 = $civ13;
    $server->discord = $discord;
    $server->logger = $civ13->logger;
    $server->enabled = true;
    (new ReflectionProperty($server, 'key'))->setValue($server, 'gaia');
    $server->current_round = 'r1';
    $server->rounds = ['r1' => ['players' => []]];
    $server->players = [];

    // STATE_FILES includes vpn_bans
    check((\Civ13\Civ13::STATE_FILES['vpn_bans'] ?? null) === 'vpn_bans.json', 'STATE_FILES missing vpn_bans.json');

    // Non-VPN IP: no ban
    $server->logPlayerLogin('cleanplayer', '[15:00:00]', '203.0.113.20', '111');
    check(count($civ13->bansIssued) === 0, 'Clean IP should not trigger a ban');
    check(! isset($civ13->vpn_bans['cleanplayer']), 'Clean IP should not increment vpn_bans');

    // Permitted player on VPN IP: no ban
    $server->logPlayerLogin('allowedplayer', '[15:01:00]', '198.51.100.10', '222');
    check(count($civ13->bansIssued) === 0, 'Permitted ckey should bypass VPN ban');
    check(! isset($civ13->vpn_bans['allowedplayer']), 'Permitted ckey should not increment vpn_bans');

    // 1st VPN ban: 2 minutes
    $server->logPlayerLogin('vpnuser', '[15:02:00]', '198.51.100.10', '333');
    check(count($civ13->bansIssued) === 1, '1st VPN login should issue ban');
    check($civ13->bansIssued[0]['array']['duration'] === '2 minutes', '1st VPN ban must be 2 minutes');
    check(($civ13->vpn_bans['vpnuser'] ?? 0) === 1, '1st VPN ban should record count 1');

    // 2nd VPN ban (Hosting): still 2 minutes
    $server->logPlayerLogin('vpnuser', '[15:05:00]', '198.51.100.11', '333');
    check(count($civ13->bansIssued) === 2, '2nd VPN login should issue ban');
    check($civ13->bansIssued[1]['array']['duration'] === '2 minutes', '2nd VPN ban must be 2 minutes');
    check(($civ13->vpn_bans['vpnuser'] ?? 0) === 2, '2nd VPN ban should record count 2');

    // 3rd VPN ban: escalates to 3 days
    $server->logPlayerLogin('vpnuser', '[15:08:00]', '198.51.100.10', '333');
    check(count($civ13->bansIssued) === 3, '3rd VPN login should issue ban');
    check($civ13->bansIssued[2]['array']['duration'] === '3 days', '3rd VPN ban must escalate to 3 days');
    check(($civ13->vpn_bans['vpnuser'] ?? 0) === 3, '3rd VPN ban should record count 3');

    // 4th VPN ban: stays 3 days
    $server->logPlayerLogin('vpnuser', '[15:11:00]', '198.51.100.10', '333');
    check(count($civ13->bansIssued) === 4, '4th VPN login should issue ban');
    check($civ13->bansIssued[3]['array']['duration'] === '3 days', '4th VPN ban must remain 3 days');
    check(($civ13->vpn_bans['vpnuser'] ?? 0) === 4, '4th VPN ban should record count 4');

    // Verify persistence to vpn_bans.json
    $persisted = $civ13->VarLoad('vpn_bans.json');
    check(($persisted['vpnuser'] ?? 0) === 4, 'vpn_bans.json must persist the count');

    echo "vpn-ban-escalation: OK\n";
} finally {
    foreach (glob($root.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($root);
}
