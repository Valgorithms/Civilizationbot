<?php
declare(strict_types=1);
namespace Civ13;

/** Shell-free PHP child plan; the supervisor owns only the process handle it creates. */
final class PortableProcess
{
    public static function argv(string $php, string $root): array
    {
        if (!PortableProfile::absolute($php) || !is_file($php) || !is_file($root.'/bot.php')) { throw new \InvalidArgumentException('Explicit PHP executable and bot entry required'); }
        // Xdebug traces print call arguments, such as the bot token, so the bot always runs with it off.
        return [$php, '-d', 'xdebug.mode=off', '-d', 'zend.exception_ignore_args=1', $root.'/bot.php'];
    }

    public static function start(array $argv, string $state, callable $spawn): mixed
    {
        // argv array + bypass_shell works on Windows and Unix; never sudo/nohup/cmd.
        return $spawn($argv, [0=>['pipe','r'],1=>['file',$state.'/stdout.log','a'],2=>['file',$state.'/stderr.log','a']], $state, ['bypass_shell'=>true]);
    }

    /** Hold the returned handle for the lifetime of the child. */
    public static function lock(string $state): mixed
    {
        $handle = @fopen($state.'/bot.lock', 'c+');
        if (!$handle) { throw new \RuntimeException('Portable state lock unavailable'); }
        // status() holds the lock for a moment to probe it; retry briefly so a probe never
        // makes a starting bot or a reloading supervisor think another instance owns it.
        for ($attempt = 0; !flock($handle, LOCK_EX | LOCK_NB); $attempt++) {
            if ($attempt >= 10) { fclose($handle); throw new \RuntimeException('Portable instance already running'); }
            usleep(25000);
        }
        return $handle;
    }

    /**
     * Read-only state for the launcher. running probes the instance lock (held by the live bot
     * for its lifetime) and releases it at once; the markers say what the supervisor will do next.
     * A state directory whose lock file cannot be opened is an error, not a running bot.
     */
    public static function status(string $state): array
    {
        $handle = @fopen($state.'/bot.lock', 'c+');
        if (!$handle) { throw new \RuntimeException('Portable state lock unavailable'); }
        // Single non-blocking attempt, released at once; lock() retries around this window.
        $running = !flock($handle, LOCK_EX | LOCK_NB);
        if (!$running) { flock($handle, LOCK_UN); }
        fclose($handle);
        return ['running'=>$running,'stop_pending'=>is_file($state.'/stop.request'),'reload_pending'=>is_file($state.'/reload.request'),
                'state_dir'=>$state,'stdout_log'=>$state.'/stdout.log','stderr_log'=>$state.'/stderr.log'];
    }

    public static function requestStop(string $state): void
    {
        $stream = @fopen($state.'/stop.request', 'x');
        if ($stream === false) { throw new \RuntimeException('Stop already requested or state unavailable'); }
        fclose($stream);
    }

    /** Ask the foreground supervisor to relaunch after this child exits, rereading the profile. */
    public static function requestReload(string $state): void
    {
        $stream = @fopen($state.'/reload.request', 'x');
        if ($stream === false) { throw new \RuntimeException('Reload already requested or state unavailable'); }
        fclose($stream);
    }

    /** One-use: true only if a reload was requested and the marker was removed. */
    public static function consumeReload(string $state): bool
    {
        return is_file($state.'/reload.request') && unlink($state.'/reload.request');
    }
}
