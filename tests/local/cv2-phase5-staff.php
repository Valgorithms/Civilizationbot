<?php

declare(strict_types=1);

require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';

use Civ13\Civ13;
use Civ13\Command\Actions\Ask;
use Civ13\Command\Actions\DiscordPlay;
use Civ13\Command\Actions\StaffLists;
use Civ13\Command\Actions\StaffLogs;
use Civ13\Command\Actions\StaffLook;
use Civ13\Command\Actions\StaffPanel;
use Civ13\Command\Actions\StaffPlayer;
use Civ13\Command\Actions\StaffPoll;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Civ13\GameServer;
use Civ13\HttpServiceManager;
use Civ13\MessageCommand\Commands\BotStats;
use Civ13\MessageCommand\Commands\ListRounds;
use Civ13\MessageCommand\Commands\NewMembers;
use Civ13\MessageCommand\Commands\Tests;
use Civ13\Tickets;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Helpers\Collection;
use Discord\Parts\Channel\Message;
use Discord\Parts\Channel\Message\Poll\PollCreateRequest;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\User\Member;
use Discord\Stats;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (! (error_reporting() & $severity)) {
        return true;
    }
    throw new ErrorException($message, 0, $severity, $file, $line);
}, E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);

$p5Checks = 0;

function p5Check(bool $ok, string $msg): void
{
    global $p5Checks;
    ++$p5Checks;
    if (! $ok) {
        throw new RuntimeException('FAIL: '.$msg);
    }
}

function p5Settle(PromiseInterface $p): mixed
{
    $done = false;
    $val = null;
    $err = null;
    $p->then(
        function ($v) use (&$done, &$val): void {
            $done = true;
            $val = $v;
        },
        function ($e) use (&$done, &$err): void {
            $done = true;
            $err = $e;
        }
    );
    if (! $done) {
        throw new RuntimeException('Expected synchronous settlement');
    }
    if ($err !== null) {
        throw $err instanceof Throwable ? $err : new RuntimeException((string) $err);
    }

    return $val;
}

function p5OfflineDiscord(): Discord
{
    $discord = (new ReflectionClass(Discord::class))->newInstanceWithoutConstructor();
    $http = (new ReflectionClass(\Discord\Http\Http::class))->newInstanceWithoutConstructor();
    $factory = (new ReflectionClass(\Discord\Factory\Factory::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(Discord::class, 'http'))->setValue($discord, $http);
    (new ReflectionProperty(Discord::class, 'factory'))->setValue($discord, $factory);

    return $discord;
}

$discord = p5OfflineDiscord();

// =========================================================================
// 1. StaffPoll & Reply::poll()
// =========================================================================
$pollAction = new StaffPoll(static fn (): Discord => $discord);

// 1a. Preset poll produces native PollCreateRequest with NO IS_COMPONENTS_V2 flag.
$presetReply = p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, [
    'preset' => 'epoch',
    'hours' => 6,
    'multiselect' => 'yes',
])));
$presetMsg = $presetReply->toMessage();
p5Check($presetReply->isLegacy(), 'Reply::poll must be delivered on the non-V2 legacy path');
p5Check($presetMsg->getPoll() instanceof PollCreateRequest, 'StaffPoll preset must attach PollCreateRequest');
p5Check(($presetMsg->getFlags() & 32768) === 0, 'Native poll message MUST NOT set IS_COMPONENTS_V2 flag');
$presetJson = json_decode((string) json_encode($presetMsg), true);
p5Check(($presetJson['poll']['question']['text'] ?? null) === 'Epoch?' && ($presetJson['poll']['duration'] ?? null) === 6 && ($presetJson['poll']['allow_multiselect'] ?? null) === true, 'Preset poll must honor duration & multiselect overrides');
p5Check(! isset($presetJson['flags']) || (($presetJson['flags'] & 32768) === 0), 'Serialized poll payload must not carry IS_COMPONENTS_V2');

// 1b. Custom pipe-separated and newline-separated polls.
$pipeReply = p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, [
    'question' => 'Next map?',
    'options' => 'Nomads | TDM | RP',
    'hours' => 12,
    'multiselect' => 'no',
])));
$pipeArr = json_decode((string) json_encode($pipeReply->toMessage()), true);
p5Check(($pipeArr['poll']['question']['text'] ?? null) === 'Next map?' && count($pipeArr['poll']['answers'] ?? []) === 3 && ($pipeArr['poll']['duration'] ?? null) === 12, 'Pipe-separated custom poll failed');

$nlReply = p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, [
    'question' => 'Best faction?',
    'options' => "Rome\nCarthage\r\nPersia\nRome",
])));
$nlArr = json_decode((string) json_encode($nlReply->toMessage()), true);
p5Check(count($nlArr['poll']['answers'] ?? []) === 3 && ($nlArr['poll']['duration'] ?? null) === 24, 'Newline-separated custom poll should deduplicate and default to 24h');

// 1c. Bounds & missing field validation.
p5Check(p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, ['question' => 'Q?', 'options' => 'OnlyOne'])))->isError(), 'Poll with <2 options must error');
p5Check(p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, ['question' => 'Q?', 'options' => 'A|B', 'hours' => 769])))->isError(), 'Poll duration >768h must error');
p5Check(p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, ['question' => 'Q?', 'options' => 'A|B', 'hours' => 0])))->isError(), 'Poll duration <1h must error');
p5Check(p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, ['question' => 'Q?', 'options' => 'A|'.str_repeat('x', 56)])))->isError(), 'Poll option >55 chars must error');
p5Check(p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, ['question' => 'Q?'])))->isError(), 'Question without options must error');

// 1d. Bare call renders CV2 preset launcher with Section + Button accessories + Custom poll modal opener.
$launcher = p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, [])));
$launcherJson = (string) json_encode($launcher->toMessage(), JSON_UNESCAPED_SLASHES);
p5Check(! $launcher->isLegacy() && str_contains($launcherJson, '"type":9'), 'Preset launcher must use CV2 Section accessories');
foreach (['version', 'gamemode', 'epoch', 'research', 'mapswap'] as $slug) {
    p5Check(str_contains($launcherJson, CustomId::share(StaffPoll::KEY, "p_{$slug}")), "Launcher missing one-click button for preset {$slug}");
}
p5Check(str_contains($launcherJson, CustomId::open(StaffPoll::KEY, 'custom')), 'Launcher missing Custom poll modal button');

// 1e. Clicking one-click preset button returns native PollCreateRequest.
$clickPreset = p5Settle($pollAction->run(new Invocation(Invocation::SOURCE_SHARE, '1', null, ['value' => 'p_mapswap'])));
p5Check($clickPreset->toMessage()->getPoll() instanceof PollCreateRequest && ($clickPreset->toMessage()->getFlags() & 32768) === 0, 'One-click preset button must deliver native poll without V2 flag');

// 1f. Router modal submit for custom poll sends poll publicly (ephemeral=false).
$pollSvc = new CommandService(static fn ($m, array $ranks): bool => true, ['staff_poll' => static fn (): Discord => $discord]);
$modalSubmit = new class($discord) extends Interaction {
    public array $props = [];
    public array $calls = [];
    public function __construct(Discord $discord, array $attributes = [], bool $created = false) {}
    public function __isset(string $name): bool { return isset($this->props[$name]); }
    public function __get(string $name) { return $this->props[$name] ?? null; }
    public function getRawAttributes(): array { return []; }
    public function acknowledge(): PromiseInterface { $this->calls[] = ['ack']; return resolve(null); }
    public function acknowledgeWithResponse(bool $ephemeral = false): PromiseInterface { $this->calls[] = ['ackResponse', $ephemeral]; return resolve(null); }
    public function updateOriginalResponse(MessageBuilder $builder): PromiseInterface { $this->calls[] = ['edit', json_decode((string) json_encode($builder), true)]; return resolve(null); }
    public function sendFollowUpMessage(MessageBuilder $builder, bool $ephemeral = false): PromiseInterface { $this->calls[] = ['followup', json_decode((string) json_encode($builder), true), $ephemeral]; return resolve(null); }
};
$staffMember = (new ReflectionClass(Member::class))->newInstanceWithoutConstructor();
$modalSubmit->props = [
    'type' => Interaction::TYPE_MODAL_SUBMIT,
    'member' => $staffMember,
    'user' => (object) ['id' => '99'],
    'message' => (object) ['flags' => 64],
    'data' => (object) [
        'custom_id' => CustomId::form(StaffPoll::KEY, 'custom'),
        'components' => [
            (object) ['component' => (object) ['custom_id' => 'question', 'value' => 'Map vote?']],
            (object) ['component' => (object) ['custom_id' => 'options', 'value' => 'Gaia | Europe']],
            (object) ['component' => (object) ['custom_id' => 'hours', 'value' => '4']],
        ],
    ],
];
p5Settle($pollSvc->router->handle($modalSubmit));
p5Check(
    $modalSubmit->calls[0] === ['ackResponse', true]
        && $modalSubmit->calls[1][0] === 'edit'
        && $modalSubmit->calls[2][0] === 'followup'
        && $modalSubmit->calls[2][2] === false
        && isset($modalSubmit->calls[2][1]['poll'])
        && ! isset($modalSubmit->calls[2][1]['flags']),
    'Modal submit must acknowledge ephemerally, confirm, and deliver native poll publicly without IS_COMPONENTS_V2'
);

// =========================================================================
// 2. StaffPlayer (tabs + accents + two-step moderation confirmations)
// =========================================================================
$playerState = [
    'alice' => [
        'ckey' => 'alice',
        'ckeys' => ['alice', 'alicealt'],
        'discords' => ['100000000000000001'],
        'ips' => ['203.0.113.10'],
        'cids' => ['99887766'],
        'regions' => ['US'],
        'verified' => true,
        'verification_unavailable' => false,
        'banned' => true,
        'altbanned' => false,
        'permitted' => false,
        'paroled' => false,
        'age' => '2020-05-01',
        'ages' => ['alice' => '2020-05-01', 'alicealt' => '2022-01-15'],
        'avatar_url' => 'https://cdn.discordapp.com/avatars/100/abc.png',
        'bans' => [
            ['server' => 'Persistence', 'type' => 'PERMA', 'admin' => 'ModOne', 'date' => '2026-12-01', 'duration' => 'Permanent', 'reason' => 'Griefing'],
        ],
        'rounds' => ['Persistence' => 14, 'TDM' => 3],
    ],
    'bob' => [
        'ckey' => 'bob',
        'ckeys' => ['bob'],
        'discords' => [],
        'ips' => [],
        'cids' => [],
        'regions' => [],
        'verified' => false,
        'verification_unavailable' => false,
        'banned' => false,
        'altbanned' => false,
        'permitted' => false,
        'paroled' => false,
        'age' => null,
        'avatar_url' => null,
        'bans' => [],
        'rounds' => [],
    ],
    'superlongckeynameexceeding24chars' => [
        'ckey' => 'superlongckeynameexceeding24chars',
        'ckeys' => ['superlongckeynameexceeding24chars'],
        'discords' => [],
        'ips' => [],
        'cids' => [],
        'regions' => [],
        'verified' => false,
        'verification_unavailable' => false,
        'banned' => false,
        'altbanned' => true,
        'permitted' => false,
        'paroled' => false,
        'age' => null,
        'avatar_url' => null,
        'bans' => [],
        'rounds' => [],
    ],
];
$centcomMode = 'small';
$playerCalls = [];

$playerAction = new StaffPlayer([
    'inspect' => static function (string $query) use (&$playerState): ?array {
        return $playerState[strtolower($query)] ?? null;
    },
    'centcom' => static function (string $ckey) use (&$centcomMode, &$playerCalls): array {
        $playerCalls[] = ['centcom', $ckey];
        if ($centcomMode === 'large') {
            $entries = [];
            for ($i = 1; $i <= 35; $i++) {
                $entries[] = ['server' => "Server {$i}", 'reason' => str_repeat('Reason text ', 12)."#{$i}", 'bannedOn' => '2026-01-01', 'expires' => 'Never', 'active' => true];
            }

            return ['status' => 'ok', 'entries' => $entries, 'raw' => json_encode($entries)];
        }

        return [
            'status' => 'ok',
            'entries' => [['server' => 'OtherSS13', 'reason' => 'Metagaming', 'bannedOn' => '2025-11-01', 'expires' => '2025-12-01', 'active' => false]],
            'raw' => '[{"server":"OtherSS13"}]',
        ];
    },
    'toggle_parole' => static function (string $ckey, string $staffId, bool $enable) use (&$playerState, &$playerCalls): string {
        $playerCalls[] = ['parole', $ckey, $staffId, $enable];
        $playerState[$ckey]['paroled'] = $enable;

        return $enable ? "Paroled {$ckey}." : "Released {$ckey}.";
    },
    'toggle_permit' => static function (string $ckey, bool $enable) use (&$playerState, &$playerCalls): string {
        $playerCalls[] = ['permit', $ckey, $enable];
        $playerState[$ckey]['permitted'] = $enable;

        return $enable ? "Permitted {$ckey}." : "Revoked {$ckey}.";
    },
    'unban' => static function (string $ckey, string $staffName) use (&$playerState, &$playerCalls): PromiseInterface {
        $playerCalls[] = ['unban', $ckey, $staffName];
        $playerState[$ckey]['banned'] = false;
        $playerState[$ckey]['bans'] = [];

        return resolve(null);
    },
]);

// 2a. Overview tab: red accent for banned, Thumbnail accessory, linked ckeys with ages, no CentCom query yet.
$ov = p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_SLASH, '50', null, ['query' => 'alice'])));
$ovJson = (string) json_encode($ov->toMessage(), JSON_UNESCAPED_SLASHES);
$ovArr = json_decode($ovJson, true);
p5Check(($ovArr['components'][0]['accent_color'] ?? null) === StaffPlayer::ACCENT_BANNED, 'Banned player dossier should use red accent');
p5Check(str_contains($ovJson, '"type":11') && str_contains($ovJson, 'https://cdn.discordapp.com/avatars/100/abc.png'), 'Dossier with avatar should render Section + Thumbnail accessory');
p5Check(str_contains($ovJson, 'alicealt') && str_contains($ovJson, '2020-05-01') && $playerCalls === [], 'Overview should list ckeys/ages without eagerly querying CentCom');

// 2b. Clean player without avatar uses Section + Refresh button accessory and green accent.
$clean = p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_SLASH, '50', null, ['query' => 'bob'])));
$cleanArr = json_decode((string) json_encode($clean->toMessage()), true);
p5Check(($cleanArr['components'][0]['accent_color'] ?? null) === StaffPlayer::ACCENT_CLEAN, 'Clean player should use green accent');
p5Check(($cleanArr['components'][0]['components'][0]['type'] ?? null) === 9 && ($cleanArr['components'][0]['components'][0]['accessory']['label'] ?? null) === 'Refresh', 'Avatar-less dossier should use Section + Refresh button');

// 2c. Tabs: Bans, CentCom (inline vs >3,000-char JSON attachment), Rounds, IDs.
$bansTab = (string) json_encode(p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'b_alice'])))->toMessage());
p5Check(str_contains($bansTab, 'Griefing') && str_contains($bansTab, 'ModOne'), 'Bans tab missing ban details');

$ccSmall = p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'c_alice'])));
p5Check($ccSmall->files() === [] && str_contains((string) json_encode($ccSmall->toMessage()), 'OtherSS13'), 'Small CentCom result should render cleanly inline with no JSON attachment');

$centcomMode = 'large';
$ccLarge = p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'c_alice'])));
$ccLargeJson = (string) json_encode($ccLarge->toMessage(), JSON_UNESCAPED_SLASHES);
p5Check(isset($ccLarge->files()['alice_centcom.json']) && str_contains($ccLargeJson, 'attachment://alice_centcom.json') && ! str_contains($ccLargeJson, 'attachment://attachment://'), 'Large CentCom result should attach .json with single attachment:// prefix');

$roundsTab = (string) json_encode(p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'r_alice'])))->toMessage());
p5Check(str_contains($roundsTab, 'Persistence') && str_contains($roundsTab, '**Total:** 17 rounds'), 'Rounds tab missing server counts or total');

$idsTab = (string) json_encode(p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'i_alice'])))->toMessage());
p5Check(str_contains($idsTab, '203.0.113.10') && str_contains($idsTab, '99887766'), 'IDs tab missing IPs/CIDs');
p5Check(p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_SHARE, '50', null, ['value' => 'i_alice'])))->isError(), 'IDs/dossier must refuse public share source');

// 2d. Two-step moderation confirmations (Parole, Permit, Unban): ZERO side effects on confirm step.
$callsBefore = count($playerCalls);
$cp = p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'cp_alice'])));
p5Check(count($playerCalls) === $callsBefore && str_contains((string) json_encode($cp->toMessage()), CustomId::act(StaffPlayer::KEY, 'xp_alice')), 'Parole confirm must have zero side effects');
p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'xp_alice'])));
p5Check($playerState['alice']['paroled'] === true && end($playerCalls)[0] === 'parole', 'Parole execute did not run');

$callsBefore = count($playerCalls);
$cm = p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'cm_alice'])));
p5Check(count($playerCalls) === $callsBefore && str_contains((string) json_encode($cm->toMessage()), CustomId::act(StaffPlayer::KEY, 'xm_alice')), 'Permit confirm must have zero side effects');
p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'xm_alice'])));
p5Check($playerState['alice']['permitted'] === true && end($playerCalls)[0] === 'permit', 'Permit execute did not run');

$callsBefore = count($playerCalls);
$cu = p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'cu_alice'])));
p5Check(count($playerCalls) === $callsBefore && str_contains((string) json_encode($cu->toMessage()), CustomId::act(StaffPlayer::KEY, 'xu_alice')), 'Unban confirm must have zero side effects');
p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_HUB, '50', null, ['value' => 'xu_alice'])));
p5Check($playerState['alice']['banned'] === false && end($playerCalls)[0] === 'unban', 'Unban execute did not run');

// 2e. Over-long ckey (>24 chars) degrades gracefully without throwing & uses amber accent for altbanned.
$longCard = p5Settle($playerAction->run(new Invocation(Invocation::SOURCE_SLASH, '50', null, ['query' => 'superlongckeynameexceeding24chars'])));
$longArr = json_decode((string) json_encode($longCard->toMessage()), true);
p5Check(($longArr['components'][0]['accent_color'] ?? null) === StaffPlayer::ACCENT_WARN, 'Alt-banned player should use amber accent');

// =========================================================================
// 3. StaffLogs (navigation, pagination, traversal guard, tail + File)
// =========================================================================
$manyFiles = array_map(static fn (int $i): string => sprintf('round_%02d.log', $i), range(1, 30));
$readCalls = [];
$bigLog = str_repeat("INFO line with ```ticks``` inside\n", 120).'FINAL_MARKER_LINE';
$logsAction = new StaffLogs([
    'servers' => static fn (): array => [
        ['key' => 'gaia', 'name' => 'Gaia'],
        ['key' => 'tdm', 'name' => 'TDM'],
    ],
    'list' => static function (string $srv, array $segments) use ($manyFiles): array {
        if ($srv !== 'gaia') {
            return ['dirs' => [], 'files' => []];
        }
        if ($segments === []) {
            return ['dirs' => ['2026'], 'files' => ['root.log']];
        }
        if ($segments === ['2026']) {
            return ['dirs' => ['12'], 'files' => $manyFiles];
        }
        if ($segments === ['2026', '12']) {
            return ['dirs' => [], 'files' => ['round 42 (final).log']];
        }

        return ['dirs' => [], 'files' => []];
    },
    'read_file' => static function (string $srv, array $segments) use (&$readCalls, $bigLog): ?array {
        $readCalls[] = [$srv, $segments];
        if ($srv === 'gaia' && $segments === ['2026', '12', 'round 42 (final).log']) {
            return ['name' => 'round 42 (final).log', 'bytes' => $bigLog];
        }

        return null;
    },
]);

// 3a. Server picker.
$logRoot = p5Settle($logsAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, [])));
$logRootArr = json_decode((string) json_encode($logRoot->toMessage()), true);
p5Check(($logRootArr['components'][1]['components'][0]['options'][0]['value'] ?? null) === 's_0_0', 'Log root must render numeric-indexed server select');

// 3b. Folder navigation & pagination (>25 entries).
$dir2026Page0 = json_decode((string) json_encode(p5Settle($logsAction->run(new Invocation(Invocation::SOURCE_HUB, '1', null, ['value' => 'd_0_0_0'])))->toMessage()), true);
p5Check(count($dir2026Page0['components'][1]['components'][0]['options'] ?? []) === 25, 'Folder page 0 must cap select options at 25');
$dir2026Page1 = json_decode((string) json_encode(p5Settle($logsAction->run(new Invocation(Invocation::SOURCE_HUB, '1', null, ['value' => 'd_0_0_1'])))->toMessage()), true);
p5Check(count($dir2026Page1['components'][1]['components'][0]['options'] ?? []) === 6, 'Folder page 1 must hold remaining 6 entries (1 dir + 30 files = 31)');

// 3c. Path traversal rejected BEFORE read_file is ever called.
foreach (['gaia;..;secret.txt', 'gaia;2026;../secret.txt', 'gaia;2026/12', "gaia;2026\\12", "gaia;foo\0bar"] as $evil) {
    $res = p5Settle($logsAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, ['path' => $evil])));
    p5Check($res->isError(), "Path traversal must be rejected: {$evil}");
}
p5Check($readCalls === [], 'Traversal attempts must never reach read_file');

// 3d. File view (via select token AND direct path): breadcrumb, ~2500-char tail preview with defused backticks, single attachment:// prefix.
$fileView = p5Settle($logsAction->run(new Invocation(Invocation::SOURCE_HUB, '1', null, ['value' => 'f_0_0-0_0'])));
$fileViewJson = (string) json_encode($fileView->toMessage(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
p5Check(str_contains($fileViewJson, 'Gaia / 2026 / 12 / round 42 (final).log'), 'File view missing breadcrumb');
p5Check(str_contains($fileViewJson, 'FINAL_MARKER_LINE') && str_contains($fileViewJson, 'Showing the last 2500 characters'), 'File view missing tail preview');
p5Check(isset($fileView->files()['round_42_final.log']), 'File view must attach sanitized filename');
p5Check(str_contains($fileViewJson, 'attachment://round_42_final.log') && ! str_contains($fileViewJson, 'attachment://attachment://'), 'File component must carry a single attachment:// prefix');

$directFileView = p5Settle($logsAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, ['path' => 'gaia;2026;12;round 42 (final).log'])));
p5Check(isset($directFileView->files()['round_42_final.log']) && str_contains((string) json_encode($directFileView->toMessage()), 'FINAL_MARKER_LINE'), 'Direct path navigation to file failed');

// 3e. Disk-backed CommandService::staffLogsOps traversal jail check.
$tmpLogRoot = sys_get_temp_dir().DIRECTORY_SEPARATOR.'civ13-p5-logs-'.bin2hex(random_bytes(6));
mkdir($tmpLogRoot.'/data/logs/2026', 0700, true);
file_put_contents($tmpLogRoot.'/data/logs/2026/sample.log', "hello log\n");
file_put_contents($tmpLogRoot.'/secret.txt', "do not read\n");
try {
    $logBot = (new ReflectionClass(Civ13::class))->newInstanceWithoutConstructor();
    $logSrv = (new ReflectionClass(GameServer::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty(GameServer::class, 'key'))->setValue($logSrv, 'gaia');
    (new ReflectionProperty(GameServer::class, 'name'))->setValue($logSrv, 'Gaia');
    (new ReflectionProperty(GameServer::class, 'basedir'))->setValue($logSrv, $tmpLogRoot);
    $logBot->enabled_gameservers = ['gaia' => $logSrv];

    $diskOps = CommandService::staffLogsOps($logBot);
    p5Check($diskOps['list']('gaia', [])['dirs'] === ['2026'], 'staffLogsOps should list real directory');
    p5Check($diskOps['read_file']('gaia', ['2026', 'sample.log'])['bytes'] === "hello log\n", 'staffLogsOps should read real log file');
    p5Check($diskOps['read_file']('gaia', ['..', '..', 'secret.txt']) === null, 'staffLogsOps must block .. escape on disk');
} finally {
    @unlink($tmpLogRoot.'/data/logs/2026/sample.log');
    @unlink($tmpLogRoot.'/secret.txt');
    @rmdir($tmpLogRoot.'/data/logs/2026');
    @rmdir($tmpLogRoot.'/data/logs');
    @rmdir($tmpLogRoot.'/data');
    @rmdir($tmpLogRoot);
}

// =========================================================================
// 4. StaffLists (pagination, per-server counts, single safe .txt download)
// =========================================================================
$listServers = [];
for ($i = 1; $i <= 12; $i++) {
    $listServers[] = [
        'key' => "region-{$i}",
        'name' => "Nomads (Region #{$i})",
        'admins' => "# header\nadmin{$i} = Admin\nmod{$i} = Mod\n",
        'bans' => "PERMA;reason;ckey{$i}\n",
    ];
}
$listsAction = new StaffLists([
    'servers' => static fn (): array => $listServers,
    'verified_count' => static fn (): int => 420,
]);

$listsP0 = p5Settle($listsAction->run(new Invocation(Invocation::SOURCE_SLASH, '1', null, [])));
$listsP0Json = (string) json_encode($listsP0->toMessage(), JSON_UNESCAPED_SLASHES);
p5Check(str_contains($listsP0Json, 'Verified players: **420**') && str_contains($listsP0Json, 'Page 1 of 3'), 'StaffLists page 0 missing verified count or page count');
p5Check(substr_count($listsP0Json, '"type":9') === 5, 'StaffLists page 0 must render 5 server Sections');
p5Check(str_contains($listsP0Json, CustomId::act(StaffLists::KEY, 'da_0_0')) && ! str_contains($listsP0Json, 'Nomads (Region #6)'), 'StaffLists page 0 should show servers 1-5 only');

$listsP2 = (string) json_encode(p5Settle($listsAction->run(new Invocation(Invocation::SOURCE_HUB, '1', null, ['value' => 'm_b_2'])))->toMessage(), JSON_UNESCAPED_SLASHES);
p5Check(substr_count($listsP2, '"type":9') === 2 && str_contains($listsP2, CustomId::act(StaffLists::KEY, 'db_11_2')), 'StaffLists page 2 Bans mode should show remaining 2 servers');

$dlAdmin = p5Settle($listsAction->run(new Invocation(Invocation::SOURCE_HUB, '1', null, ['value' => 'da_0_0'])));
$dlAdminJson = (string) json_encode($dlAdmin->toMessage(), JSON_UNESCAPED_SLASHES);
p5Check(count($dlAdmin->files()) === 1 && isset($dlAdmin->files()['region-1_admins.txt']), 'StaffLists download must attach exactly 1 sanitized admin file');
p5Check(str_contains($dlAdminJson, 'attachment://region-1_admins.txt') && ! str_contains($dlAdminJson, 'attachment://attachment://'), 'StaffLists File must have single attachment:// prefix');

$dlBan = p5Settle($listsAction->run(new Invocation(Invocation::SOURCE_HUB, '1', null, ['value' => 'db_0_0'])));
p5Check(count($dlBan->files()) === 1 && isset($dlBan->files()['region-1_bans.txt']), 'StaffLists ban download must attach exactly 1 sanitized ban file');

// =========================================================================
// 5. Tickets persistence across restart + HttpServiceManager::ticketCard()
// =========================================================================
$savedSnapshots = [];
$tOpens = [];
$tPms = [];
$tCloses = [];
$makeTickets = static function (?array $initialState) use (&$savedSnapshots, &$tOpens, &$tPms, &$tCloses): Tickets {
    return new Tickets(
        openThread: static function (string $kind, string $name) use (&$tOpens): PromiseInterface {
            $d = new Deferred();
            $tOpens[] = [$kind, $name, $d];

            return $d->promise();
        },
        post: static fn (string $t, string $text): PromiseInterface => resolve(null),
        postCard: static fn (string $t, string $h, string $k): PromiseInterface => resolve(null),
        addMember: static fn (string $t, string $u): PromiseInterface => resolve(null),
        setClosed: static fn (string $t, bool $c): PromiseInterface => resolve(null),
        discordOf: static fn (string $ckey): ?string => $ckey === 'alice' ? '100000000000000001' : null,
        toPlayer: static function (string $s, string $c, string $sender, string $text) use (&$tPms): bool {
            $tPms[] = [$s, $c, $sender, $text];

            return true;
        },
        toStaff: static fn (string $s, string $sender, string $text): bool => true,
        closeInGame: static function (string $s, string $closer, string $c, string $how, string $id) use (&$tCloses): bool {
            $tCloses[] = [$s, $closer, $c, $how, $id];

            return true;
        },
        save: static function (array $state) use (&$savedSnapshots): void {
            $savedSnapshots[] = $state;
        },
        initialState: $initialState,
    );
};

$t1 = $makeTickets(null);
$t1->event('tdm', Tickets::parse(['event' => 'open', 'id' => '99-1', 'kind' => 'ahelp', 'ckey' => 'alice', 'key' => 'Alice', 'author' => 'Alice', 'from_staff' => '0', 'message' => 'stuck', 'region' => 'Gaia']));
$tOpens[0][2]->resolve('800000000000000001');
p5Check($t1->button('tdm:99-1', 'claim', 'StaffOne') === 'Claimed.', 'Ticket claim failed');
$persistedJson = json_encode($t1->exportState(), JSON_THROW_ON_ERROR);
$restoredData = json_decode($persistedJson, true, 16, JSON_THROW_ON_ERROR);
p5Check(($restoredData['tdm:99-1']['claimed_by'] ?? null) === 'StaffOne' && ($restoredData['tdm:99-1']['thread'] ?? null) === '800000000000000001', 'Ticket exportState missing claimed_by or thread');

// Simulate restart by constructing fresh Tickets from persisted JSON.
$t2 = $makeTickets($restoredData);
p5Check($t2->handleOf('800000000000000001') === 'tdm:99-1', 'Restored Tickets lost thread mapping');
p5Check($t2->ticket('tdm:99-1')['claimed_by'] === 'StaffOne', 'Restored Tickets lost claimed_by');
p5Check($t2->fromDiscord('800000000000000001', '5', 'StaffOne', true, 'helping now') === 'staff', 'Restored ticket did not forward staff reply');
p5Check(count($tOpens) === 1 && $tPms === [['tdm', 'alice', 'StaffOne', 'helping now']], 'Restored ticket should reuse existing thread without opening another');
p5Check($t2->button('tdm:99-1', 'resolved', 'StaffOne') === 'Resolved.', 'Restored ticket could not be resolved');
p5Check($t2->exportState() === [] && end($savedSnapshots) === [], 'Closed tickets must be removed from persisted active state');

// Ticket card accent colors, statusLine, Player Dossier button, disabled buttons when closed.
$openCard = HttpServiceManager::ticketCard('tdm:99-1', 'ahelp', 'Alice', 'Claimed by **StaffOne**', 'open');
p5Check(($openCard['components'][0]['accent_color'] ?? null) === 0x5865f2, 'Open ticket card should use blurple accent');
p5Check(str_contains($openCard['components'][0]['components'][0]['content'], 'Claimed by **StaffOne**'), 'Ticket card missing statusLine');
$openButtons = $openCard['components'][0]['components'][1]['components'];
p5Check(count($openButtons) === 5 && ($openButtons[4]['custom_id'] ?? null) === CustomId::act(StaffPlayer::KEY, 'o_alice'), 'Ticket card with valid ckey must include 5th Player Dossier button');
p5Check(empty($openButtons[0]['disabled']), 'Open ticket buttons must be enabled');

$resolvedCard = HttpServiceManager::ticketCard('tdm:99-1', 'ahelp', 'alice', 'Resolved by **StaffOne**', 'resolved');
p5Check(($resolvedCard['components'][0]['accent_color'] ?? null) === 0x2ecc71, 'Resolved ticket card should use green accent');
$resButtons = $resolvedCard['components'][0]['components'][1]['components'];
p5Check(($resButtons[0]['disabled'] ?? false) === true && ($resButtons[1]['disabled'] ?? false) === true && ($resButtons[2]['disabled'] ?? false) === true && ($resButtons[3]['disabled'] ?? false) === true && empty($resButtons[4]['disabled']), 'Closed ticket must disable Claim/Close buttons while keeping Player Dossier active');

p5Check((HttpServiceManager::ticketCard('tdm:99-1', 'ahelp', null, null, 'closed')['components'][0]['accent_color'] ?? null) === 0x4f545c, 'Closed ticket card should use grey accent');
p5Check((HttpServiceManager::ticketCard('tdm:99-1', 'ahelp', null, null, 'rejected')['components'][0]['accent_color'] ?? null) === 0xd83c3e, 'Rejected ticket card should use red accent');
p5Check(count(HttpServiceManager::ticketCard('tdm:99-1', 'ahelp', str_repeat('a', 30))['components'][0]['components'][1]['components']) === 4, 'Over-long ckey must cleanly omit Player Dossier button');

// =========================================================================
// 6. Utility Upgrades: Stats, BotStats, ListRounds, NewMembers, Tests
// =========================================================================
$statsDiscord = new class extends Discord {
    public Collection $guilds;
    public Collection $private_channels;
    public Collection $users;
    public array $recordedListeners = [];
    public function __construct()
    {
        $this->guilds = new Collection([], 'id');
        $this->private_channels = new Collection([], 'id');
        $this->users = new Collection([], 'id');
        $this->http = (new ReflectionClass(\Discord\Http\Http::class))->newInstanceWithoutConstructor();
        $this->factory = new \Discord\Factory\Factory($this);
    }
    public function __destruct() {}
    public function getCollectionClass(): string
    {
        return Collection::class;
    }
    public function on($event, callable $listener)
    {
        $this->recordedListeners[$event][] = $listener;

        return $this;
    }
};
$stats = new class extends Stats {
    public int $versionCalls = 0;
    protected function resolveBotVersion(): string
    {
        ++$this->versionCalls;

        return 'main abc1234';
    }
};
$stats->init($statsDiscord);
$embed = $stats->handle();
$card = $stats->handleCard();
$card2 = $stats->handleCard();
p5Check($stats->versionCalls === 1, 'Stats must resolve git version once in init(), not on every call (called '.$stats->versionCalls.' times)');
p5Check($embed->title === 'Centurion', 'Stats::handle() title must be Centurion');
$cardJson = (string) json_encode($card, JSON_UNESCAPED_SLASHES);
p5Check(($card->getFlags() & 32768) === 32768 && str_contains($cardJson, '## Centurion Status') && str_contains($cardJson, 'main abc1234'), 'Stats::handleCard() must render CV2 Centurion Status card');

// Real Stats instance gracefully handles both enabled and disabled shell_exec without errors or stderr noise.
$realStats = Stats::new($statsDiscord);
$realCard = $realStats->handleCard();
$realCardJson = (string) json_encode($realCard);
p5Check(($realCard->getFlags() & 32768) === 32768 && str_contains($realCardJson, '## Centurion Status') && ! str_contains($realCardJson, 'fatal:'), 'Real Stats::handleCard() must succeed cleanly with or without shell_exec');

// BotStats delegates to Stats::handleCard().
$utilBot = (new ReflectionClass(Civ13::class))->newInstanceWithoutConstructor();
$utilBot->logger = new Monolog\Logger('p5', [new Monolog\Handler\NullHandler()]);
$utilBot->stats = $stats;
$botStatsMsg = new class($discord) extends Message {
    public ?MessageBuilder $replied = null;
    public function __construct(Discord $discord, array $attributes = [], bool $created = false) {}
    public function reply($message): PromiseInterface
    {
        $this->replied = $message;

        return resolve(null);
    }
};
(new BotStats($utilBot))($botStatsMsg, 'stats', ['message_content' => 'stats']);
p5Check($botStatsMsg->replied instanceof MessageBuilder && ($botStatsMsg->replied->getFlags() & 32768) === 32768 && str_contains((string) json_encode($botStatsMsg->replied), 'Centurion Status'), 'BotStats must reply with Stats::handleCard()');

// ListRounds: CV2 summary + rounds.json File (no raw json_encode body).
$roundSrv = new class extends GameServer {
    public function __construct() {}
    public function getRounds(?array $ckeys = [], ?array $rounds = null): array
    {
        return ['r-101' => ['game_id' => 'r-101'], 'r-102' => ['game_id' => 'r-102']];
    }
};
(new ReflectionProperty(GameServer::class, 'key'))->setValue($roundSrv, 'pers');
(new ReflectionProperty(GameServer::class, 'name'))->setValue($roundSrv, 'Persistence');
$utilBot->enabled_gameservers = ['pers' => $roundSrv];
$roundsBuilder = (new ListRounds($utilBot))->createBuilder();
$roundsJson = (string) json_encode($roundsBuilder, JSON_UNESCAPED_SLASHES);
p5Check(($roundsBuilder->getFlags() & 32768) === 32768 && str_contains($roundsJson, 'Persistence') && str_contains($roundsJson, 'r-102') && ! str_contains($roundsJson, '{"Persistence"'), 'ListRounds must render CV2 summary, not raw json_encode body');
p5Check(str_contains($roundsJson, 'attachment://rounds.json') && ! str_contains($roundsJson, 'attachment://attachment://') && count($roundsBuilder->getFiles()) === 1, 'ListRounds should attach rounds.json cleanly');

// NewMembers: CV2 container with up to 10 newest members and <t:UNIX:R> timestamps, NO new_members.json attachment.
$fakeMembers = [];
for ($i = 1; $i <= 12; $i++) {
    $ts = 1700000000 + $i * 60;
    $fakeMembers[] = (object) [
        'id' => (string) (200000000000000000 + $i),
        'user' => (object) ['username' => "Player{$i}"],
        'joined_at' => new DateTimeImmutable("@{$ts}"),
    ];
}
$newMembersBuilder = NewMembers::buildCard($fakeMembers);
$newMembersJson = (string) json_encode($newMembersBuilder, JSON_UNESCAPED_SLASHES);
p5Check(($newMembersBuilder->getFlags() & 32768) === 32768 && $newMembersBuilder->getFiles() === [], 'NewMembers must use CV2 Container with no new_members.json attachment');
p5Check(str_contains($newMembersJson, 'Player12') && str_contains($newMembersJson, '<t:1700000720:R>') && ! str_contains($newMembersJson, 'Player1**'), 'NewMembers must list the 10 newest members with <t:UNIX:R> timestamps');

// Tests: numbered Markdown CV2 Container (no var_export!), plain-text .txt fallback when >3,500 chars.
$shortTest = Tests::buildListCard('admin_quiz', ['What is rule 1?', 'How do tickets work?']);
$shortTestJson = (string) json_encode($shortTest, JSON_UNESCAPED_SLASHES);
p5Check(($shortTest->getFlags() & 32768) === 32768 && $shortTest->getFiles() === [] && str_contains($shortTestJson, '1. What is rule 1?') && ! str_contains($shortTestJson, 'array ('), 'Short tests list must render inline numbered Markdown without var_export');

$longQuestions = array_map(static fn (int $i): string => "Question {$i}: ".str_repeat('detail ', 30), range(1, 30));
$longTest = Tests::buildListCard('huge quiz', $longQuestions);
$longTestJson = (string) json_encode($longTest, JSON_UNESCAPED_SLASHES);
p5Check(count($longTest->getFiles()) === 1 && str_contains($longTestJson, 'attachment://huge_quiz.txt') && ! str_contains($longTestJson, 'attachment://attachment://'), 'Long tests list must attach sanitized numbered .txt file');
p5Check(str_contains($longTest->getFiles()[0][1], '1. Question 1:') && ! str_contains($longTest->getFiles()[0][1], 'array ('), 'Long tests .txt fallback must be clean numbered plain text, never var_export');

// =========================================================================
// 7. Full /civstaff schema budget check across ALL staff actions
// =========================================================================
$fullSvc = new CommandService(
    static fn ($m, array $ranks): bool => true,
    [
        'status' => static fn () => MessageBuilder::new()->setContent('ok'),
        'lookup' => static fn (string $id): ?array => null,
        'staff_panel' => [
            'servers' => static fn (): array => [],
            'maps' => static fn (): array => [],
            'panic_bunker' => static fn (): bool => false,
            'can_control' => static fn (?Member $m): bool => true,
            'lifecycle' => static fn (string $k, string $m): PromiseInterface => resolve(null),
            'map_swap' => static fn (string $k, string $map, string $a): PromiseInterface => resolve(null),
            'toggle_bunker' => static fn (): bool => false,
            'refresh_admins' => static fn (): PromiseInterface => resolve(null),
            'sync_bans' => static fn (): PromiseInterface => resolve(null),
            'fix_roles' => static fn (): PromiseInterface => resolve(null),
        ],
        'staff_player' => [
            'inspect' => static fn (string $q): ?array => null,
            'centcom' => static fn (string $c): array => ['status' => 'empty', 'entries' => [], 'raw' => '[]'],
            'toggle_parole' => static fn (string $c, string $s, bool $e): string => '',
            'toggle_permit' => static fn (string $c, bool $e): string => '',
            'unban' => static fn (string $c, string $s): PromiseInterface => resolve(null),
        ],
        'staff_logs' => [
            'servers' => static fn (): array => [],
            'list' => static fn (string $s, array $seg): array => ['dirs' => [], 'files' => []],
            'read_file' => static fn (string $s, array $seg): ?array => null,
        ],
        'staff_lists' => [
            'servers' => static fn (): array => [],
            'verified_count' => static fn (): int => 0,
        ],
        'staff_poll' => static fn (): Discord => $discord,
    ],
    [
        new StaffLook((new ReflectionClass(\Civ13\World\ViewPictures::class))->newInstanceWithoutConstructor()),
        new Ask((new ReflectionClass(\Civ13\World\PlayerHelp::class))->newInstanceWithoutConstructor(), null, true),
        new DiscordPlay((new ReflectionClass(\Civ13\DiscordEntry::class))->newInstanceWithoutConstructor()),
    ]
);

$staffSchema = $fullSvc->registry->schema(Registry::STAFF_ROOT);
$staffSchemaSize = Registry::schemaSize($staffSchema);
$staffOptionCount = count($staffSchema['options']);
p5Check($staffSchemaSize < Registry::SCHEMA_BUDGET, "/civstaff schema size {$staffSchemaSize} exceeded budget ".Registry::SCHEMA_BUDGET);
p5Check($staffOptionCount <= Registry::MAX_OPTIONS, "/civstaff option count {$staffOptionCount} exceeded max ".Registry::MAX_OPTIONS);
$staffNames = array_column($staffSchema['options'], 'name');
foreach (['whois', 'panel', 'player', 'logs', 'lists', 'poll'] as $expected) {
    p5Check(in_array($expected, $staffNames, true), "Missing /civstaff subcommand: {$expected}");
}

echo "PASS phase 5 staff ({$p5Checks} checks): StaffPoll, StaffPlayer, StaffLogs, StaffLists, Tickets persistence/card, Stats/utility upgrades; /civstaff schema={$staffSchemaSize}/".Registry::SCHEMA_BUDGET." chars, {$staffOptionCount}/".Registry::MAX_OPTIONS." top-level options\n";
