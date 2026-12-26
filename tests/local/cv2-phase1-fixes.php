<?php

declare(strict_types=1);

require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';

use Civ13\Civ13;
use Civ13\GameServer;
use Civ13\MessageCommand\Commands\Civ14Verify;
use Civ13\MessageCommand\Commands\ListAdmins;
use Civ13\MessageCommand\Commands\ListBans;
use Civ13\Panels;
use Civ13\Polls;
use Discord\Discord;
use Discord\Parts\Channel\Message\Poll\PollCreateRequest;
use Discord\Parts\User\Member;
use Monolog\Handler\NullHandler;
use Monolog\Logger;

use function React\Promise\resolve;

function p1Check(bool $cond, string $message): void
{
    if (! $cond) {
        throw new RuntimeException($message);
    }
}

function p1Settle(\React\Promise\PromiseInterface $promise): mixed
{
    $done = false;
    $value = null;
    $error = null;
    $promise->then(
        function ($v) use (&$done, &$value): void {
            $done = true;
            $value = $v;
        },
        function ($e) use (&$done, &$error): void {
            $done = true;
            $error = $e;
        }
    );
    if (! $done) {
        throw new RuntimeException('Expected synchronous settlement in offline contract test');
    }
    if ($error !== null) {
        throw $error instanceof Throwable ? $error : new RuntimeException((string) $error);
    }

    return $value;
}

// 1. Polls: valid PollCreateRequest presets, inline custom polls, and strict Discord bounds.
$discord = (new ReflectionClass(Discord::class))->newInstanceWithoutConstructor();
$http = (new ReflectionClass(\Discord\Http\Http::class))->newInstanceWithoutConstructor();
$factory = (new ReflectionClass(\Discord\Factory\Factory::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(Discord::class, 'http'))->setValue($discord, $http);
(new ReflectionProperty(Discord::class, 'factory'))->setValue($discord, $factory);
$epoch = p1Settle(Polls::getPoll($discord, 'epoch'));
p1Check($epoch instanceof PollCreateRequest, 'Polls::getPoll must return PollCreateRequest');
$epochJson = json_encode($epoch);
p1Check(str_contains($epochJson, 'Epoch?') && str_contains($epochJson, 'Medieval'), 'Epoch preset poll missing question/answers: '.$epochJson);

$custom = p1Settle(Polls::getPoll($discord, 'Next map? | Nomads | TDM | RP | Nomads'));
p1Check($custom instanceof PollCreateRequest, 'Inline poll must return PollCreateRequest');
$customArr = json_decode(json_encode($custom), true);
p1Check(($customArr['question']['text'] ?? null) === 'Next map?' && count($customArr['answers'] ?? []) === 3, 'Inline poll should deduplicate options');

$rejected = false;
Polls::getPoll($discord, 'Only one? | Alone')->then(null, function () use (&$rejected): void {
    $rejected = true;
});
p1Check($rejected, 'Poll with fewer than 2 options must reject');

$tooLong = false;
try {
    Polls::create($discord, 'Q?', ['A', str_repeat('x', 56)], 24, false);
} catch (InvalidArgumentException) {
    $tooLong = true;
}
p1Check($tooLong, 'Poll option exceeding 55 characters must fail');

$badDuration = false;
try {
    Polls::create($discord, 'Q?', ['A', 'B'], 800, false);
} catch (InvalidArgumentException) {
    $badDuration = true;
}
p1Check($badDuration, 'Poll duration exceeding 32 days must fail');

// 2. ListAdmins & ListBans: sanitized filenames + 10-attachment cap across 25 servers.
$bot = (new ReflectionClass(Civ13::class))->newInstanceWithoutConstructor();
$bot->logger = new Logger('phase1-test', [new NullHandler()]);
$bot->discord = $discord;
$bot->enabled_gameservers = [];
for ($i = 1; $i <= 14; $i++) {
    $srv = new class() extends GameServer {
        public function __construct() {}
        public function listadmins(): string
        {
            return "# comment\nadmin1 = Admin\nadmin2 = Mod\n";
        }
        public function listbans(): string
        {
            return "PERMA;reason;ckey1\nTEMP;reason;ckey2\n";
        }
    };
    (new ReflectionProperty(GameServer::class, 'key'))->setValue($srv, "region-$i");
    (new ReflectionProperty(GameServer::class, 'name'))->setValue($srv, "Nomads (Region #$i)");
    $bot->enabled_gameservers["region-$i"] = $srv;
}

$adminsCmd = new ListAdmins($bot);
$adminsMsg = $adminsCmd->createBuilder();
$adminFiles = $adminsMsg->getFiles();
p1Check(count($adminFiles) === 10, 'ListAdmins must cap attachments at Discord limit of 10, got '.count($adminFiles));
foreach ($adminFiles as $file) {
    $fname = is_array($file) ? (string) ($file[0] ?? '') : (string) $file->filename;
    p1Check(preg_match('/^[a-zA-Z0-9._-]+_admins\.txt$/', $fname) === 1, 'Unsafe admin filename: '.$fname);
}
$adminsJson = json_encode($adminsMsg);
p1Check(str_contains($adminsJson, 'Not attached:') && ! str_contains($adminsJson, 'Nomads (Region #1)_admins.txt'), 'ListAdmins must report omitted servers and avoid raw spaces in filenames');

$bansCmd = new ListBans($bot);
$bansMsg = $bansCmd->createBuilder();
$banFiles = $bansMsg->getFiles();
p1Check(count($banFiles) === 10, 'ListBans must cap attachments at Discord limit of 10, got '.count($banFiles));
foreach ($banFiles as $file) {
    $fname = is_array($file) ? (string) ($file[0] ?? '') : (string) $file->filename;
    p1Check(preg_match('/^[a-zA-Z0-9._-]+_bans\.txt$/', $fname) === 1, 'Unsafe ban filename: '.$fname);
}

// 3. Civ14Verify: non-blocking async builder using Section+Button accessories & configured URLs.
$bot->options = ['web_address' => 'verify.example.test'];
$bot->role_ids = ['SS14 Verified' => '999888777'];
$bot->civ14_enabled_gameservers = [];
$bot->ss14verifier = new class() extends \Civ14\Verifier {
    public function __construct() {}
    public function getEndpoint(): \VerifierServer\Endpoints\SS14VerifiedEndpoint
    {
        return new class() extends \VerifierServer\Endpoints\SS14VerifiedEndpoint {
            public function __construct() {}
            public function getIndex(string $discord = '', string $ss14 = ''): string|int|false
            {
                return false;
            }
        };
    }
    public function process(string $discord_id): \React\Promise\PromiseInterface
    {
        return resolve(true);
    }
};
$bot->verifier_server = new class() extends \VerifierServer\Server {
    public function __construct() {}
    public function getSessions(): array
    {
        return [];
    }
};
$member = new class($discord) extends Member {
    public string $testId = '123456789012345678';
    public object $testRoles;
    public function __construct(Discord $discord, array $attributes = [], bool $created = false)
    {
        $this->testRoles = new class() {
            public function has(string $id): bool
            {
                return false;
            }
        };
    }
    public function __get(string $name): mixed
    {
        return match ($name) {
            'id' => $this->testId,
            'roles' => $this->testRoles,
            default => null,
        };
    }
};

$verify = new Civ14Verify($bot);
p1Check($verify->dwaOAuthUrl() === 'http://verify.example.test:16260/dwa?login', 'Civ14Verify should resolve configured web_address: '.$verify->dwaOAuthUrl());
$verifyMsg = p1Settle($verify->createBuilderAsync($member));
$verifyJson = json_encode($verifyMsg);
p1Check(str_contains($verifyJson, '"type":9') && str_contains($verifyJson, '"accessory"') && str_contains($verifyJson, 'http:\/\/verify.example.test:16260\/dwa?login'), 'Civ14Verify should pair link buttons with text via Section accessory');
p1Check(! str_contains($verifyJson, '@SS14 Verified'), 'Civ14Verify should not emit raw literal @SS14 Verified text');

// 4. Panels::readMaps(): handles both #define MAP lines and plain single-token fixture lines.
$tmp = sys_get_temp_dir().'/civ13-p1-maps-'.bin2hex(random_bytes(6));
mkdir($tmp.'/code/__defines', 0777, true);
file_put_contents($tmp.'/code/__defines/maps.dm', "// comment\n#define MAP_NOMADS \"NOMADS\"\n#define MAP_TDM \"TDM\" // inline\nTEST\n#define MAP_DUP \"NOMADS\"\n");
(new ReflectionProperty(Civ13::class, 'gitdir'))->setValue($bot, $tmp);
$panel = (new ReflectionClass(Panels::class))->newInstanceWithoutConstructor();
$panel->civ13 = $bot;
$maps = (new ReflectionMethod(Panels::class, 'readMaps'))->invoke($panel);
p1Check($maps === ['NOMADS', 'TDM', 'TEST'], 'Panels::readMaps parsed unexpected map list: '.json_encode($maps));
unlink($tmp.'/code/__defines/maps.dm');
rmdir($tmp.'/code/__defines');
rmdir($tmp.'/code');
rmdir($tmp);

// 5. CV2Poll is retired cleanly from source.
p1Check(! is_file(__DIR__.'/../../src/Civ13/MessageCommand/Commands/CV2Poll.php'), 'Broken CV2Poll.php should be removed');

echo "PASS phase 1 fixes: native PollCreateRequest, ListAdmins/ListBans caps & filenames, async Section Civ14Verify, Panels::readMaps, retired CV2Poll\n";
