<?php
declare(strict_types=1);
namespace Civ13\Local;

/**
 * The one-use confirmation in front of `<key>deploy`: the first call explains what will
 * happen and hands out a token; `confirm <token>` from the same person within 60 seconds
 * is the only thing that starts a deploy. Pure: no Discord, no process, an injected clock.
 */
final class DeployGate
{
    public const TTL = 60;
    /** @var array<string, array{token: string, expires: int}> */
    private array $pending = [];

    public function __construct(private string $command, private $clock = null)
    {
        $this->clock ??= static fn (): int => time();
    }

    /**
     * @return array{action: string, text: string} action is "status", "start" (confirmed), "explain", "cancel" or "invalid"
     */
    public function handle(string $actor, string $input, bool $verified, string $plan): array
    {
        $now = ($this->clock)();
        foreach ($this->pending as $key => $request) { if ($request['expires'] <= $now) { unset($this->pending[$key]); } }
        $parts = preg_split('/\s+/', trim($input), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $verb = strtolower($parts[0] ?? '');
        if ($verb === 'status' && count($parts) === 1) { return ['action' => 'status', 'text' => '']; }
        if (!$verified) { return ['action' => 'invalid', 'text' => 'Only a verified staff member can deploy. Verify your BYOND account first.']; }
        if ($verb === 'cancel' && count($parts) === 1) {
            unset($this->pending[$actor]);
            return ['action' => 'cancel', 'text' => 'Pending deploy confirmation canceled. A deploy already started keeps going.'];
        }
        if ($verb === '' ) {
            $token = bin2hex(random_bytes(4));
            $this->pending[$actor] = ['token' => $token, 'expires' => $now + self::TTL];
            return ['action' => 'explain', 'text' => $plan."\nTo go ahead, send `{$this->command} confirm {$token}` within ".self::TTL.' seconds.'];
        }
        if ($verb === 'confirm' && count($parts) === 2) {
            $request = $this->pending[$actor] ?? null;
            if ($request === null || !hash_equals($request['token'], strtolower($parts[1]))) {
                return ['action' => 'invalid', 'text' => "That confirmation is wrong or has expired. Send `{$this->command}` again."];
            }
            unset($this->pending[$actor]);
            return ['action' => 'start', 'text' => ''];
        }
        return ['action' => 'invalid', 'text' => "Use `{$this->command}`, `{$this->command} confirm <code>`, `{$this->command} status` or `{$this->command} cancel`."];
    }
}
