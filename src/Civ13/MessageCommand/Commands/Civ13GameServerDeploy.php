<?php
declare(strict_types=1);
namespace Civ13\MessageCommand\Commands;

use Civ13\Local\DeployGate;
use Civ13\Local\GroupDeployControl;
use Civ13\MessageCommand\Civ13GameServerMessageCommand;
use Discord\Parts\Channel\Message;
use React\EventLoop\TimerInterface;
use React\Promise\PromiseInterface;

/**
 * `<key>deploy`: pull the group's host checkout, restart its host service when scripts changed,
 * then restart every region but the gateway (Civ13 group_deploy.py). Staff role (registration),
 * verified account and a one-use confirmation. The deploy runs outside the bot (systemd scope),
 * so a bot restart only stops these progress posts; `<key>deploy status` shows where it is.
 */
final class Civ13GameServerDeploy extends Civ13GameServerMessageCommand
{
    private const POLL_SECONDS = 30;
    private const WATCH_SECONDS = 4 * 3600;
    private ?DeployGate $gate = null;
    private ?TimerInterface $watch = null;

    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        $control = $this->gameserver->deploy;
        $blocked = GroupDeployControl::unavailableText($control, $this->gameserver->deployUnavailable, ($message->author->bot ?? false) || !empty($message->webhook_id));
        if ($blocked !== null || $control === null) { return $this->civ13->reply($message, (string) $blocked); }
        $this->gate ??= new DeployGate("{$this->gameserver->key}deploy");
        $plan = "This deploys **{$this->gameserver->name}**: pull the host checkout (fast-forward only), restart the host service if its scripts changed, "
            .'then restart every region except the gateway on the new build. Players get the usual restart countdown, and the deploy keeps running if the bot restarts.';
        $verified = $this->authorCkey($message) !== null;
        $step = $this->gate->handle((string) ($message->author->id ?? ''), self::messageWithoutCommand($command, $message_filtered), $verified, $plan);
        if ($step['action'] === 'status') {
            return $control->request('status')->then(
                fn (array $status) => $this->civ13->reply($message, GroupDeployControl::describe($status)),
                fn (\Throwable $error) => $this->civ13->reply($message, 'Deploy status unavailable: '.substr($error->getMessage(), 0, 300))
            );
        }
        if ($step['action'] !== 'start') {
            return $this->civ13->reply($message, $step['text']);
        }
        $by = (string) $this->authorCkey($message);
        $this->logger->info("[DEPLOY] {$this->gameserver->key} requested by {$by} ({$message->author->id})");
        return $message->react('⏱️')->then(fn () => $control->request('start', $by))->then(
            function (array $answer) use ($message, $control): PromiseInterface {
                $this->follow($message, $control, (string) $answer['id']);
                $regions = implode(', ', array_map('strval', is_array($answer['regions'] ?? null) ? $answer['regions'] : []));
                return $this->civ13->reply($message, "Deploy {$answer['id']} started for {$regions}. I'll post each step here; `{$this->gameserver->key}deploy status` shows it any time.");
            },
            fn (\Throwable $error) => $this->civ13->reply($message, GroupDeployControl::startFailureText($error, "{$this->gameserver->key}deploy status"))
        );
    }

    /** Posts each new phase in the channel until the deploy finishes (or the bot stops). */
    private function follow(Message $message, GroupDeployControl $control, string $id): void
    {
        if ($this->watch !== null) { $this->loop->cancelTimer($this->watch); }
        $last = '';
        $sending = false;
        $until = time() + self::WATCH_SECONDS;
        $this->watch = $this->loop->addPeriodicTimer(self::POLL_SECONDS, function (TimerInterface $timer) use ($message, $control, $id, &$last, &$sending, $until): void {
            if (time() > $until) {
                $this->loop->cancelTimer($timer);
                $this->watch = null;
                $this->civ13->reply($message, "Stopped following deploy {$id}; it may still be running. Use `{$this->gameserver->key}deploy status`.");
                return;
            }
            if ($sending) { return; } // one poll and one post at a time
            $sending = true;
            $control->request('status')->then(function (array $status) use ($message, $id, &$last, &$sending, $timer): ?PromiseInterface {
                if (($status['id'] ?? null) !== $id) { $sending = false; return null; }
                $line = GroupDeployControl::describe($status);
                $finished = GroupDeployControl::finished($status);
                if ($line === $last) {
                    $sending = false;
                    if ($finished) { $this->loop->cancelTimer($timer); $this->watch = null; }
                    return null;
                }
                // Only a delivered post counts: a failed one is posted again on the next tick.
                return $this->civ13->reply($message, $line)->then(function () use ($line, $finished, &$last, &$sending, $timer): void {
                    $last = $line;
                    $sending = false;
                    if ($finished) {
                        $this->loop->cancelTimer($timer);
                        $this->watch = null;
                    }
                }, function () use (&$sending): void { $sending = false; });
            }, function () use (&$sending): void { $sending = false; }); // a busy or failed poll is tried again on the next tick
        });
    }
}
