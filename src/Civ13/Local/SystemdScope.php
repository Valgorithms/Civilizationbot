<?php
declare(strict_types=1);
namespace Civ13\Local;

/**
 * Runs a host script in a systemd scope of its own, so whatever it leaves running
 * (a shard_group.py action worker, a deploy worker, a DreamDaemon it starts) is not
 * in the bot's cgroup. Without this, `systemctl restart civilizationbot` or a crash
 * that systemd cleans up (KillMode=control-group) ends a restart or deploy halfway
 * and takes down any world it started: nohup, disown and new sessions do not leave
 * a cgroup.
 *
 * kind "system" (the bot runs as root) uses the system manager; "user" uses the bot
 * user's own manager, found through runtime_dir; "auto" picks system for root, else
 * user when that manager runs, else none. "" or "none" leaves argv as it is.
 * `systemd-run --scope` runs the command in the foreground, so its stdout and exit
 * code reach the caller unchanged.
 */
final class SystemdScope
{
    public const KINDS = ['', 'none', 'auto', 'system', 'user'];

    private function __construct(private string $kind, private ?string $runtimeDir, private string $systemdRun) {}

    /** @return self|null null when no scope is used */
    public static function create(string $kind, ?string $runtimeDir = null, string $systemdRun = '/usr/bin/systemd-run', ?int $uid = null): ?self
    {
        if (!in_array($kind, self::KINDS, true)) { throw new \InvalidArgumentException('systemd_scope must be "", none, auto, system or user'); }
        if (!str_starts_with($systemdRun, '/')) { throw new \InvalidArgumentException('systemd-run path must be absolute'); }
        $uid ??= function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if ($kind === 'auto') {
            if (PHP_OS_FAMILY === 'Windows' || !is_file($systemdRun)) { return null; }
            $kind = $uid === 0 ? 'system' : (is_dir(($runtimeDir ?? "/run/user/{$uid}").'/systemd') ? 'user' : '');
        }
        if ($kind === '' || $kind === 'none') { return null; }
        if ($kind === 'user') {
            $runtimeDir ??= "/run/user/{$uid}";
            if (!str_starts_with($runtimeDir, '/')) { throw new \InvalidArgumentException('systemd runtime_dir must be absolute'); }
        }
        return new self($kind, $kind === 'user' ? $runtimeDir : null, $systemdRun);
    }

    /**
     * Why "auto" found no scope, in words for the log with the fix, or null when it finds one (or the kind
     * is not "auto"). The common case on a host where the bot runs as a user: that user's manager is not
     * running, because lingering is off or user@<uid>.service is masked (civ13.com, 2026-12-20).
     */
    public static function unavailableReason(string $kind, ?string $runtimeDir = null, string $systemdRun = '/usr/bin/systemd-run', ?int $uid = null): ?string
    {
        if ($kind !== 'auto') { return null; }
        if (PHP_OS_FAMILY === 'Windows') { return 'systemd scopes are Linux only'; }
        if (!is_file($systemdRun)) { return "{$systemdRun} is missing"; }
        $uid ??= function_exists('posix_geteuid') ? posix_geteuid() : getmyuid();
        if ($uid === 0) { return null; }
        $manager = ($runtimeDir ?? "/run/user/{$uid}").'/systemd';
        if (is_dir($manager)) { return null; }
        return "the bot user's systemd manager is not running ({$manager} is missing). As root: `loginctl enable-linger <user>`,"
            ." and if `systemctl status user@{$uid}.service` says masked, `systemctl unmask user@{$uid}.service` and"
            ." `systemctl start user@{$uid}.service`. Starting the manager does not move what already runs in the bot's"
            ." cgroup: before restarting the bot, let running host actions finish and check that no world is in it"
            ." (`grep civilizationbot /proc/<pid>/cgroup`), or stop and save those worlds first and start them again after";
    }

    public function kind(): string { return $this->kind; }

    /** @param string[] $argv @return string[] */
    public function wrap(array $argv): array
    {
        // AsyncProcess passes only PATH; the user manager is found through XDG_RUNTIME_DIR.
        $prefix = $this->kind === 'user'
            ? ['/usr/bin/env', 'XDG_RUNTIME_DIR='.$this->runtimeDir, $this->systemdRun, '--user']
            : [$this->systemdRun];
        return array_merge($prefix, ['--scope', '--quiet', '--collect', '--'], $argv);
    }

    /** An executor like AsyncProcess's that wraps every argv first. */
    public static function executor(callable $execute, ?self $scope): callable
    {
        return $scope === null ? $execute : static fn (array $argv, int $seconds) => $execute($scope->wrap($argv), $seconds);
    }
}
