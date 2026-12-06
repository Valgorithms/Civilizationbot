<?php
declare(strict_types=1);
// Pure checks for the optional God rank: no bot bootstrap, Discord, network or file writes.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\AdminListRenderer;
use Civ13\GameServer;

function godCheck(bool $ok, string $message): void {
    if (! $ok) { throw new RuntimeException($message); }
}

$roleIds = []; $i = 0;
foreach (GameServer::ADMIN_PERMISSIONS as $name => $_) { $roleIds[$name] = '88000000000000000'.(++$i); }

godCheck(GameServer::adminPermissions($roleIds) === GameServer::ADMIN_PERMISSIONS, 'Unmapped God role added a rank');
foreach (['', 'abc', '0123456789012345678', '12345'] as $bad) {
    godCheck(GameServer::adminPermissions($roleIds + ['God' => $bad]) === GameServer::ADMIN_PERMISSIONS, 'Malformed God role ID accepted');
}
godCheck(GameServer::adminPermissions($roleIds + ['God' => $roleIds['Admin']]) === GameServer::ADMIN_PERMISSIONS, 'God role sharing a staff role ID accepted');

$roleIds['God'] = '880000000000000099';
$permissions = GameServer::adminPermissions($roleIds);
godCheck(array_key_last($permissions) === 'God' && $permissions['God'] === ['God', '0'], 'God must be the last rank with rights 0');
godCheck(array_slice($permissions, 0, count(GameServer::ADMIN_PERMISSIONS), true) === GameServer::ADMIN_PERMISSIONS, 'Staff rank order changed');

$alpha = '990000000000000001'; $beta = '990000000000000002'; $gamma = '990000000000000003';
$verified = [['discord' => $alpha, 'ss13' => 'Fake.Alpha'], ['discord' => $beta, 'ss13' => 'Fake Beta'], ['discord' => $gamma, 'ss13' => 'FakeGamma']];
$members = [
    ['id' => $alpha, 'roles' => [$roleIds['God']]],
    ['id' => $beta, 'roles' => [$roleIds['God'], $roleIds['Admin']]],
    ['id' => $gamma, 'roles' => []],
];
$expected = "fakealpha;God;0|||\nfakebeta;Admin;16254|||\n";
godCheck(AdminListRenderer::render($verified, $members, $roleIds, $permissions) === $expected, 'God line or staff precedence wrong');
godCheck(AdminListRenderer::render($verified, $members, $roleIds, GameServer::ADMIN_PERMISSIONS) === "fakebeta;Admin;16254|||\n", 'God written without the God rank');

// The live sync drops God while its role is missing from the guild instead of failing the staff list.
$drop = new ReflectionMethod(\Civ13\AdminFileSync::class, 'permissions');
godCheck($drop->invoke(null, $roleIds, ['roles' => array_values(array_diff($roleIds, [$roleIds['God']]))]) === GameServer::ADMIN_PERMISSIONS, 'Missing God role not dropped');
godCheck($drop->invoke(null, $roleIds, ['roles' => array_values($roleIds)]) === $permissions, 'Present God role dropped');

echo "god-role: ok\n";
