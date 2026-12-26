<?php

declare(strict_types=1);

require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';

use Civ13\Command\Actions\StaffPanel;
use Civ13\Command\CommandService;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Registry;
use Discord\Builders\MessageBuilder;
use Discord\Parts\User\Member;

use function React\Promise\reject;
use function React\Promise\resolve;

function p3Check(bool $ok, string $msg): void
{
    if (! $ok) {
        throw new RuntimeException($msg);
    }
}

function p3Settle(\React\Promise\PromiseInterface $p): mixed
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

$canControl = true;
$bunker = false;
$calls = [];
$maps = array_map(static fn (int $i): string => 'MAP_'.$i, range(1, 30));

$ops = [
    'servers' => static fn (): array => [
        ['key' => 'pers', 'name' => 'Persistence', 'status' => 'Online', 'host' => 'Tais', 'players' => 5, 'gaia' => true],
        ['key' => 'tdm', 'name' => 'TDM', 'status' => 'Offline', 'host' => 'Tais', 'players' => 0, 'gaia' => false],
    ],
    'maps' => static fn (): array => $maps,
    'panic_bunker' => static function () use (&$bunker): bool {
        return $bunker;
    },
    'can_control' => static function (?Member $m) use (&$canControl): bool {
        return $canControl;
    },
    'lifecycle' => static function (string $key, string $method) use (&$calls) {
        $calls[] = ['lifecycle', $key, $method];
        if ($method === 'Kill') {
            return reject(new RuntimeException('Timeout'));
        }

        return resolve(['outcome' => 'complete', 'ready' => true]);
    },
    'map_swap' => static function (string $key, string $map, string $actor) use (&$calls) {
        $calls[] = ['map_swap', $key, $map, $actor];

        return resolve('ok');
    },
    'toggle_bunker' => static function () use (&$bunker, &$calls): bool {
        $bunker = ! $bunker;
        $calls[] = ['bunker', $bunker];

        return $bunker;
    },
    'refresh_admins' => static function () use (&$calls) {
        $calls[] = ['admins'];

        return resolve(null);
    },
    'sync_bans' => static function () use (&$calls) {
        $calls[] = ['bans'];

        return resolve(null);
    },
    'fix_roles' => static function () use (&$calls) {
        $calls[] = ['roles'];

        return resolve(null);
    },
];

$isAdmin = false;
$svc = new CommandService(
    static function ($member, array $ranks) use (&$isAdmin): bool {
        return $isAdmin || $ranks === [];
    },
    [
        'status' => static fn () => MessageBuilder::new()->setContent('ok'),
        'world' => static fn () => resolve(null),
        'staff_panel' => $ops,
    ]
);

// 1. Hub quick-launch shortcuts respect permissions (player sees Server/World, not Staff panel; admin sees Staff panel).
$playerHome = json_encode($svc->hub->home(null)->toMessage(), JSON_UNESCAPED_SLASHES);
p3Check(str_contains($playerHome, CustomId::run('server.status')) && str_contains($playerHome, CustomId::run('world.overview')), 'Player home missing quick-launch buttons');
p3Check(! str_contains($playerHome, CustomId::run(StaffPanel::KEY)), 'Non-staff home must not show Staff panel button');

$isAdmin = true;
$staffMember = (new ReflectionClass(Member::class))->newInstanceWithoutConstructor();
$staffHome = json_encode($svc->hub->home($staffMember)->toMessage(), JSON_UNESCAPED_SLASHES);
p3Check(str_contains($staffHome, CustomId::run(StaffPanel::KEY)), 'Staff home should show Staff panel quick-launch button');

// 2. StaffPanel schema fits comfortably under SCHEMA_BUDGET.
$staffSchema = $svc->registry->schema(Registry::STAFF_ROOT);
p3Check(Registry::schemaSize($staffSchema) < Registry::SCHEMA_BUDGET, 'Staff schema exceeded budget');

// 3. Stateless StaffPanel dashboard & two-step confirmation for Restart / Kill / Panic Bunker / Map Swap.
$panel = new StaffPanel($ops);
$dash = p3Settle($panel->run(new Invocation(Invocation::SOURCE_SLASH, '42', null, [])));
$dashJson = json_encode($dash->toMessage(), JSON_UNESCAPED_SLASHES);
p3Check(str_contains($dashJson, 'Staff Control') && str_contains($dashJson, '"type":9') && str_contains($dashJson, CustomId::act(StaffPanel::KEY, 'c_restart_0')), 'Dashboard missing Section header or confirmation-gated Restart button');
p3Check($calls === [], 'Rendering dashboard must not trigger side effects');

// Step 1: clicking Restart shows confirmation card with ZERO side effects.
$confirm = p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'c_restart_0'])));
$confirmJson = json_encode($confirm->toMessage(), JSON_UNESCAPED_SLASHES);
p3Check(str_contains($confirmJson, 'Confirm Restart') && str_contains($confirmJson, CustomId::act(StaffPanel::KEY, 'x_restart_0')), 'Restart click did not show two-step confirmation');
p3Check($calls === [], 'Confirmation prompt must never run the lifecycle action');

// Step 2: revoked permission on confirm refuses execution.
$canControl = false;
$denied = p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'x_restart_0'])));
p3Check($denied->isError() && $calls === [], 'Revoked server-control permission must refuse execution');

// Step 3: authorized confirm executes Restart cleanly.
$canControl = true;
$ran = p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'x_restart_0'])));
$ranJson = json_encode($ran->toMessage(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
p3Check($calls === [['lifecycle', 'pers', 'Restart']] && str_contains($ranJson, 'Done — server is ready.'), 'Confirmed Restart did not execute or report readiness');

// Step 4: timeout/failure preserves operator unknown-outcome recovery guidance.
$failedKill = p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'x_kill_0'])));
p3Check(str_contains(json_encode($failedKill->toMessage(), JSON_UNESCAPED_SLASHES), 'reconcile any pending supervisor operation'), 'Failed Kill lost unknown-outcome recovery instruction');

// Step 5: panic bunker two-step confirmation.
$bunkerConfirm = p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'c_bunker_0'])));
p3Check(str_contains(json_encode($bunkerConfirm->toMessage()), 'Confirm Enable Panic Bunker') && $bunker === false, 'Bunker click mutated without confirmation');
p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'x_bunker_0'])));
p3Check($bunker === true, 'Confirmed bunker toggle did not take effect');

// Step 6: paginated map picker (>25 maps) + two-step map swap confirmation.
$mapPage0 = json_decode(json_encode(p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'm_0_0'])))->toMessage()), true);
p3Check(count($mapPage0['components'][1]['components'][0]['options'] ?? []) === 25, 'Map picker page 0 should have 25 options');
$mapPage1 = json_decode(json_encode(p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'm_0_1'])))->toMessage()), true);
p3Check(count($mapPage1['components'][1]['components'][0]['options'] ?? []) === 5, 'Map picker page 1 should have remaining 5 options');

$mapConfirm = p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'mp_0_0'])));
p3Check(str_contains(json_encode($mapConfirm->toMessage()), 'Confirm Map Swap') && count($calls) === 3, 'Map select mutated without confirmation');
$mapDone = p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'xm_0_0'])));
p3Check(str_contains(json_encode($mapDone->toMessage()), 'MAP_1') && end($calls)[0] === 'map_swap', 'Confirmed map swap did not execute');

// Step 7: maintenance actions work cleanly.
p3Settle($panel->run(new Invocation(Invocation::SOURCE_HUB, '42', null, ['value' => 'o_admins_0'])));
p3Check(end($calls) === ['admins'], 'Update admins button did not fire');

echo "PASS phase 3 hub & staff panel: quick-launch permissions, stateless CustomId panel, two-step confirmations, map pagination, maintenance ops\n";
