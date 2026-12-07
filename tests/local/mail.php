<?php
declare(strict_types=1);

// Letters from Discord: gathering writers across awake lands, choosing the
// writer, the /civ mail cards, sending, autocomplete and privacy. Temporary
// files and an injected socket double only: no bot bootstrap, Discord,
// network or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\Actions\MailSend;
use Civ13\Command\Actions\MailView;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\World\AgentBridge;
use Civ13\World\AiJobs;
use Civ13\World\Mail;
use Civ13\World\Notices;
use Civ13\World\WorkBoards;
use Civ13\World\WorldStatus;
use React\EventLoop\Loop;

use function React\Promise\resolve;

require __DIR__.'/fixtures/bridge-doubles.php';

$root = sys_get_temp_dir().'/civ-mail-'.bin2hex(random_bytes(4));
mkdir($root, 0777, true);
file_put_contents("$root/".AgentBridge::TOKEN_FILE, str_repeat('ef', 24)."\n");
$region = fn (string $name, string $state, int $port) => ['state' => $state, 'kind' => 'SURFACE', 'name' => $name, 'port' => $port];
file_put_contents("$root/".WorldStatus::FILE, json_encode(['schema' => 1, 'sampled_at' => time() - 5, 'status' => ['mainland' => 'gaia', 'regions' => [
    'gaia' => $region('Gaia', 'awake', 42001), 'europe' => $region('Europe', 'awake', 42002), 'asia' => $region('Asia', 'awake', 42003),
]]]));

$me = '111111111111111111';
$sent = [];
$gaiaRow = ['slot' => 1, 'name' => 'Ada <b>Reeve</b>', 'faction' => 'Eagles', 'board' => true, 'members' => ['Bo Tanner', 'Cy *Smith*'],
    'letters' => [['id' => 4, 'from' => 'Bo Tanner', 'text' => "Meet at the mill.\nBring **axes** @everyone"]], 'on_the_way' => 2];
$connector = new FakeConnector();
$connector->ports[42001] = function (array $q) use ($me, &$gaiaRow, &$sent) {
    if ($q['action'] === 'mail_send') {
        if ($q['args']['to'] === 'Nobody') {
            return json_encode(['ok' => false, 'error' => 'refused', 'detail' => 'No member of Eagles by that name lives in this land.']);
        }
        $sent[] = $q['args'];
        return json_encode(['ok' => true, 'result' => ['to' => 'Bo Tanner', 'minutes' => 30]]);
    }
    return json_encode(['ok' => true, 'result' => ['delay' => 30, 'characters' => $q['args']['discord'] === $me ? [$gaiaRow, ['slot' => 3, 'board' => false, 'faction' => null]] : []]]);
};
$connector->ports[42002] = fn (array $q) => json_encode(['ok' => true, 'result' => ['delay' => 30, 'characters' => $q['args']['discord'] === $me
    ? [['slot' => 2, 'name' => 'Dee', 'faction' => 'Wolves', 'board' => true, 'members' => ['Eve Finch'], 'letters' => [], 'on_the_way' => 0]] : []]]);
// Asia never answers: its port is missing from the double.
$bridge = new AgentBridge(Loop::get(), $connector, fn () => resolve($root), 1.0);
$mail = new Mail($bridge);

// Gathering.
$found = settle($mail->load($me));
check(array_column($found['writers'], 'slot') === [1, 2] && $found['writers'][0]['land'] === 'Gaia' && $found['delay'] === 30, 'writers come from every awake land with a board');
check($found['unreachable'] === ['Asia'], 'a silent land is named');
$junk = Mail::collect(['gaia' => ['name' => 'Gaia', 'port' => 1]], ['gaia' => ['ok' => true, 'result' => ['characters' => [
    ['slot' => 7, 'board' => true, 'faction' => 'X'], ['slot' => 1, 'board' => true, 'faction' => 'X', 'members' => [5, '', 'Ok'], 'letters' => [['id' => '1', 'from' => 'x', 'text' => 'y']], 'on_the_way' => -3],
]]]]);
check(count($junk['writers']) === 1 && $junk['writers'][0]['members'] === ['Ok'] && $junk['writers'][0]['letters'] === [] && $junk['writers'][0]['on_the_way'] === 0, 'malformed rows, names and letters are dropped');

// Choosing the writer.
check(Mail::pick($found['writers'], null, 'eve finch')[0]['slot'] === 2, 'the one writer who knows the addressee writes');
check(Mail::pick($found['writers'], 1, 'Eve Finch')[0]['slot'] === 1, 'an explicit slot is used as given; the game checks the name');
check(Mail::pick($found['writers'], 4, 'Bo')[0] === null, 'a slot with no board is refused');
$twice = $found['writers'];
$twice[1]['members'][] = 'Bo Tanner';
check(str_contains(Mail::pick($twice, null, 'Bo Tanner')[1], 'Choose which one'), 'two possible writers are never guessed between');
check(Mail::pick([$found['writers'][0]], null, 'Anyone')[0]['slot'] === 1, 'a single writer always writes');

// The card.
$slash = fn (array $args = []) => new Invocation(Invocation::SOURCE_SLASH, $me, null, $args);
$view = new MailView($mail);
$card = text(settle($view->run($slash())));
check(str_contains($card, 'Ada \\\\<b\\\\>Reeve\\\\</b\\\\> · Eagles · Gaia') && ! str_contains($card, '<b>'), 'each writer is named, escaped');
check(str_contains($card, '**From Bo Tanner**') && str_contains($card, '> Meet at the mill.\\n> Bring \\\\*\\\\*axes') && ! str_contains($card, '@everyone'), 'letters keep their lines and lose formatting and mentions');
check(str_contains($card, '2 of your letters are on the way') && str_contains($card, 'Can write to: Bo Tanner, Cy \\\\*Smith\\\\*'), 'letters on the way and members are listed');
check(str_contains($card, 'about 30 minutes') && str_contains($card, "Couldn't read letters from Asia") && str_contains($card, CustomId::run(MailSend::KEY)), 'travel time, silent lands and the Write button are shown');
$nobody = text(settle($view->run(new Invocation(Invocation::SOURCE_SLASH, '222222222222222222', null))));
check(str_contains($nobody, 'belongs to a faction with a work board') && ! str_contains($nobody, CustomId::run(MailSend::KEY)), 'someone with no board gets an explanation and no Write button');
foreach ([Invocation::SOURCE_PREFIX, Invocation::SOURCE_SHARE] as $source) {
    $before = count($connector->requests);
    check(str_contains(text(settle($view->run(new Invocation($source, $me, null)))), 'private') && count($connector->requests) === $before, "a $source reply never reads letters");
    check(str_contains(text(settle((new MailSend($mail))->run(new Invocation($source, $me, null, ['to' => 'Bo Tanner', 'letter' => 'Hi'])))), 'private') && count($connector->requests) === $before, "a $source reply never sends a letter");
}

// Sending.
$send = new MailSend($mail);
check(count($send->params()) <= 5 && $send->params()[1]->maxLength === Mail::TEXT, 'the letter form fits one modal with a long text field');
$done = text(settle($send->run($slash(['to' => ' Bo Tanner ', 'letter' => "Line one\nLine two", 'from' => 1]))));
check($sent === [['discord' => $me, 'slot' => 1, 'to' => 'Bo Tanner', 'text' => "Line one\nLine two"]], 'the letter goes to the chosen writer\'s land with exact arguments');
check(str_contains($done, 'sent a letter to Bo Tanner. It arrives in about 30 minutes.') && str_contains($done, '## Letters'), 'a sent letter is confirmed on a refreshed card');
check(str_contains(text(settle($send->run($slash(['to' => 'Nobody', 'letter' => 'Hi', 'from' => 1])))), 'The board refused: No member of Eagles'), "the board's reason is shown");
check(str_contains(text(settle($send->run($slash(['to' => 'Bo Tanner', 'letter' => str_repeat('x', Mail::TEXT + 1)])))), 'up to 1000') && count($sent) === 1, 'an overlong letter never reaches the game');
check(str_contains(text(settle($send->run($slash(['to' => 'Bo Tanner', 'letter' => 'Hi', 'from' => 9])))), 'Name a member') && count($sent) === 1, 'a bad slot never reaches the game');
$sends = fn () => count(array_filter($connector->requests, fn (array $r) => $r['action'] === 'mail_send'));
$before = $sends();
$silentLand = text(settle($send->run($slash(['to' => 'Eve Finch', 'letter' => 'Hi']))));
check(str_contains($silentLand, "Couldn't read letters from Asia") && str_contains($silentLand, 'choose one in `from`') && $sends() === $before, 'a writer is never guessed while a land is silent');

// Failed sends never claim success.
$gaiaAnswer = $connector->ports[42001];
foreach (['forbidden' => "can't take letters from Discord yet", 'unknown_action' => "can't take letters from Discord yet", 'unauthorized' => "can't take letters from Discord yet"] as $code => $expected) {
    $connector->ports[42001] = fn (array $q) => $q['action'] === 'mail_send' ? json_encode(['ok' => false, 'error' => $code, 'detail' => 'x']) : $gaiaAnswer($q);
    $reply = text(settle($send->run($slash(['to' => 'Bo Tanner', 'letter' => 'Hi', 'from' => 1]))));
    check(str_contains($reply, $expected) && ! str_contains($reply, 'sent a letter'), "a $code send says the land can't take letters");
}
$connector->ports[42001] = fn (array $q) => $q['action'] === 'mail_send' ? null : $gaiaAnswer($q); // the send is lost in transit
$lost = text(settle($send->run($slash(['to' => 'Bo Tanner', 'letter' => 'Hi', 'from' => 1]))));
check(str_contains($lost, 'may or may not have gone') && ! str_contains($lost, 'sent a letter'), 'a lost send says it may or may not have gone');
$connector->ports[42001] = $gaiaAnswer;
check(count($sent) === 1, 'no failed send was recorded as sent');

// A land without Discord letters yet is not a silent land.
$connector->ports[42003] = fn (array $q) => json_encode(['ok' => false, 'error' => 'unknown_action', 'detail' => 'Use the discover action for the catalog.']);
$found = settle($mail->load($me));
check($found['unreachable'] === [] && $found['unsupported'] === ['Asia'], 'an older land is told apart from a silent one');
$card = text(settle($view->run($slash())));
check(str_contains($card, "Letters from Discord aren't available in Asia yet") && ! str_contains($card, "Couldn't read letters from Asia"), 'the card says letters are not available there yet');
$connector->ports[42003] = fn (array $q) => json_encode(['ok' => false, 'error' => 'failed', 'detail' => 'runtime error']);
$failed = settle($mail->load($me));
check($failed['unreachable'] === ['Asia'] && $failed['unsupported'] === [] && str_contains(text(settle($view->run($slash()))), "Couldn't read letters from Asia"), 'a land that answers with an error is named as unreadable, not as silent');
$unconfigured = Mail::collect(['asia' => ['name' => 'Asia', 'port' => 1]], ['asia' => ['ok' => false, 'error' => new Civ13\World\AgentBridgeError('unconfigured', 'x')]]);
check($unconfigured['unsupported'] === ['Asia'], 'a bot without the bridge set up lists the land as not having Discord letters');
$connector->ports[42003] = fn (array $q) => json_encode(['ok' => false, 'error' => 'unknown_action', 'detail' => 'x']);
$long = implode("\n", array_map(fn ($i) => "Line $i", range(1, 25)));
$gaiaRow['letters'] = [['id' => 5, 'from' => 'Bo Tanner', 'text' => $long]];
check(str_contains(text(settle($view->run($slash()))), '> Line 25'), 'a letter with many short lines is shown whole');
$connector->ports[42002] = fn (array $q) => json_encode(['ok' => true, 'result' => ['characters' => [['slot' => 2, 'name' => 'Dee', 'faction' => 'Wolves', 'board' => true, 'members' => ['Bo Tanner']]]]]);
check(str_contains(text(settle($send->run($slash(['to' => 'Bo Tanner', 'letter' => 'Hi'])))), 'Choose which one') && count($sent) === 1, 'an ambiguous writer is asked for');

// Autocomplete.
$to = settle(resolve($send->complete('to', 'bo', $me)));
check(array_column($to, 'value') === ['Bo Tanner'] && str_contains($to[0]['name'], 'Eagles'), 'the to field suggests fellow members once each');
$from = settle(resolve($send->complete('from', '', $me)));
check(array_column($from, 'value') === [1, 2] && str_contains($from[0]['name'], 'Gaia'), 'the from field suggests characters who can write');
check($send->complete('letter', '', $me) === [], 'the letter field suggests nothing');

// Notices and registration.
check(isset(Notices::KINDS['letter']), 'a letter arrival is a notice kind');
check(in_array('mail_list', AgentBridge::ACTIONS, true) && in_array('mail_send', AgentBridge::ACTIONS, true), 'the bridge may send the mail actions');
$notices = new Notices([], fn () => null, fn () => [], fn () => resolve(null));
$service = new CommandService(fn () => true, ['status' => fn () => null, 'lookup' => fn () => null, 'characters' => fn () => resolve([]), 'world' => fn () => resolve(null),
    'boards' => new WorkBoards($bridge), 'ai' => new AiJobs($bridge), 'notices' => $notices, 'mail' => $mail]);
$schema = $service->registry->schema(Registry::ROOT);
$group = array_values(array_filter($schema['options'], fn (array $o) => $o['name'] === 'mail'))[0] ?? null;
check($group !== null && array_column($group['options'], 'name') === ['view', 'send'], '/civ mail view and send are registered');
check(Registry::schemaSize($schema) < Registry::SCHEMA_BUDGET, 'the full /civ schema stays within budget: '.Registry::schemaSize($schema));

array_map('unlink', glob("$root/*") ?: []);
@rmdir($root);
echo "mail: ok\n";
