<?php

declare(strict_types=1);

require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';

use Civ13\Character\WebProfiles;
use Civ13\Command\Actions\Leaderboard;
use Civ13\Command\Actions\PlayerProfile;
use Civ13\Command\Actions\StaffPanel;
use Civ13\Command\Actions\Verify;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Civ13\DiscordEntry;
use Civ13\World\AiJobs;
use Civ13\World\FortressPlay;
use Civ13\World\Mail;
use Civ13\World\Notices;
use Civ13\World\PlayerHelp;
use Civ13\World\ViewPictures;
use Civ13\World\WorkBoards;
use Discord\Builders\MessageBuilder;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

function p4Check(bool $ok, string $msg): void
{
    if (! $ok) {
        throw new RuntimeException($msg);
    }
}

function p4Settle(PromiseInterface $p): mixed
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
        throw new RuntimeException('Expected synchronous promise settlement');
    }
    if ($err !== null) {
        throw $err instanceof Throwable ? $err : new RuntimeException((string) $err);
    }

    return $val;
}

/** @return list<array<string, mixed>> */
function p4Walk(array $node): array
{
    $out = [];
    foreach (['components', 'accessory', 'component'] as $key) {
        if (! isset($node[$key])) {
            continue;
        }
        $children = $key === 'components' ? $node[$key] : [$node[$key]];
        foreach ($children as $child) {
            if (is_array($child)) {
                $out[] = $child;
                array_push($out, ...p4Walk($child));
            }
        }
    }

    return $out;
}

/** Asserts every custom_id in a rendered V2 payload is unique, <=100 chars, and decodes cleanly. */
function p4CheckPayload(Reply $reply, string $context): array
{
    $decoded = json_decode(json_encode($reply->toMessage(), JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
    $all = p4Walk($decoded);
    $seen = [];
    foreach ($all as $comp) {
        if (isset($comp['custom_id']) && is_string($comp['custom_id'])) {
            $id = $comp['custom_id'];
            p4Check(! isset($seen[$id]), "{$context}: duplicate custom_id `{$id}`");
            p4Check(strlen($id) <= CustomId::MAX, "{$context}: custom_id too long `{$id}`");
            p4Check(CustomId::decode($id) !== null, "{$context}: invalid custom_id `{$id}`");
            $seen[$id] = true;
        }
    }
    p4Check(count($all) <= 40, "{$context}: exceeded Discord 40-component limit (".count($all).')');

    return $decoded;
}

function p4Inert(string $class): object
{
    return (new ReflectionClass($class))->newInstanceWithoutConstructor();
}

// =========================================================================
// 1. Verify action (/civ verify)
// =========================================================================
$verifyState = [
    'civ13_ckey' => null,
    'civ13_role' => false,
    'ss14_linked' => false,
    'ss14_available' => true,
    'read_only' => false,
    'softbanned' => false,
    'dwa_url' => 'https://verify.example.test/dwa?login',
    'ss14_url' => 'https://verify.example.test/ss14wa?login',
    'ss14_steps' => ['discord' => false, 'ss14' => false, 'medal' => false],
];
$verifyCalls = [];

$verifyOps = [
    'status' => static function (string $userId, ?Member $member) use (&$verifyState): array {
        return $verifyState;
    },
    'issue_code' => static function (string $userId) use (&$verifyCalls): string {
        $verifyCalls[] = ['issue_code', $userId];

        return "Your in-game verification code is `ABCD-EFGH` (it works once, for the next 10 minutes).";
    },
    'restore_civ13_role' => static function (?Member $member, string $ckey) use (&$verifyCalls, &$verifyState): PromiseInterface {
        $verifyCalls[] = ['restore', $ckey];
        $verifyState['civ13_role'] = true;

        return resolve(null);
    },
    'process_byond' => static function (string $ckey, string $userId, ?Member $member) use (&$verifyCalls): string {
        $verifyCalls[] = ['process_byond', $ckey, $userId];

        return "Enter token `TOK12345` in your BYOND profile for `{$ckey}` and run `/civ verify` again.";
    },
    'process_ss14' => static function (?Member $member) use (&$verifyCalls, &$verifyState): PromiseInterface {
        $verifyCalls[] = ['process_ss14'];
        $verifyState['ss14_linked'] = true;

        return resolve('You have been granted the **SS14 Verified** role.');
    },
];

$verify = new Verify($verifyOps);

// 1a. Unverified player card: blurple accent, Section header + Check status, in-game code button, SS14 link buttons, BYOND profile button.
$unverifiedReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, [])));
$unverifiedData = p4CheckPayload($unverifiedReply, 'verify unverified');
$unverifiedJson = json_encode($unverifiedData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
p4Check(($unverifiedData['components'][0]['accent_color'] ?? null) === Verify::ACCENT_PENDING, 'Unverified card should use blurple accent');
p4Check(str_contains($unverifiedJson, '"type":9'), 'Verify card must use Section components');
p4Check(str_contains($unverifiedJson, CustomId::act(Verify::KEY, 'refresh')), 'Verify card missing Check status button');
p4Check(str_contains($unverifiedJson, CustomId::act(Verify::KEY, 'code')), 'Unverified card missing Get in-game code button');
p4Check(str_contains($unverifiedJson, CustomId::open(Verify::KEY, 'profile')), 'Unverified card missing Link by BYOND profile modal button');
p4Check(str_contains($unverifiedJson, 'https://verify.example.test/dwa?login') && str_contains($unverifiedJson, 'https://verify.example.test/ss14wa?login'), 'Unverified card missing SS14 OAuth link buttons');
p4Check($verifyCalls === [], 'Rendering verify card must not invoke side effects');

// 1b. Code issuance.
$codeReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'code'])));
$codeData = p4CheckPayload($codeReply, 'verify code');
p4Check(str_contains(json_encode($codeData), 'ABCD-EFGH'), 'Code issuance reply missing code');
p4Check($verifyCalls === [['issue_code', '100000000000000001']], 'Code button did not call issue_code');

// 1c. Ckey submission (slash & modal).
$byondReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, ['ckey' => 'alice'])));
$byondData = p4CheckPayload($byondReply, 'verify ckey');
p4Check(str_contains(json_encode($byondData), 'TOK12345'), 'Ckey submission did not display BYOND profile instructions');
p4Check(end($verifyCalls) === ['process_byond', 'alice', '100000000000000001'], 'Ckey submission did not call process_byond');

// 1d. Prefix/Share refusal (never leak verification codes publicly).
$prefixReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_PREFIX, '100000000000000001', null, ['ckey' => 'alice'])));
p4Check($prefixReply->isError(), 'Verify must refuse public prefix invocation');

// 1e. Role restoration (linked in DB, missing Verified role).
$verifyState['civ13_ckey'] = 'alice';
$verifyState['civ13_role'] = false;
$missingRoleReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, [])));
$missingRoleData = p4CheckPayload($missingRoleReply, 'verify missing role');
p4Check(str_contains(json_encode($missingRoleData), CustomId::act(Verify::KEY, 'restore')), 'Linked user missing role must see Restore role button');

$restoredReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'restore'])));
$restoredData = p4CheckPayload($restoredReply, 'verify restored');
p4Check(($restoredData['components'][0]['accent_color'] ?? null) === Verify::ACCENT_OK, 'Restored card should turn green');
p4Check(end($verifyCalls) === ['restore', 'alice'], 'Restore button did not call restore_civ13_role');

// 1f. SS14 all 3 steps complete -> Complete SS14 button -> async completion.
$verifyState['ss14_steps'] = ['discord' => true, 'ss14' => true, 'medal' => true];
$ss14ReadyReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'refresh'])));
$ss14ReadyData = p4CheckPayload($ss14ReadyReply, 'verify ss14 ready');
p4Check(str_contains(json_encode($ss14ReadyData), CustomId::act(Verify::KEY, 'ss14')), 'Completed SS14 steps must show Complete SS14 button');
$ss14DoneReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'ss14'])));
$ss14DoneData = p4CheckPayload($ss14DoneReply, 'verify ss14 done');
p4Check(($ss14DoneData['components'][0]['accent_color'] ?? null) === Verify::ACCENT_OK && $verifyState['ss14_linked'] === true, 'Complete SS14 did not finish cleanly');

// 1g. Already verified green card omits Get in-game code and Link by BYOND profile.
$verifiedReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, [])));
$verifiedData = p4CheckPayload($verifiedReply, 'verify already verified');
$verifiedJson = json_encode($verifiedData);
p4Check(($verifiedData['components'][0]['accent_color'] ?? null) === Verify::ACCENT_OK, 'Already verified card must have green accent');
p4Check(! str_contains($verifiedJson, CustomId::act(Verify::KEY, 'code')) && ! str_contains($verifiedJson, CustomId::open(Verify::KEY, 'profile')), 'Already verified card should hide link buttons');

// 1h. Read-only refusal.
$verifyState['civ13_ckey'] = null;
$verifyState['civ13_role'] = false;
$verifyState['read_only'] = true;
$callsBeforeRo = count($verifyCalls);
$roView = p4Settle($verify->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, [])));
$roViewJson = json_encode(p4CheckPayload($roView, 'verify read-only view'));
p4Check(! str_contains($roViewJson, CustomId::act(Verify::KEY, 'code')) && ! str_contains($roViewJson, CustomId::open(Verify::KEY, 'profile')), 'Read-only card must omit code/profile action buttons');
$roCode = p4Settle($verify->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'code'])));
$roCkey = p4Settle($verify->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, ['ckey' => 'alice'])));
p4Check($roCode->isError() && $roCkey->isError() && count($verifyCalls) === $callsBeforeRo, 'Read-only mode must refuse code issuance and ckey submission without side effects');

// 1i. Softbanned player card uses red accent and refuses actions.
$verifyState['read_only'] = false;
$verifyState['softbanned'] = true;
$softReply = p4Settle($verify->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'code'])));
$softData = p4CheckPayload($softReply, 'verify softbanned');
p4Check(($softData['components'][0]['accent_color'] ?? null) === Verify::ACCENT_ERROR && count($verifyCalls) === $callsBeforeRo, 'Softbanned player must get red card and zero side effects');

// =========================================================================
// 2. PlayerProfile action (/civ profile)
// =========================================================================
$aliceMedals = [];
for ($i = 1; $i <= 23; $i++) {
    $aliceMedals[] = [
        'name' => $i <= 5 ? 'Iron Cross 1st Class' : "Campaign Medal #{$i}",
        'detail' => "Round #{$i} heroism",
        'date' => '2026-01-'.str_pad((string) min(28, $i), 2, '0', STR_PAD_LEFT),
    ];
}

$profileOps = [
    'resolve' => static function (string $callerId, ?string $query): ?array {
        if ($query === null) {
            return $callerId === '100000000000000001'
                ? ['ckey' => 'alice', 'discord_id' => '100000000000000001', 'age' => '2018-04-12', 'faction' => 'Red Faction', 'avatar_url' => 'https://cdn.discordapp.com/avatars/100000000000000001/abc.png']
                : null;
        }
        if ($query === 'bob') {
            return ['ckey' => 'bob', 'discord_id' => null, 'age' => '2020-07-01', 'faction' => null, 'avatar_url' => null];
        }
        if ($query === 'very_long_byond_player_name_exceeding_limit') {
            return ['ckey' => 'very_long_byond_player_name_exceeding_limit', 'discord_id' => null, 'age' => null, 'faction' => null, 'avatar_url' => null];
        }

        return null;
    },
    'servers' => static fn (): array => [
        ['key' => 'tdm', 'name' => 'Civ13 TDM'],
        ['key' => 'nomads', 'name' => 'Civ13 Nomads'],
    ],
    'stats' => static function (string $ckey, string $serverKey) use ($aliceMedals): array {
        if ($ckey === 'alice' && $serverKey === 'tdm') {
            return [
                'rank_score' => 42.5,
                'rank_position' => 2,
                'rank_total' => 120,
                'medals' => $aliceMedals,
                'rounds_played' => 88,
                'activity_hours' => 64.25,
                'karma' => ['good' => 12, 'bad' => 1],
            ];
        }
        if ($ckey === 'alice' && $serverKey === 'nomads') {
            return [
                'rank_score' => 7.0,
                'rank_position' => 19,
                'rank_total' => 40,
                'medals' => [['name' => 'Long Service Medal', 'detail' => 'Settler', 'date' => '2026-02-01']],
                'rounds_played' => 14,
                'activity_hours' => null,
                'karma' => null,
            ];
        }

        return [
            'rank_score' => null,
            'rank_position' => null,
            'rank_total' => 120,
            'medals' => [],
            'rounds_played' => 3,
            'activity_hours' => null,
            'karma' => null,
        ];
    },
];

$profile = new PlayerProfile($profileOps);

// 2a. Overview card with avatar Thumbnail, rank, medals, rounds, karma, server select, Leaderboard, Share.
$ovReply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, [])));
$ovData = p4CheckPayload($ovReply, 'profile overview');
$ovJson = json_encode($ovData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
p4Check(str_contains($ovJson, '"type":11') && str_contains($ovJson, 'https://cdn.discordapp.com/avatars/100000000000000001/abc.png'), 'Profile with avatar should render Thumbnail accessory');
p4Check(str_contains($ovJson, '#2') && str_contains($ovJson, '42.5') && str_contains($ovJson, '23') && str_contains($ovJson, '88') && str_contains($ovJson, '64.25 h') && str_contains($ovJson, '+12 good'), 'Profile overview missing expected stats');
p4Check(str_contains($ovJson, CustomId::pick(PlayerProfile::KEY, 'srv')) && str_contains($ovJson, CustomId::run(Leaderboard::KEY)) && str_contains($ovJson, CustomId::repost(PlayerProfile::KEY)), 'Profile overview missing server select / Leaderboard / Share controls');

// 2b. Profile without avatar falls back to Section + Button accessory.
$bobReply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, ['player' => 'bob'])));
$bobData = p4CheckPayload($bobReply, 'profile no avatar');
$bobJson = json_encode($bobData);
p4Check(str_contains($bobJson, '"type":9') && str_contains($bobJson, '"label":"Refresh"') && str_contains($bobJson, 'Unranked'), 'Profile without avatar should use Button accessory in header Section');

// 2c. Medals pagination (23 medals -> 3 pages: 10, 10, 3).
$m0Reply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'm_0_0'])));
$m0Data = p4CheckPayload($m0Reply, 'profile medals p0');
$m0Json = json_encode($m0Data, JSON_UNESCAPED_UNICODE);
p4Check(str_contains($m0Json, 'Page 1 of 3') && str_contains($m0Json, 'Campaign Medal #10') && ! str_contains($m0Json, 'Campaign Medal #11'), 'Medals page 0 should show items 1-10');

$m1Reply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'm_0_1'])));
$m1Data = p4CheckPayload($m1Reply, 'profile medals p1');
$m1Json = json_encode($m1Data, JSON_UNESCAPED_UNICODE);
p4Check(str_contains($m1Json, 'Page 2 of 3') && str_contains($m1Json, 'Campaign Medal #11') && str_contains($m1Json, 'Campaign Medal #20'), 'Medals page 1 should show items 11-20');

$m2Reply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'm_0_2'])));
$m2Data = p4CheckPayload($m2Reply, 'profile medals p2');
$m2Json = json_encode($m2Data, JSON_UNESCAPED_UNICODE);
p4Check(str_contains($m2Json, 'Page 3 of 3') && str_contains($m2Json, 'Campaign Medal #23'), 'Medals page 2 should show remaining 3 items');

// 2d. Server switch to server index 1 (Nomads).
$nomadsReply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'o_1'])));
$nomadsData = p4CheckPayload($nomadsReply, 'profile server switch');
$nomadsJson = json_encode($nomadsData, JSON_UNESCAPED_UNICODE);
p4Check(str_contains($nomadsJson, 'Civ13 Nomads') && str_contains($nomadsJson, '#19') && str_contains($nomadsJson, 'Long Service Medal'), 'Server switch did not load Nomads stats');

// 2e. Long ckey fits CustomId::validValue cleanly and round-trips to medals tab.
$longReply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, ['player' => 'very_long_byond_player_name_exceeding_limit'])));
$longData = p4CheckPayload($longReply, 'profile long ckey');
$medalsBtn = array_values(array_filter(p4Walk($longData), static fn (array $c): bool => ($c['label'] ?? '') === 'Medals (0)'));
p4Check(count($medalsBtn) === 1, 'Long ckey profile missing Medals button');
$decodedLong = CustomId::decode($medalsBtn[0]['custom_id']);
$longMedalsReply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => $decodedLong['value']])));
$longMedalsData = p4CheckPayload($longMedalsReply, 'profile long ckey medals');
$longMedalsText = implode("\n", array_column(array_filter(p4Walk($longMedalsData), static fn (array $c): bool => ($c['type'] ?? null) === 10), 'content'));
p4Check(str_contains($longMedalsText, 'very\_long\_byond\_player\_name\_exceeding\_limit') && str_contains($longMedalsText, 'Medals'), 'Long ckey token did not round-trip to medals tab');

// 2f. Unknown player & unlinked caller refusal.
$unknownReply = p4Settle($profile->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, ['player' => 'nobody'])));
$unlinkedSelf = p4Settle($profile->run(new Invocation(Invocation::SOURCE_SLASH, '999999999999999999', null, [])));
p4Check($unknownReply->isError() && $unlinkedSelf->isError(), 'Unknown or unlinked player must return error reply');

// 2g. Share strips all interactive controls while keeping content & avatar.
$sharedProfile = p4Settle($profile->run(new Invocation(Invocation::SOURCE_SHARE, '100000000000000001', null, [])));
$sharedData = p4CheckPayload($sharedProfile, 'profile share');
$sharedJson = json_encode($sharedData, JSON_UNESCAPED_SLASHES);
p4Check(! str_contains($sharedJson, 'custom_id') && str_contains($sharedJson, '42.5'), 'Shared profile must omit interactive controls while preserving stats');

// =========================================================================
// 3. Leaderboard action (/civ leaderboard)
// =========================================================================
$tdmEntries = [];
for ($i = 1; $i <= 55; $i++) {
    $tdmEntries[] = [
        'ckey' => $i === 24 ? 'alice' : "player{$i}",
        'score' => round(100.0 - ($i * 1.5), 2),
    ];
}
$callerCkeyMap = [
    '100000000000000001' => 'alice', // #24 (page 2)
    '200000000000000002' => 'player53', // #53 (outside top 50)
];

$leaderboardOps = [
    'servers' => static fn (): array => [
        ['key' => 'tdm', 'name' => 'Civ13 TDM'],
        ['key' => 'empty', 'name' => 'Empty Server'],
    ],
    'entries' => static fn (string $serverKey): array => $serverKey === 'tdm' ? $tdmEntries : [],
    'caller_ckey' => static fn (string $userId): ?string => $callerCkeyMap[$userId] ?? null,
];

$leaderboard = new Leaderboard($leaderboardOps);

// 3a. Page 0 podium badges, Top 50 cap (5 pages), caller footer rank, server switcher, controls.
$lb0Reply = p4Settle($leaderboard->run(new Invocation(Invocation::SOURCE_SLASH, '100000000000000001', null, [])));
$lb0Data = p4CheckPayload($lb0Reply, 'leaderboard p0');
$lb0Json = json_encode($lb0Data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
p4Check(str_contains($lb0Json, '🥇') && str_contains($lb0Json, '🥈') && str_contains($lb0Json, '🥉') && str_contains($lb0Json, '#4.') && str_contains($lb0Json, '#10.'), 'Leaderboard page 0 missing podium badges or ranks 4-10');
p4Check(str_contains($lb0Json, 'Page 1 of 5') && str_contains($lb0Json, 'Your rank: #24'), 'Leaderboard should cap at Top 50 (5 pages) and display caller rank footer');
p4Check(str_contains($lb0Json, CustomId::pick(Leaderboard::KEY, 'srv')) && str_contains($lb0Json, CustomId::act(Leaderboard::KEY, 'me_0')) && str_contains($lb0Json, CustomId::run(PlayerProfile::KEY)) && str_contains($lb0Json, CustomId::repost(Leaderboard::KEY)), 'Leaderboard missing required controls');

// 3b. Pagination Next -> page 1 (#11-#20) and Previous -> page 0.
$lb1Reply = p4Settle($leaderboard->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'p_0_1'])));
$lb1Json = json_encode(p4CheckPayload($lb1Reply, 'leaderboard p1'), JSON_UNESCAPED_UNICODE);
p4Check(str_contains($lb1Json, 'Page 2 of 5') && str_contains($lb1Json, '#11.') && str_contains($lb1Json, '#20.') && ! str_contains($lb1Json, '🥇'), 'Leaderboard Next did not render page 2');

$lbBack = p4Settle($leaderboard->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'p_0_0'])));
p4Check(str_contains(json_encode(p4CheckPayload($lbBack, 'leaderboard back'), JSON_UNESCAPED_UNICODE), '🥇'), 'Leaderboard Previous did not return to page 1');

// 3c. Find my rank jumps straight to page 2 (#21-#30) and highlights caller row with ▸.
$lbMe = p4Settle($leaderboard->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 'me_0'])));
$lbMeJson = json_encode(p4CheckPayload($lbMe, 'leaderboard me'), JSON_UNESCAPED_UNICODE);
p4Check(str_contains($lbMeJson, 'Page 3 of 5') && str_contains($lbMeJson, '▸ #24. **`alice`**'), 'Find my rank did not jump to caller page with highlight');

// 3d. Find my rank for player outside Top 50 reports actual rank clearly.
$lbOutside = p4Settle($leaderboard->run(new Invocation(Invocation::SOURCE_HUB, '200000000000000002', null, ['value' => 'me_0'])));
p4Check(str_contains(json_encode(p4CheckPayload($lbOutside, 'leaderboard outside top50'), JSON_UNESCAPED_UNICODE), '#53'), 'Caller outside top 50 should still see their rank');

// 3e. Server switch to empty server handles empty leaderboard gracefully.
$lbEmpty = p4Settle($leaderboard->run(new Invocation(Invocation::SOURCE_HUB, '100000000000000001', null, ['value' => 's_1'])));
$lbEmptyJson = json_encode(p4CheckPayload($lbEmpty, 'leaderboard empty'), JSON_UNESCAPED_UNICODE);
p4Check(str_contains($lbEmptyJson, 'Empty Server') && str_contains($lbEmptyJson, 'No players have earned medal points') && ! str_contains($lbEmptyJson, CustomId::act(Leaderboard::KEY, 'me_1')), 'Empty leaderboard should render notice without Find my rank button');

// 3f. Share omits interactive controls and caller footer.
$lbShared = p4Settle($leaderboard->run(new Invocation(Invocation::SOURCE_SHARE, '100000000000000001', null, [])));
$lbSharedJson = json_encode(p4CheckPayload($lbShared, 'leaderboard share'), JSON_UNESCAPED_UNICODE);
p4Check(! str_contains($lbSharedJson, 'custom_id') && ! str_contains($lbSharedJson, 'Your rank:') && str_contains($lbSharedJson, '🥇'), 'Shared leaderboard should strip controls and personal footer');

// =========================================================================
// 4. File parsers (readRankingEntries & readMedals) on temp files
// =========================================================================
$tmp = sys_get_temp_dir().'/civ13-p4-'.bin2hex(random_bytes(6));
mkdir($tmp, 0777, true);
try {
    $rankingFile = $tmp.'/ranking.txt';
    file_put_contents($rankingFile, "10.5;bob\n25;alice\nbadline\n99;INVALID CKEY\n25;aaronson\n");
    $parsedRank = CommandService::readRankingEntries($rankingFile);
    p4Check($parsedRank === [
        ['ckey' => 'aaronson', 'score' => 25.0],
        ['ckey' => 'alice', 'score' => 25.0],
        ['ckey' => 'bob', 'score' => 10.5],
    ], 'readRankingEntries parsed unexpected result: '.json_encode($parsedRank));

    $awardsFile = $tmp.'/awards.txt';
    file_put_contents($awardsFile, "alice;Capt. Alice;iron cross 1st class;r1;Held the ridge;2026-03-01\nbob;Pvt. Bob;wounded badge;r1;Shrapnel;2026-03-02\n");
    $parsedMedals = CommandService::readMedals($awardsFile, 'alice');
    p4Check(count($parsedMedals) === 1 && $parsedMedals[0]['name'] === 'iron cross 1st class' && $parsedMedals[0]['date'] === '2026-03-01', 'readMedals parsed unexpected result: '.json_encode($parsedMedals));
} finally {
    @unlink($tmp.'/ranking.txt');
    @unlink($tmp.'/awards.txt');
    @rmdir($tmp);
}

// =========================================================================
// 5. Full /civ and /civstaff schema budget check with ALL services enabled + Hub QUICK_LAUNCH
// =========================================================================
$staffOps = [
    'servers' => static fn (): array => [],
    'maps' => static fn (): array => [],
    'panic_bunker' => static fn (): bool => false,
    'can_control' => static fn (?Member $m): bool => true,
    'lifecycle' => static fn (string $k, string $m): PromiseInterface => resolve(null),
    'map_swap' => static fn (string $k, string $m, string $a): PromiseInterface => resolve(null),
    'toggle_bunker' => static fn (): bool => false,
    'refresh_admins' => static fn (): PromiseInterface => resolve(null),
    'sync_bans' => static fn (): PromiseInterface => resolve(null),
    'fix_roles' => static fn (): PromiseInterface => resolve(null),
];

$isAdmin = false;
$fullService = new CommandService(
    static function ($member, array $ranks) use (&$isAdmin): bool {
        return $isAdmin || $ranks === [];
    },
    [
        'status' => static fn (): MessageBuilder => MessageBuilder::new()->setContent('ok'),
        'lookup' => static fn (string $id): ?array => null,
        'characters' => static fn (string $id): PromiseInterface => resolve(['ckey' => 'alice', 'slots' => []]),
        'web' => p4Inert(WebProfiles::class),
        'world' => static fn (): PromiseInterface => resolve(null),
        'boards' => p4Inert(WorkBoards::class),
        'ai' => p4Inert(AiJobs::class),
        'pictures' => p4Inert(ViewPictures::class),
        'notices' => p4Inert(Notices::class),
        'mail' => p4Inert(Mail::class),
        'help' => p4Inert(PlayerHelp::class),
        'entry' => p4Inert(DiscordEntry::class),
        'fortress' => p4Inert(FortressPlay::class),
        'staff_panel' => $staffOps,
        'verify' => $verifyOps,
        'profile' => $profileOps,
        'leaderboard' => $leaderboardOps,
    ]
);

$civSchema = $fullService->registry->schema(Registry::ROOT);
$civSize = Registry::schemaSize($civSchema);
$civOptions = count($civSchema['options']);
p4Check($civSize < Registry::SCHEMA_BUDGET, "/civ schema size {$civSize} exceeded budget ".Registry::SCHEMA_BUDGET);
p4Check($civOptions <= Registry::MAX_OPTIONS, "/civ option count {$civOptions} exceeded max ".Registry::MAX_OPTIONS);
$civNames = array_column($civSchema['options'], 'name');
foreach (['verify', 'profile', 'leaderboard'] as $expected) {
    p4Check(in_array($expected, $civNames, true), "/civ schema missing subcommand `{$expected}`");
}

$staffSchema = $fullService->registry->schema(Registry::STAFF_ROOT);
$staffSize = Registry::schemaSize($staffSchema);
$staffOptions = count($staffSchema['options']);
p4Check($staffSize < Registry::SCHEMA_BUDGET, "/civstaff schema size {$staffSize} exceeded budget ".Registry::SCHEMA_BUDGET);
p4Check($staffOptions <= Registry::MAX_OPTIONS, "/civstaff option count {$staffOptions} exceeded max ".Registry::MAX_OPTIONS);

// Hub quick-launch: includes Verify account and caps at 5 buttons for both players and staff (staff still gets Staff panel).
$playerHome = p4CheckPayload($fullService->hub->home(null), 'hub home player');
$playerQuickButtons = array_values(array_filter(p4Walk($playerHome), static fn (array $c): bool => ($c['type'] ?? null) === 2));
p4Check(count($playerQuickButtons) === 5, 'Player hub should cap quick-launch row at 5 buttons, got '.count($playerQuickButtons));
p4Check(in_array(CustomId::run(Verify::KEY), array_column($playerQuickButtons, 'custom_id'), true), 'Player hub missing Verify account quick-launch button');
p4Check(! in_array(CustomId::run(StaffPanel::KEY), array_column($playerQuickButtons, 'custom_id'), true), 'Player hub must not show Staff panel button');

$isAdmin = true;
$staffMember = p4Inert(Member::class);
$staffHome = p4CheckPayload($fullService->hub->home($staffMember), 'hub home staff');
$staffQuickButtons = array_values(array_filter(p4Walk($staffHome), static fn (array $c): bool => ($c['type'] ?? null) === 2));
p4Check(count($staffQuickButtons) === 5, 'Staff hub should cap quick-launch row at 5 buttons, got '.count($staffQuickButtons));
p4Check(in_array(CustomId::run(Verify::KEY), array_column($staffQuickButtons, 'custom_id'), true), 'Staff hub missing Verify account quick-launch button');
p4Check(in_array(CustomId::run(StaffPanel::KEY), array_column($staffQuickButtons, 'custom_id'), true), 'Staff hub must still show Staff panel quick-launch button');

// =========================================================================
// 6. CommandService::verifyOps / profileOps / leaderboardOps live-adapter contracts (offline)
// =========================================================================
$adapterTmp = sys_get_temp_dir().'/civ13-p4-adapter-'.bin2hex(random_bytes(6));
mkdir($adapterTmp.'/SQL', 0777, true);
try {
    file_put_contents($adapterTmp.'/ranking.txt', "30;alice\n12.5;bob\n");
    file_put_contents($adapterTmp.'/SQL/awards.txt', "alice;Capt. Alice;iron cross 2nd class;r1;Victory;2026-03-10\n");

    $bot = p4Inert(\Civ13\Civ13::class);
    $bot->role_ids = ['Verified' => '111', 'Red Faction' => '222'];
    $bot->softbanned = [];
    $bot->ages = ['alice' => '2019-05-01'];
    $bot->civ13_guild_id = '';

    $fakeVerifier = new class() extends \Civ13\Verifier {
        public function __construct()
        {
            (new ReflectionProperty(\Civ13\Verifier::class, 'readOnly'))->setValue($this, false);
            $this->inGame = new \Civ13\InGameVerification();
        }
        public function get(string $discrim, $key): mixed
        {
            if ($discrim === 'discord' && $key === '100000000000000001') {
                return ['discord' => '100000000000000001', 'ss13' => 'alice'];
            }
            if ($discrim === 'ss13' && $key === 'alice') {
                return ['discord' => '100000000000000001', 'ss13' => 'alice'];
            }

            return null;
        }
        public function process(string $ckey, string $discord_id, ?Member $m = null): string
        {
            return "Processed `{$ckey}` for {$discord_id}";
        }
    };
    $bot->verifier = $fakeVerifier;

    $fakeSrv = new class() extends \Civ13\GameServer {
        public function __construct() {}
        public function getRounds(?array $ckeys = [], ?array $rounds = null): array
        {
            return $ckeys === ['alice'] ? ['r1' => [], 'r2' => []] : [];
        }
    };
    (new ReflectionProperty(\Civ13\GameServer::class, 'key'))->setValue($fakeSrv, 'tdm');
    (new ReflectionProperty(\Civ13\GameServer::class, 'name'))->setValue($fakeSrv, 'Civ13 TDM');
    (new ReflectionProperty(\Civ13\GameServer::class, 'basedir'))->setValue($fakeSrv, $adapterTmp);
    $bot->enabled_gameservers = ['tdm' => $fakeSrv];

    $liveVerifyOps = CommandService::verifyOps($bot);
    $liveStatus = $liveVerifyOps['status']('100000000000000001', null);
    p4Check($liveStatus['civ13_ckey'] === 'alice' && $liveStatus['civ13_role'] === false && $liveStatus['read_only'] === false && $liveStatus['softbanned'] === false, 'verifyOps status returned unexpected state');
    p4Check(str_contains($liveVerifyOps['issue_code']('200000000000000002'), 'Verify Discord'), 'verifyOps issue_code did not issue in-game code message');
    p4Check($liveVerifyOps['process_byond']('Bob_1', '200000000000000002', null) === 'Processed `bob1` for 200000000000000002', 'verifyOps process_byond did not sanitize and delegate');

    $liveProfileOps = CommandService::profileOps($bot);
    $liveResolved = $liveProfileOps['resolve']('100000000000000001', null);
    p4Check($liveResolved['ckey'] === 'alice' && $liveResolved['age'] === '2019-05-01' && $liveResolved['discord_id'] === '100000000000000001', 'profileOps resolve failed for verified caller');
    $liveStats = $liveProfileOps['stats']('alice', 'tdm');
    p4Check($liveStats['rank_score'] === 30.0 && $liveStats['rank_position'] === 1 && $liveStats['rank_total'] === 2 && count($liveStats['medals']) === 1 && $liveStats['rounds_played'] === 2 && $liveStats['karma'] === null, 'profileOps stats returned unexpected data: '.json_encode($liveStats));

    $liveLbOps = CommandService::leaderboardOps($bot);
    $liveEntries = $liveLbOps['entries']('tdm');
    p4Check(count($liveEntries) === 2 && $liveEntries[0]['ckey'] === 'alice' && $liveLbOps['caller_ckey']('100000000000000001') === 'alice', 'leaderboardOps entries/caller_ckey failed');
} finally {
    @unlink($adapterTmp.'/ranking.txt');
    @unlink($adapterTmp.'/SQL/awards.txt');
    @rmdir($adapterTmp.'/SQL');
    @rmdir($adapterTmp);
}

echo "PASS phase 4 player CV2 actions: verify, profile, leaderboard, parsers, live-ops adapters, hub quick-launch, /civ schema {$civSize}/".Registry::SCHEMA_BUDGET." chars ({$civOptions}/".Registry::MAX_OPTIONS." options), /civstaff schema {$staffSize}/".Registry::SCHEMA_BUDGET." chars ({$staffOptions}/".Registry::MAX_OPTIONS." options)\n";
