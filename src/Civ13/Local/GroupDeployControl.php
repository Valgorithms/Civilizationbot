<?php
declare(strict_types=1);
namespace Civ13\Local;
use React\Promise\PromiseInterface;

/**
 * Calls Civ13's scripts/shard-group/group_deploy.py: the one-step deploy of a
 * shard group (pull the host checkout, restart the host service when scripts
 * changed, restart every region but the gateway). `start` is accepted within
 * seconds and finishes in the script's detached worker; `status` reads its
 * record. Only a fixed action, the group config, the host unit and a plain
 * "who asked" label reach the script.
 *
 * The executor should run the script in a systemd scope (SystemdScope), so the
 * worker it leaves behind is outside the bot's cgroup and a bot restart cannot
 * end a deploy halfway.
 */
final class GroupDeployControl
{
    public const ACTIONS = ['start', 'status'];

    public function __construct(private string $python, private string $script, private string $config, private ?string $hostUnit, private $execute)
    {
        foreach ([$python, $script, $config] as $path) {
            if (!str_starts_with($path, '/') || !is_file($path)) { throw new \InvalidArgumentException('deploy needs existing absolute python, script and config paths'); }
        }
        if (is_link($script) || is_link($config)) { throw new \InvalidArgumentException('deploy script and config must not be links'); }
        if ($hostUnit !== null && !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.@-]{0,80}\.service$/D', $hostUnit)) { throw new \InvalidArgumentException('deploy host_unit must be a plain *.service name'); }
        if (!is_callable($execute)) { throw new \InvalidArgumentException('Async executor required'); }
    }

    /** @return string[] */
    public function argv(string $action, string $by = ''): array
    {
        if (!in_array($action, self::ACTIONS, true)) { throw new \InvalidArgumentException('Unsupported deploy action'); }
        $argv = [$this->python, '-I', '-B', $this->script, '--config='.$this->config];
        if ($this->hostUnit !== null) { $argv[] = '--host-unit='.$this->hostUnit; }
        if ($action === 'start') {
            $label = substr(preg_replace('/[^A-Za-z0-9_.@-]/', '', $by) ?? '', 0, 64);
            if ($label !== '') { $argv[] = '--by='.$label; }
        }
        $argv[] = $action;
        return $argv;
    }

    /** start resolves with ['accepted' => true, 'id' => ..., 'regions' => [...]]; status with the deploy record. */
    public function request(string $action, string $by = ''): PromiseInterface
    {
        $promise = ($this->execute)($this->argv($action, $by), 60);
        if (!$promise instanceof PromiseInterface) { throw new \LogicException('Async executor required'); }
        return $promise->then(static function (array $result) use ($action): array {
            if (!is_int($result['exit_code'] ?? null) || !is_string($result['stdout'] ?? null)) { throw new \UnexpectedValueException('Invalid deploy transport result'); }
            $lines = preg_split('/\R/', trim($result['stdout'])) ?: [];
            $data = json_decode((string) end($lines), true, 32);
            if (!is_array($data) || !is_bool($data['ok'] ?? null)) { throw new \UnexpectedValueException('group_deploy gave no JSON answer (exit '.$result['exit_code'].')'); }
            if (!$data['ok']) { throw new \RuntimeException('Refused: '.substr(is_string($data['refused'] ?? null) ? $data['refused'] : 'unknown reason', 0, 300)); }
            if ($action === 'status') {
                if (!is_array($data['deploy'] ?? null)) { throw new \UnexpectedValueException('group_deploy status has no deploy record'); }
                return $data['deploy'];
            }
            if ($result['exit_code'] !== 0) { throw new \UnexpectedValueException('group_deploy exit '.$result['exit_code'].' with an accepted start'); }
            if (($data['accepted'] ?? null) !== true || !is_string($data['id'] ?? null)) { throw new \UnexpectedValueException('group_deploy did not accept the deploy'); }
            return $data;
        });
    }

    private static function clean(mixed $text, int $length): string
    {
        return is_string($text) ? mb_strcut(preg_replace('/[^\p{L}\p{M}\p{N} \-\'().,:;\/_=+#]/u', '', $text) ?? '', 0, $length, 'UTF-8') : '';
    }

    /**
     * The reply for a start that did not resolve. Only the script's own refusal means nothing started; a
     * timeout, oversized output or unreadable answer leaves the outcome unknown, so point at status.
     */
    public static function startFailureText(\Throwable $error, string $statusCommand): string
    {
        $detail = substr($error->getMessage(), 0, 300);
        if ($error instanceof \RuntimeException && !$error instanceof \UnexpectedValueException && str_starts_with($error->getMessage(), 'Refused: ')) {
            return 'Deploy not started: '.$detail;
        }
        return "Deploy outcome unknown; it may already be running. Check `{$statusCommand}` before trying again: {$detail}";
    }

    /** Why a deploy command cannot run at all, or null when it can. */
    public static function unavailableText(?self $control, ?string $reason, bool $automated): ?string
    {
        if ($control === null) { return 'Deploy is not available for this server'.($reason ? ': '.substr($reason, 0, 300) : '.'); }
        if ($automated) { return 'Deploy only takes a person\'s command.'; }
        return null;
    }

    /** True once the deploy has finished, well or badly. */
    public static function finished(array $status): bool
    {
        return in_array($status['phase'] ?? null, ['done', 'failed'], true) && !($status['running'] ?? false);
    }

    /** A few lines for Discord from a status record. */
    public static function describe(array $status): string
    {
        if (!isset($status['phase'])) { return 'No deploy has run yet.'; }
        $phase = self::clean($status['phase'], 60);
        $lines = ['Deploy '.self::clean($status['id'] ?? '', 16).": {$phase}".(($status['running'] ?? false) ? ' (running)' : '').'.'];
        if (($status['error'] ?? null) !== null && self::clean($status['error'], 300) !== '') { $lines[] = 'Error: '.self::clean($status['error'], 300); }
        $before = self::clean($status['before'] ?? '', 40);
        $after = self::clean($status['after'] ?? '', 40);
        if ($after !== '') {
            $lines[] = 'Source: '.($before !== '' && $before !== $after ? substr($before, 0, 10).' → ' : '').substr($after, 0, 10)
                .($before === $after ? ' (already current)' : '').(($status['scripts_changed'] ?? false) ? ', host scripts changed' : '').'.';
        }
        if (($status['host_restarted'] ?? false) === true) { $lines[] = 'Host service restarted.'; }
        $regions = [];
        foreach (is_array($status['regions'] ?? null) ? array_slice($status['regions'], 0, 16, true) : [] as $name => $region) {
            if (!is_array($region)) { continue; }
            $line = self::clean((string) $name, 32).': '.self::clean($region['phase'] ?? '?', 20);
            if (self::clean($region['error'] ?? '', 150) !== '') { $line .= ' ('.self::clean($region['error'], 150).')'; }
            $regions[] = $line;
        }
        if ($regions) { $lines[] = 'Regions: '.implode('; ', $regions).'.'; }
        return implode("\n", $lines);
    }
}
