<?php
declare(strict_types=1);

// Website profiles: the Show on website toggle on the character card, the public
// copy (only shown characters, no examine text), validation of received copies,
// the sealed relay and the local read endpoint. Injected storage and doubles only:
// no bot bootstrap, Discord, network or game server.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Character\WebProfiles;
use Civ13\Command\Actions\CharacterView;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\InGameVerification;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

function check(bool $ok, string $label): void { if (! $ok) { throw new RuntimeException("FAIL $label"); } }
function json(object|array $value): array { return json_decode(json_encode($value), true); }
function settle(PromiseInterface $promise): mixed
{
    $done = false; $out = null; $error = null;
    $promise->then(function ($v) use (&$out, &$done) { $out = $v; $done = true; }, function ($e) use (&$error, &$done) { $error = $e; $done = true; });
    if (! $done) { \React\EventLoop\Loop::run(); }
    if ($error) { throw $error; }
    if (! $done) { throw new LogicException('promise is still pending'); }
    return $out;
}

$facing = ['#ff0000,#00ff00', '0~512.1~256.2~256.'];
$slots = [
    1 => ['summary' => ['at' => '1795953600', 'name' => 'Aldric <b>', 'age' => 31, 'land' => 'Gaia', 'faction' => 'Rome', 'sign' => 'the Ox', 'sign_text' => 'Born under the Ox.', 'flavor' => 'Tall.', 'skills' => ['farming' => 40.0, 'strength' => 12.3], 'portrait' => null],
        'portraits' => ['south' => $facing, 'north' => $facing],
        'equipment' => [['slot' => 'head', 'name' => 'felt hat', 'text' => 'SECRET examine text']]],
    2 => ['summary' => ['at' => '1795800000', 'name' => 'Second', 'skills' => [], 'portrait' => null], 'portraits' => null, 'equipment' => null],
];

// Opt-in storage.
$savedShown = null; $savedPublic = null; $pushed = [];
$web = new WebProfiles(['examplekey' => [9, 'x', 9], '../bad' => [1]], function (array $s) use (&$savedShown) { $savedShown = $s; }, null, function (array $p) use (&$savedPublic) { $savedPublic = $p; },
    function (array $profile) use (&$pushed): PromiseInterface { $pushed[] = $profile; return resolve(true); });
check($web->shown('examplekey') === [9] && $web->ckeys() === ['examplekey'], 'saved opt-ins are cleaned on load');
check($web->toggle('examplekey', 1) === true && $web->shown('examplekey') === [1, 9] && $savedShown === ['examplekey' => [1, 9]], 'showing a character saves it');
check($web->toggle('examplekey', 9) === false && $web->shown('examplekey') === [1], 'hiding a character saves it');
check((function () use ($web) { try { $web->toggle('../x', 1); } catch (InvalidArgumentException) { return true; } return false; })(), 'a bad ckey is refused');

// The public copy.
$public = WebProfiles::publicProfile('examplekey', $slots, [1], 100);
check(count($public['characters']) === 1 && $public['characters'][0]['name'] === 'Aldric <b>' && $public['updated'] === 100, 'only shown characters are public');
check($public['characters'][0]['equipment'] === [['slot' => 'head', 'name' => 'felt hat']] && ! str_contains(json_encode($public), 'SECRET'), 'examine text never leaves the bot');
check($public['characters'][0]['skills'][0] === ['name' => 'farming', 'level' => 40.0] && $public['characters'][0]['saved_at'] === 1795953600, 'skills and save time follow the website contract');
check(WebProfiles::publicProfile('examplekey', $slots, [])['characters'] === [], 'nothing is public by default');

$profile = settle($web->publish('examplekey', $slots));
check(array_keys($profile['characters'][0]['portraits']) === ['south', 'north'] && str_starts_with(base64_decode($profile['characters'][0]['portraits']['south']), "\x89PNG"), 'portraits go out as base64 PNG');
check(count($pushed) === 1 && $pushed[0]['ckey'] === 'examplekey' && $web->get('examplekey') === $profile && isset($savedPublic['examplekey']), 'publishing keeps the copy and sends it to the main bot');
$web->toggle('examplekey', 1);
settle($web->publish('examplekey', $slots));
check($web->get('examplekey') === null && ! isset($savedPublic['examplekey']) && $pushed[1]['characters'] === [], 'hiding the last character removes the profile everywhere');

// Received copies.
$primary = new WebProfiles(null, fn () => null, null, fn () => null);
check($primary->receive($profile) && $primary->get('examplekey')['characters'][0]['name'] === 'Aldric <b>', 'the main bot keeps a valid copy');
$evil = $profile;
$evil['ckey'] = '../../etc';
check(! $primary->receive($evil) && ! $primary->receive('x') && ! $primary->receive(['ckey' => 'a']), 'junk copies are refused');
$evil = $profile;
$evil['characters'][0]['portraits']['south'] = base64_encode('<svg onload=alert(1)>');
$evil['characters'][0]['equipment'][] = ['slot' => 'nowhere', 'name' => 'x'];
$evil['characters'][0]['skills'][] = ['name' => '<script>', 'level' => 1];
$evil['characters'][0]['ip'] = '1.2.3.4';
$evil['characters'][] = ['slot' => 3];
check($primary->receive($evil), 'a copy with bad parts still loads');
$kept = $primary->get('examplekey');
check(! isset($kept['characters'][0]['portraits']['south']) && count($kept['characters'][0]['equipment']) === 1 && count($kept['characters'][0]['skills']) === 2 && ! isset($kept['characters'][0]['ip']) && count($kept['characters']) === 1, 'bad portraits, slots, skills, unknown fields and nameless characters are dropped');

// The sealed relay carries a full profile and refuses tampering.
$secret = 'test-secret';
$profile['characters'][0]['flavor'] = str_repeat('Tall and broad. ', 300); // a long sheet, as real ones are with portraits
$sealed = InGameVerification::seal($secret, 'web_profile', $profile);
check(strlen($sealed) > 4096, 'a profile with portraits is larger than a verification message');
check(InGameVerification::open($secret, 'web_profile', $sealed) === null, 'the default size cap still applies to verification');
$opened = InGameVerification::open($secret, 'web_profile', $sealed, null, null, 1048576, 8);
check($opened !== null && $opened['payload']['characters'][0]['name'] === 'Aldric <b>', 'the relay opens with its larger cap');
check(InGameVerification::open($secret, 'request', $sealed, null, null, 1048576, 8) === null && InGameVerification::open('other', 'web_profile', $sealed, null, null, 1048576, 8) === null, 'another direction or key is refused');

// The card's button.
$shownWeb = new WebProfiles(null, fn () => null, null, fn () => null);
$view = new CharacterView(fn (string $id): array => ['ckey' => 'examplekey', 'slots' => $slots], $shownWeb);
$card = json_encode(json(settle($view->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, [], null, null)))->toMessage()));
check(str_contains($card, 'Show on website') && str_contains($card, CustomId::act('character.view', 'w1')), 'the owner sees Show on website');
$card = json_encode(json(settle($view->run(new Invocation(Invocation::SOURCE_HUB, '7', null, ['value' => 'w1'], null, null)))->toMessage()), JSON_UNESCAPED_SLASHES);
check($shownWeb->shown('examplekey') === [1] && str_contains($card, 'Hide from website') && str_contains($card, 'civ13.com/profile/examplekey'), 'pressing it shows the character and says where');
settle(resolve(null)); \React\EventLoop\Loop::run();
check($shownWeb->get('examplekey') !== null, 'the shown character is published at once');
$shared = json_encode(json(settle($view->run(new Invocation(Invocation::SOURCE_SHARE, '7', null, ['value' => 'w1'], null, null)))->toMessage()));
check($shownWeb->shown('examplekey') === [1] && ! str_contains($shared, 'website'), 'a shared card can neither toggle nor show the button');
$plain = new CharacterView(fn (string $id): array => ['ckey' => 'examplekey', 'slots' => $slots]);
check(! str_contains(json_encode(json(settle($plain->run(new Invocation(Invocation::SOURCE_SLASH, '7', null, [], null, null)))->toMessage())), 'website'), 'no button on bots without website profiles');

echo "PASS web profiles: opt-in toggle, public copy, validation, sealed relay and card button\n";
