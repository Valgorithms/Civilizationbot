<?php
declare(strict_types=1);
// tdmdeploy pieces: SystemdScope argv, the AsyncProcess argument bound, GroupDeployControl with the
// real worker and a stand-in group_deploy.py, and the DeployGate confirmation. No game, no Discord.
require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
foreach (['AsyncProcess', 'SystemdScope', 'GroupDeployControl', 'DeployGate'] as $class) { require_once __DIR__."/../../src/Civ13/Local/{$class}.php"; }
use Civ13\Local\AsyncProcess;
use Civ13\Local\DeployGate;
use Civ13\Local\GroupDeployControl;
use Civ13\Local\SystemdScope;
use React\EventLoop\StreamSelectLoop;
function deployCheck(bool $ok, string $what): void { if (!$ok) { throw new RuntimeException('deploy contract failed: '.$what); } }
$root = sys_get_temp_dir().'/bot-group-deploy-'.bin2hex(random_bytes(8)); mkdir($root, 0700); mkdir($root.'/tmp', 0700);
try {
    // SystemdScope: the bot's cgroup is left behind by a scope; argv is otherwise untouched.
    $system = SystemdScope::create('system', null, '/usr/bin/systemd-run', 0);
    deployCheck($system->wrap(['/usr/bin/python3', 'x.py']) === ['/usr/bin/systemd-run', '--scope', '--quiet', '--collect', '--', '/usr/bin/python3', 'x.py'], 'system scope argv');
    $user = SystemdScope::create('user', '/run/user/1000', '/usr/bin/systemd-run', 1000);
    deployCheck($user->wrap(['a']) === ['/usr/bin/env', 'XDG_RUNTIME_DIR=/run/user/1000', '/usr/bin/systemd-run', '--user', '--scope', '--quiet', '--collect', '--', 'a'], 'user scope argv');
    deployCheck(SystemdScope::create('') === null && SystemdScope::create('none') === null, 'no scope');
    deployCheck(SystemdScope::create('auto', $root.'/no-manager', $root.'/missing-systemd-run', 1000) === null, 'auto without systemd-run');
    file_put_contents($root.'/systemd-run', '');
    deployCheck(SystemdScope::create('auto', $root.'/no-manager', $root.'/systemd-run', 0)?->kind() === 'system', 'auto as root');
    deployCheck(SystemdScope::create('auto', $root.'/no-manager', $root.'/systemd-run', 1000) === null, 'auto without a user manager');
    $why = SystemdScope::unavailableReason('auto', $root.'/no-manager', $root.'/systemd-run', 1000);
    deployCheck(is_string($why) && str_contains($why, 'user@1000.service') && str_contains($why, 'unmask'), 'reason names the masked user manager');
    deployCheck(str_contains((string) SystemdScope::unavailableReason('auto', null, $root.'/missing-systemd-run', 1000), 'missing'), 'reason names a missing systemd-run');
    deployCheck(SystemdScope::unavailableReason('auto', $root.'/no-manager', $root.'/systemd-run', 0) === null, 'no reason as root');
    deployCheck(SystemdScope::unavailableReason('user', $root.'/no-manager', $root.'/systemd-run', 1000) === null, 'reason only for auto');
    mkdir($root.'/manager/systemd', 0700, true);
    deployCheck(SystemdScope::unavailableReason('auto', $root.'/manager', $root.'/systemd-run', 1000) === null, 'no reason with a user manager');
    deployCheck(SystemdScope::create('auto', $root.'/manager', $root.'/systemd-run', 1000)?->kind() === 'user', 'auto with a user manager');
    try { SystemdScope::create('root'); deployCheck(false, 'unknown kind accepted'); } catch (InvalidArgumentException) {}
    $seen = null;
    $wrapped = SystemdScope::executor(static function (array $argv, int $seconds) use (&$seen) { $seen = [$argv, $seconds]; return React\Promise\resolve(null); }, $system);
    $wrapped(['p'], 60);
    deployCheck($seen === [['/usr/bin/systemd-run', '--scope', '--quiet', '--collect', '--', 'p'], 60], 'executor wraps');

    $loop = new StreamSelectLoop();
    // AsyncProcess keeps 8 arguments by default and takes up to 16 when asked (a scope prefix).
    $refused = null;
    (new AsyncProcess($loop, $root.'/tmp'))(array_fill(0, 9, 'x'), 5)->then(null, static function ($e) use (&$refused) { $refused = $e; });
    deployCheck($refused instanceof RuntimeException, 'default bound still 8');
    try { new AsyncProcess($loop, $root.'/tmp', null, 17); deployCheck(false, 'bound over 16 accepted'); } catch (InvalidArgumentException) {}

    // Stand-in group_deploy.py: logs its argv and answers from the config file, keyed by action.
    $script = $root.'/group_deploy.php';
    file_put_contents($script, '<?php $args = array_slice($argv, 1); if (($args[0] ?? null) === "--") { array_shift($args); }'
        .' $config = substr($args[0], 9); $action = end($args); $c = json_decode(file_get_contents($config), true);'
        .' file_put_contents($config.".log", implode(" ", $args).PHP_EOL, FILE_APPEND);'
        .' $answer = $c[$action] ?? "{\"ok\":false,\"refused\":\"no answer\"}"; echo "noise\n", $answer; exit(str_contains($answer, "\"ok\":false") ? 1 : 0);');
    $config = $root.'/tdm.json';
    $record = ['id' => 'abc123', 'phase' => 'done', 'running' => false, 'error' => null, 'before' => str_repeat('a', 40), 'after' => str_repeat('b', 40),
        'scripts_changed' => true, 'host_restarted' => true, 'regions' => ['barracks' => ['phase' => 'done'], 'battle' => ['phase' => 'refused', 'error' => 'another action is still running <@&1>']]];
    file_put_contents($config, json_encode([
        'start' => json_encode(['ok' => true, 'accepted' => true, 'id' => 'abc123', 'regions' => ['barracks', 'battle']]),
        'status' => json_encode(['ok' => true, 'deploy' => $record]),
    ]));
    $launcher = $root.'/python.php';
    file_put_contents($launcher, '<?php ');
    $executor = new AsyncProcess($loop, $root.'/tmp', static fn ($argv, $descriptors, $env) => proc_open(
        array_merge([PHP_BINARY, $argv[3], '--'], array_slice($argv, 4)), $descriptors, $pipes, null, $env, ['bypass_shell' => true]));
    $control = new GroupDeployControl($launcher, $script, $config, 'civ13-tdm-host.service', $executor);
    $run = static function (string $action, string $by = '') use ($control, $loop): array {
        $value = null; $error = null;
        $control->request($action, $by)->then(static function ($v) use (&$value) { $value = $v; }, static function ($e) use (&$error) { $error = $e; });
        $loop->run();
        return [$value, $error];
    };
    [$answer, $error] = $run('start', 'val zar;rm -rf /');
    deployCheck($error === null && $answer['id'] === 'abc123' && $answer['regions'] === ['barracks', 'battle'], 'start accepted');
    [$status, $error] = $run('status');
    deployCheck($error === null && GroupDeployControl::finished($status), 'status record');
    $log = file($config.'.log', FILE_IGNORE_NEW_LINES);
    deployCheck($log[0] === "--config={$config} --host-unit=civ13-tdm-host.service --by=valzarrm-rf start", 'only fixed arguments reach the script: '.$log[0]);
    deployCheck($log[1] === "--config={$config} --host-unit=civ13-tdm-host.service status", 'status argv: '.$log[1]);
    $line = GroupDeployControl::describe($status);
    deployCheck($line === "Deploy abc123: done.\nSource: aaaaaaaaaa → bbbbbbbbbb, host scripts changed.\nHost service restarted.\nRegions: barracks: done; battle: refused (another action is still running 1).", 'describe: '.$line);
    deployCheck(GroupDeployControl::describe([]) === 'No deploy has run yet.', 'empty record');
    deployCheck(!GroupDeployControl::finished(['phase' => 'pulling', 'running' => true]), 'running is not finished');
    file_put_contents($config, json_encode(['start' => json_encode(['ok' => false, 'refused' => 'a deploy is already running (abc123)'])]));
    [, $error] = $run('start');
    deployCheck($error instanceof RuntimeException && $error->getMessage() === 'Refused: a deploy is already running (abc123)', 'refusal text');
    try { $control->argv('restart'); deployCheck(false, 'other action accepted'); } catch (InvalidArgumentException) {}
    try { new GroupDeployControl($launcher, $script, $config, 'x; reboot', $executor); deployCheck(false, 'bad unit accepted'); } catch (InvalidArgumentException) {}

    // Command boundary: an unavailable adapter or a bot/webhook author never reaches the script; only the
    // script's own refusal reads as "not started", a lost or garbled answer as an unknown outcome.
    deployCheck(GroupDeployControl::unavailableText(null, 'shard_group needs existing paths', false) === 'Deploy is not available for this server: shard_group needs existing paths', 'unavailable adapter');
    deployCheck(GroupDeployControl::unavailableText(null, null, false) === 'Deploy is not available for this server.', 'not configured');
    deployCheck(GroupDeployControl::unavailableText($control, null, true) === "Deploy only takes a person's command.", 'automated author refused');
    deployCheck(GroupDeployControl::unavailableText($control, null, false) === null, 'person may deploy');
    deployCheck(str_starts_with(GroupDeployControl::startFailureText(new RuntimeException('Refused: a deploy is already running (abc123)'), 'tdmdeploy status'), 'Deploy not started: Refused'), 'refusal is not started');
    foreach ([new RuntimeException('Worker deadline/output exceeded; outcome unknown; inspect receipt before retry'), new UnexpectedValueException('group_deploy exit 1 with an accepted start'),
        new RuntimeException('Worker busy or invalid bounds')] as $lost) {
        deployCheck(str_starts_with(GroupDeployControl::startFailureText($lost, 'tdmdeploy status'), 'Deploy outcome unknown; it may already be running. Check `tdmdeploy status`'), 'unknown outcome: '.$lost->getMessage());
    }
    // An accepted answer with a nonzero exit is not acceptance.
    file_put_contents($config, json_encode(['start' => json_encode(['ok' => true, 'accepted' => true, 'id' => 'x', 'regions' => []])]));
    file_put_contents($script, str_replace('exit(str_contains($answer, "\\"ok\\":false") ? 1 : 0);', 'exit(3);', file_get_contents($script)));
    [, $error] = $run('start');
    deployCheck($error instanceof UnexpectedValueException && str_contains($error->getMessage(), 'exit 3'), 'nonzero exit with ok start: '.($error?->getMessage() ?? 'none'));
    // Status text is cut on a character boundary.
    $cut = GroupDeployControl::describe(['id' => 'x', 'phase' => 'failed', 'error' => str_repeat('a', 299).'é']);
    deployCheck(mb_check_encoding($cut, 'UTF-8') && str_ends_with($cut, 'Error: '.str_repeat('a', 299)), 'utf-8 cut');

    // DeployGate: explain, then one-use confirmation from the same person within 60 seconds.
    $now = 1000;
    $gate = new DeployGate('tdmdeploy', static function () use (&$now): int { return $now; });
    deployCheck($gate->handle('1', 'status', false, 'plan')['action'] === 'status', 'status needs no verification');
    deployCheck($gate->handle('1', '', false, 'plan')['action'] === 'invalid', 'unverified refused');
    $explain = $gate->handle('1', '', true, 'plan');
    deployCheck($explain['action'] === 'explain' && preg_match('/tdmdeploy confirm ([0-9a-f]{8})/', $explain['text'], $match) === 1, 'explain hands out a code');
    deployCheck($gate->handle('2', "confirm {$match[1]}", true, 'plan')['action'] === 'invalid', 'another person cannot confirm');
    deployCheck($gate->handle('1', 'confirm 00000000', true, 'plan')['action'] === 'invalid', 'wrong code');
    deployCheck($gate->handle('1', "confirm {$match[1]}", true, 'plan')['action'] === 'start', 'confirmed');
    deployCheck($gate->handle('1', "confirm {$match[1]}", true, 'plan')['action'] === 'invalid', 'code is one use');
    $gate->handle('1', '', true, 'plan');
    preg_match('/confirm ([0-9a-f]{8})/', $gate->handle('1', '', true, 'plan')['text'], $match);
    $now += 61;
    deployCheck($gate->handle('1', "confirm {$match[1]}", true, 'plan')['action'] === 'invalid', 'code expires');
    deployCheck($gate->handle('1', 'now please', true, 'plan')['action'] === 'invalid', 'free text refused');
    echo "group deploy contract passed\n";
} finally {
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) { foreach (scandir($path) as $entry) { if ($entry !== '.' && $entry !== '..') { $remove($path.'/'.$entry); } } rmdir($path); }
        elseif (file_exists($path) || is_link($path)) { unlink($path); }
    };
    $remove($root);
}
