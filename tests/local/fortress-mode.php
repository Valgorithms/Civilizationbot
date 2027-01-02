<?php

declare(strict_types=1);

// Fortress Mode (Pocket Stronghold 13, docs/shard-group.md), offline: Discord chat and bans reach the fortress
// worlds, fortress events and altar notices reach Discord, and `fortresses` reads the lobby's store.
$loader = require ($argv[1] ?? __DIR__.'/../../vendor/autoload.php');
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);
$loader->addPsr4('Civ14\\', __DIR__.'/../../src/Civ14/', true);

use React\Http\Message\ServerRequest;
use React\Promise\PromiseInterface;
use function React\Promise\resolve;

function check(bool $ok, string $message): void { if (! $ok) { throw new RuntimeException($message); } }

final class FortressCiv extends Civ13\Civ13 {
    public array $sent = [];
    public function sendMessage(Discord\Parts\Channel\Channel|Discord\Parts\Thread\Thread|string $channel, Discord\Builders\MessageBuilder|string $content, string $file_name = 'message.txt', bool $prevent_mentions = false): PromiseInterface
    { $this->sent[] = [$channel, $content, $prevent_mentions]; return resolve(null); }
    public function __destruct() {}
}
final class FortressDiscord extends Discord\Discord {
    public bool $found = true;
    public function __construct() {}
    public function getChannel($channel_id): ?Discord\Parts\Channel\Channel { return $this->found ? (new ReflectionClass(Discord\Parts\Channel\Channel::class))->newInstanceWithoutConstructor() : null; }
    public function __destruct() {}
}
function set(object $object, string $property, mixed $value): void { (new ReflectionProperty($object, $property))->setValue($object, $value); }
function server(FortressCiv $bot, string $key, string $basedir, array $properties = []): Civ13\GameServer {
    $server = (new ReflectionClass(Civ13\GameServer::class))->newInstanceWithoutConstructor();
    $server->civ13 = $bot;
    foreach (['key' => $key, 'name' => ucfirst($key), 'basedir' => $basedir, 'discord2ban' => $basedir.'/SQL/discord2ban.txt', 'discord2unban' => $basedir.'/SQL/discord2unban.txt'] + $properties as $property => $value) {
        set($server, $property, $value);
    }
    $server->enabled = true;
    $server->legacy_relay = false;
    $server->discussion = '100000000000000001';
    $server->logger = new Monolog\Logger('offline', [new Monolog\Handler\NullHandler()]);

    return $server;
}
function lines(string $file): array { return is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : []; }

$base = sys_get_temp_dir().'/civ13-fortress-mode-'.bin2hex(random_bytes(4));
$tdmRoot = $base.'/tdm';
$fortRoot = $base.'/fortress';
foreach (['tdm/barracks/SQL', 'tdm/battle/SQL', 'fortress/lobby/SQL', 'fortress/fort1/SQL', 'fortress/fort2/SQL'] as $dir) {
    mkdir($base.'/'.$dir, 0700, true);
}
$tdmFile = $base.'/tdm.json';
$fortFile = $base.'/fortress.json';
$down = ['keep_down' => true];
file_put_contents($tdmFile, json_encode(['root' => $tdmRoot, 'regions' => [['id' => 'barracks', 'kind' => 'BARRACKS'] + $down, ['id' => 'battle'] + $down]]));
file_put_contents($fortFile, json_encode(['game' => 'ps13', 'root' => $fortRoot, 'mainland' => 'lobby', 'regions' => [
    ['id' => 'lobby', 'kind' => 'PS13_LOBBY'], ['id' => 'fort1', 'kind' => 'PS13_FORT'], ['id' => 'fort2', 'kind' => 'PS13_FORT'] + $down,
]]));
$bot = (new ReflectionClass(FortressCiv::class))->newInstanceWithoutConstructor();
$bot->options = ['http_key' => 'synthetic-fortress-key'];

try {
    // Group helpers.
    $group = Civ13\GameGroupSwitch::read($fortFile);
    check(Civ13\GameGroupSwitch::game($group) === 'ps13' && Civ13\GameGroupSwitch::game(Civ13\GameGroupSwitch::read($tdmFile)) === 'civ13', 'Group game misread');
    check(Civ13\GameGroupSwitch::directories($group) === [$fortRoot.'/lobby', $fortRoot.'/fort1', $fortRoot.'/fort2'], 'All region folders wrong');
    check(Civ13\GameGroupSwitch::directories($group, true) === [$fortRoot.'/lobby', $fortRoot.'/fort1'], 'Awake region folders wrong');

    // TDM, kept down while Fortress Mode runs: Discord chat goes to the awake fortress worlds, not the Barracks.
    $tdm = server($bot, 'tdm', $tdmRoot.'/barracks', ['regionGroupFile' => $tdmFile, 'alternateGroupFile' => $fortFile, 'alternateName' => 'Fortress Mode']);
    check($tdm->OOCMessage('hello fortress', 'Val'), 'OOC was not written');
    check(lines($fortRoot.'/lobby/SQL/discord2ooc.txt') === ['Val:::hello fortress'] && lines($fortRoot.'/fort1/SQL/discord2ooc.txt') === ['Val:::hello fortress'], 'Fortress worlds missed Discord OOC');
    check(lines($fortRoot.'/fort2/SQL/discord2ooc.txt') === [] && lines($tdmRoot.'/barracks/SQL/discord2ooc.txt') === [], 'A sleeping fortress or the kept-down Barracks got Discord OOC');
    check($tdm->AdminMessage('staff line', 'Val') && lines($fortRoot.'/fort1/SQL/discord2admin.txt') === ['Val:::staff line'], 'Discord asay missed the fortress');
    check($tdm->DirectMessage('hi', 'Val', 'urist') && lines($fortRoot.'/lobby/SQL/discord2dm.txt') === ['Val:::urist:::hi'], 'Discord PM missed the lobby');
    // TDM's own lifecycle notices stay with TDM's world.
    (new ReflectionMethod($tdm, 'ownWorldOOC'))->invoke($tdm, 'Server is now restarting.', 'Bot');
    check(lines($tdmRoot.'/barracks/SQL/discord2ooc.txt') === ['Bot:::Server is now restarting.'] && count(lines($fortRoot.'/lobby/SQL/discord2ooc.txt')) === 1, 'A TDM restart notice reached the fortresses');
    // TDM's bans reach every fortress world, awake or asleep.
    check($tdm->extraBanDirectories() === [$fortRoot.'/lobby', $fortRoot.'/fort1', $fortRoot.'/fort2'], 'TDM bans miss fortress worlds');
    (new ReflectionMethod($tdm, 'legacyUnban'))->invoke($tdm, 'urist', 'Val');
    foreach (['tdm/barracks', 'fortress/lobby', 'fortress/fort1', 'fortress/fort2'] as $dir) {
        check(lines($base.'/'.$dir.'/SQL/discord2unban.txt') === ['Val:::urist'], "Unban missed $dir");
    }

    // The Fortress Mode server (ipc_group): chat to every awake world, bans to all, once each with TDM.
    $fortress = server($bot, 'fortress', $fortRoot.'/lobby', ['ipcGroupFile' => $fortFile, 'game' => 'ps13', 'shardOf' => 'tdm']);
    check($fortress->game() === 'ps13' && $tdm->game() === 'civ13', 'Server game wrong');
    check($fortress->chatDirectories() === [$fortRoot.'/lobby', $fortRoot.'/fort1'], 'Fortress chat folders wrong');
    check($fortress->extraBanDirectories() === [$fortRoot.'/fort1', $fortRoot.'/fort2'], 'Fortress ban folders wrong');
    $bot->enabled_gameservers = ['tdm' => $tdm, 'fortress' => $fortress];
    $before = count(lines($fortRoot.'/fort1/SQL/discord2ooc.txt'));
    check($bot->OOCMessage('to everyone', 'Bot'), 'Broadcast failed');
    check(count(lines($fortRoot.'/fort1/SQL/discord2ooc.txt')) === $before + 1, 'A broadcast reached a fortress world twice');
    $before = count(lines($fortRoot.'/lobby/SQL/discord2admin.txt'));
    check($bot->AdminMessage('staff everywhere', 'Bot') && count(lines($fortRoot.'/lobby/SQL/discord2admin.txt')) === $before + 1, 'A staff broadcast reached the lobby twice');

    // Once TDM runs again its chat stays home.
    file_put_contents($tdmFile, json_encode(['root' => $tdmRoot, 'regions' => [['id' => 'barracks'], ['id' => 'battle']]]).' ');
    file_put_contents($fortFile, json_encode(['game' => 'ps13', 'root' => $fortRoot, 'regions' => [['id' => 'lobby'] + $down, ['id' => 'fort1'] + $down, ['id' => 'fort2'] + $down]]).'  ');
    clearstatcache();
    check($tdm->chatDirectories() === [$tdmRoot.'/barracks'], 'TDM chat kept following Fortress Mode');
    check($fortress->chatDirectories() === [$fortRoot.'/lobby'], 'A dormant Fortress Mode server lost its own world');

    // Fortress events.
    $manager = (new ReflectionClass(Civ13\HttpServiceManager::class))->newInstanceWithoutConstructor();
    $manager->civ13 = $bot;
    $manager->discord = new FortressDiscord();
    $manager->logger = new Monolog\Logger('offline', [new Monolog\Handler\NullHandler()]);
    $deferred = [];
    $manager->defer = function (float $seconds, callable $callback) use (&$deferred): void { $deferred[] = [$seconds, $callback]; };
    $event = fn (array $data, string $key = 'synthetic-fortress-key'): int => $manager->handleFortressEventWebhook(
        new ServerRequest('GET', 'http://localhost/webhook/fortress?'.http_build_query(['key' => $key, 'method' => 'fortress_event', 'data' => json_encode($data)])), $fortress)->getStatusCode();
    check($event(['event' => 'founded', 'fortress' => 'Boatmurdered', 'fortress_id' => 'a1b2c3d4', 'text' => 'urist founded Boatmurdered.']) === 202, 'Founding rejected');
    [$channel, $content, $quiet] = end($bot->sent);
    check($channel === '100000000000000001' && $quiet && str_contains($content, '**Boatmurdered** was founded. urist founded Boatmurdered.'), 'Founding notice wrong: '.$content);
    check($event(['event' => 'woke', 'fortress' => 'Boat_murdered @everyone', 'fortress_id' => 'a1b2c3d4']) === 202
        && str_contains(end($bot->sent)[1], '**Boat\_murdered \@everyone** woke up.'), 'Wake notice not escaped: '.end($bot->sent)[1]);
    $fortress->fortress_chronicle = '100000000000000002';
    check($event(['event' => 'slept', 'fortress' => 'Boatmurdered', 'fortress_id' => 'a1b2c3d4']) === 202 && end($bot->sent)[0] === '100000000000000002', 'The chronicle channel was not used');
    $posted = count($bot->sent);
    for ($i = 1; $i <= 17; ++$i) {
        check($event(['event' => 'chronicle', 'fortress' => 'Boatmurdered', 'fortress_id' => 'a1b2c3d4', 'text' => "Line $i <b>bold</b>", 'date' => '3rd Granite, 251']) === 202, 'Chronicle line rejected');
    }
    check($event(['event' => 'chronicle', 'fortress' => 'Other Hold', 'fortress_id' => 'ffffffff', 'text' => 'A fire broke out.']) === 202, 'Second fortress rejected');
    check(count($bot->sent) === $posted && count($deferred) === 2 && (int) $deferred[0][0] === 60, 'Chronicle lines were not gathered');
    ($deferred[0][1])();
    [, $content] = end($bot->sent);
    check(str_starts_with($content, "📜 **Boatmurdered**\n- 3rd Granite, 251: Line 1 bold") && substr_count($content, "\n- ") === 15 && str_ends_with($content, '…and 2 more entries in the chronicle.'), 'Chronicle post wrong: '.$content);
    ($deferred[1][1])();
    check(str_contains(end($bot->sent)[1], '**Other Hold**') && str_contains(end($bot->sent)[1], 'A fire broke out.'), 'Second fortress chronicle wrong');
    $manager->flushChronicle('fortress|a1b2c3d4'); // already posted: nothing more
    check(count($bot->sent) === $posted + 2, 'A chronicle was posted twice');
    $count = count($bot->sent);
    check($event(['event' => 'woke', 'fortress' => 'X'], 'wrong') === 403, 'Wrong key accepted');
    foreach ([
        ['event' => 'exploded', 'fortress' => 'X'],
        ['event' => 'woke'],
        ['event' => 'woke', 'fortress' => ''],
        ['event' => 'woke', 'fortress' => 'X', 'fortress_id' => '../../x'],
        ['event' => 'chronicle', 'fortress' => 'X'],
        ['event' => 'chronicle', 'fortress' => 'X', 'text' => ' '],
        ['event' => 'chronicle', 'fortress' => 'X', 'text' => ['no']],
        ['event' => 'chronicle', 'fortress' => 'X', 'text' => str_repeat('a', 2001)],
    ] as $bad) {
        check($event($bad) === 400, 'Malformed fortress event accepted: '.json_encode($bad));
    }
    $manager->discord->found = false;
    check($event(['event' => 'woke', 'fortress' => 'X']) === 503, 'A missing channel was accepted');
    $manager->discord->found = true;
    check(count($bot->sent) === $count, 'A rejected fortress event was posted');

    // Altar notices: Pocket Stronghold only, one per five minutes.
    $notice = fn (Civ13\GameServer $server, int $now): int => $manager->handleRespawnNoticeWebhook(
        new ServerRequest('GET', 'http://localhost/webhook/x?'.http_build_query(['key' => 'synthetic-fortress-key', 'data' => json_encode(['ckey' => 'urist', 'message' => 'New dwarf is ready.', 'region_name' => 'Boatmurdered'])])), $server, $now)->getStatusCode();
    check($notice($tdm, 1000) === 200 && count($bot->sent) === $count, 'A Civ13 respawn notice was posted');
    check($notice($fortress, 1000) === 202 && str_contains(end($bot->sent)[1], 'A new dwarf is ready at an altar in **Fortress (Boatmurdered)**'), 'Altar notice wrong: '.end($bot->sent)[1]);
    check($notice($fortress, 1200) === 202 && count($bot->sent) === $count + 1, 'Altar notices were not limited');
    check($notice($fortress, 1301) === 202 && count($bot->sent) === $count + 2, 'Altar notices stayed blocked');

    // The fortress list.
    $store = $fortRoot.'/lobby/data/fortresses';
    check(Civ13\FortressDirectory::read($fortRoot.'/lobby') === null, 'A lobby without a store has a list');
    mkdir($store, 0700, true);
    check(Civ13\FortressDirectory::describe(Civ13\FortressDirectory::read($fortRoot.'/lobby')) === 'No fortresses yet. Found one from the Fortress lobby: press Ready and choose Embark.', 'Empty list wrong');
    $record = fn (string $id, string $name, string $state, int $queue, bool $public = true, array $extra = []): array => [
        'id' => $id, 'name' => $name, 'owner' => 'urist', 'members' => ['urist', 'zon'], 'whitelist' => ['secretfriend'], 'requests' => ['asker' => 'x'],
        'public' => $public ? 1 : 0, 'state' => $state, 'slot' => 0, 'queue_number' => $queue, 'created' => '2026-12-19 10:00'] + $extra; // DM json_encode writes TRUE/FALSE as 1/0
    foreach ([
        $record('00000001', 'Zinc Hall', 'parked', 1),
        $record('00000002', 'Boatmurdered', 'running', 2),
        $record('00000003', 'Second In Line', 'queued', 9, false),
        $record('00000004', 'First In Line', 'queued', 5),
        $record('00000005', 'Starting', 'loading', 3),
    ] as $fort) {
        mkdir($store.'/'.$fort['id']);
        file_put_contents($store.'/'.$fort['id'].'/fortress.json', json_encode($fort));
    }
    mkdir($store.'/00000006');
    file_put_contents($store.'/00000006/fortress.json', '{not json');
    mkdir($store.'/notanid');
    file_put_contents($store.'/notanid/fortress.json', json_encode($record('notanid', 'Bad', 'running', 1)));
    mkdir($store.'/00000007');
    file_put_contents($store.'/00000007/fortress.json', json_encode($record('00000008', 'Wrong folder', 'running', 1)));
    file_put_contents($store.'/hosting.json', json_encode(['max_running' => 1, 'allow_private' => 1]));
    $list = Civ13\FortressDirectory::read($fortRoot.'/lobby');
    check($list['allow_private'] === true && $list['fortresses'][1]['public'] === true && $list['fortresses'][3]['public'] === false, 'BYOND 1/0 booleans are read as public and allow_private flags');
    check(array_column($list['fortresses'], 'name') === ['Boatmurdered', 'Starting', 'First In Line', 'Second In Line', 'Zinc Hall'], 'Fortress order wrong: '.json_encode(array_column($list['fortresses'], 'name')));
    $text = Civ13\FortressDirectory::describe($list);
    check(str_starts_with($text, '5 fortresses, 1 running (the host runs up to 1 at once):'), 'List heading wrong: '.$text);
    check(str_contains($text, '**First In Line**: waiting for a slot (1st in line)') && str_contains($text, '**Second In Line**: waiting for a slot (2nd in line), led by urist, 2 members, private'), 'Queue places wrong: '.$text);
    check(! str_contains($text, 'secretfriend') && ! str_contains($text, 'asker'), 'The list showed a whitelist or join request');
    check(mb_strlen(Civ13\FortressDirectory::describe($list, 200)) <= 200 && str_contains(Civ13\FortressDirectory::describe($list, 200), 'more.'), 'A long list was not cut');
    file_put_contents($store.'/hosting.json', json_encode(['max_running' => 1, 'allow_private' => 0]));
    check(Civ13\FortressDirectory::read($fortRoot.'/lobby')['allow_private'] === false, 'BYOND 0 for allow_private is read as false');
} finally {
    $remove = function (string $dir) use (&$remove): void {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') { is_dir("$dir/$entry") ? $remove("$dir/$entry") : unlink("$dir/$entry"); }
        }
        rmdir($dir);
    };
    $remove($base);
}

// TDM Battle reuses TDM's Discord role (role_name); Fortress Mode has its own (role_id).
$source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Civ13/GameServer.php');
check(str_contains($source, "\$guild->roles->get('id', \$this->roleId)") && str_contains($source, "\$guild->roles->get('name', \$this->roleName)"), 'the server role must be looked up by role_id, else role_name');
$botEntry = (string) file_get_contents(dirname(__DIR__, 2) . '/bot.php');
$botConfig = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Civ13/Config/BotConfigBuilder.php');
check(str_contains($botEntry, 'BotConfigBuilder::productionServers('), 'bot.php must load production server settings from BotConfigBuilder');
check(substr_count($botConfig . "\n" . $botEntry, "'role_name' => 'TDM'") === 1, 'TDM Battle must reuse the TDM role');
check(str_contains($botConfig . "\n" . $botEntry, "'role_id' => '1583982461757554769'"), 'Fortress Mode must use the Fortress role');

// Role ids the guild lacks fall back to a role named like the key, ignoring case; known ids are kept.
$resolved = Civ13\Civ13::fallbackRoleIds(
    ['Admin' => '1', 'Verified' => '999', 'round_start' => '', 'Missing' => '5'],
    ['1' => 'Admin', '2' => 'verified', '3' => 'Round_Start', '4' => 'Other'],
);
check($resolved === ['Admin' => '1', 'Verified' => '2', 'round_start' => '3', 'Missing' => '5'], 'role ids must fall back to role names: ' . json_encode($resolved));
// Through the bot: an empty placeholder is filled by name, and faction_ids follow a faction role that fell back.
$civ = (new ReflectionClass(Civ13\Civ13::class))->newInstanceWithoutConstructor();
$civ->logger = new Psr\Log\NullLogger();
$civ->role_ids = ['Red Faction' => '10', 'Blue Faction' => '20', 'Admin' => '1'];
$civ->unsetRoleKeys = ['Verified'];
$civ->applyRoleNames(['1' => 'Admin', '21' => 'Blue Faction', '2' => 'Verified', '10' => 'Red Faction']);
check($civ->role_ids === ['Red Faction' => '10', 'Blue Faction' => '21', 'Admin' => '1', 'Verified' => '2'], 'placeholders and missing ids must resolve by name: ' . json_encode($civ->role_ids));
check($civ->faction_ids === ['10', '21'], 'faction_ids must follow resolved faction roles: ' . json_encode($civ->faction_ids));
check(str_contains($source, "?? \$guild->roles->get('name', \$this->roleName)"), 'a server role id the guild lacks must fall back to role_name');

echo "Fortress Mode checks passed\n";
