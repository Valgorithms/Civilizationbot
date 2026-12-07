<?php
declare(strict_types=1);
// The production tdmdeploy command with injected doubles: no bootstrap, registration, process, game or Discord.
// A recording executor stands in for group_deploy.py, so a denied request is proven never to launch it.
require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
use Civ13\Local\GroupDeployControl;
use React\EventLoop\StreamSelectLoop;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use function React\Promise\resolve;

function commandCheck(bool $ok, string $what): void { if (!$ok) { throw new RuntimeException('deploy command contract failed: '.$what); } }

final class DeployCommandCiv extends \Civ13\Civ13 {
    public array $replies = [];
    public function reply(\Discord\Parts\Channel\Message|\Discord\Parts\Thread\Thread $message, string $content, string $file_name = 'message.txt', bool $prevent_mentions = false): PromiseInterface
    { $this->replies[] = $content; return resolve(null); }
}
final class DeployCommandVerifier extends \Civ13\Verifier {
    public static ?string $ckey = 'admin';
    public function getVerifiedItem(\Discord\Parts\User\Member|\Discord\Parts\User\User|array|string $input): ?array
    { return self::$ckey === null ? null : ['ss13' => self::$ckey]; }
}
final class DeployCommandUser extends \Discord\Parts\User\User {
    public bool $isBot = false;
    public function __get(string $name) { return match ($name) { 'bot' => $this->isBot, 'id' => '111', default => null }; }
    public function __isset($name): bool { return in_array($name, ['bot', 'id'], true); }
}
final class DeployCommandMessage extends \Discord\Parts\Channel\Message {
    public DeployCommandUser $fixtureAuthor;
    public ?string $fixtureWebhook = null;
    public function __get(string $name) { return match ($name) { 'author' => $this->fixtureAuthor, 'webhook_id' => $this->fixtureWebhook, 'id' => '222', default => null }; }
    public function __isset($name): bool { return $name === 'author' || ($name === 'webhook_id' && $this->fixtureWebhook !== null); }
    public function react($emoticon): PromiseInterface { return resolve(null); }
}

$root = sys_get_temp_dir().'/bot-deploy-command-'.bin2hex(random_bytes(8)); mkdir($root, 0700);
try {
    foreach (['python', 'group_deploy.py', 'tdm.json'] as $file) { file_put_contents("{$root}/{$file}", ''); }
    $calls = [];
    $next = null; // Deferred for the next executor call
    $executor = static function (array $argv, int $seconds) use (&$calls, &$next): PromiseInterface { $calls[] = end($argv); return $next->promise(); };
    $control = new GroupDeployControl("{$root}/python", "{$root}/group_deploy.py", "{$root}/tdm.json", 'civ13-tdm-host.service', $executor);

    $civ = (new ReflectionClass(DeployCommandCiv::class))->newInstanceWithoutConstructor();
    $civ->verifier = (new ReflectionClass(DeployCommandVerifier::class))->newInstanceWithoutConstructor();
    $civ->loop = new StreamSelectLoop();
    $civ->logger = new \Monolog\Logger('deploy-command');
    $server = (new ReflectionClass(\Civ13\GameServer::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($server, 'key'))->setValue($server, 'tdm');
    (new ReflectionProperty($server, 'name'))->setValue($server, 'TDM');
    $command = new \Civ13\MessageCommand\Commands\Civ13GameServerDeploy($civ, $server);
    $message = (new ReflectionClass(DeployCommandMessage::class))->newInstanceWithoutConstructor();
    $message->fixtureAuthor = (new ReflectionClass(DeployCommandUser::class))->newInstanceWithoutConstructor();
    $send = static function (string $text) use ($command, $message, $civ): string {
        $civ->replies = [];
        $command($message, 'tdmdeploy', ['message_content' => $text, 'message_content_lower' => strtolower($text)]);
        return implode("\n", $civ->replies);
    };

    // Unavailable adapter: refused with the reason, nothing launched.
    $server->deployUnavailable = 'shard_group needs existing paths';
    commandCheck(str_contains($send('tdmdeploy'), 'not available for this server: shard_group needs existing paths'), 'unavailable adapter');
    $server->deploy = $control;
    $server->deployUnavailable = null;

    // A bot or webhook author never reaches the gate or the script.
    $message->fixtureAuthor->isBot = true;
    $r = $send("tdmdeploy"); commandCheck(str_contains($r, "only takes a person's command"), "bot author: ".$r);
    $message->fixtureAuthor->isBot = false;
    $message->fixtureWebhook = '999';
    commandCheck(str_contains($send('tdmdeploy status'), "only takes a person's command"), 'webhook author');
    $message->fixtureWebhook = null;

    // Unverified staff are refused before any confirmation code exists.
    DeployCommandVerifier::$ckey = null;
    commandCheck(str_contains($send('tdmdeploy'), 'verified staff member'), 'unverified');
    DeployCommandVerifier::$ckey = 'admin';
    commandCheck($calls === [], 'denied requests launched nothing: '.implode(',', $calls));

    // Wrong code: nothing launched.
    $plan = $send('tdmdeploy');
    commandCheck(preg_match('/tdmdeploy confirm ([0-9a-f]{8})/', $plan, $match) === 1, 'plan gives a code');
    commandCheck(str_contains($send('tdmdeploy confirm 00000000'), 'wrong or has expired') && $calls === [], 'wrong code launches nothing');

    // Lost transport after confirmation: unknown outcome, never a start-success reply, no watcher.
    $next = new Deferred();
    $send("tdmdeploy confirm {$match[1]}");
    commandCheck($calls === ['start'], 'confirmed start launched once');
    $next->reject(new RuntimeException('Worker deadline/output exceeded; outcome unknown; inspect receipt before retry'));
    $reply = implode("\n", $civ->replies);
    commandCheck(str_contains($reply, 'outcome unknown') && !str_contains($reply, 'started for'), 'lost transport: '.$reply);

    // The script's own refusal (another deploy running): not started.
    preg_match('/confirm ([0-9a-f]{8})/', $send('tdmdeploy'), $match);
    $next = new Deferred();
    $send("tdmdeploy confirm {$match[1]}");
    $next->resolve(['exit_code' => 1, 'stdout' => json_encode(['ok' => false, 'refused' => 'a deploy is already running (abc)'])]);
    $reply = implode("\n", $civ->replies);
    commandCheck(str_contains($reply, 'Deploy not started: Refused: a deploy is already running') && !str_contains($reply, 'started for'), 'concurrent refusal: '.$reply);

    // Accepted start: success reply names the regions.
    preg_match('/confirm ([0-9a-f]{8})/', $send('tdmdeploy'), $match);
    $next = new Deferred();
    $send("tdmdeploy confirm {$match[1]}");
    $next->resolve(['exit_code' => 0, 'stdout' => json_encode(['ok' => true, 'accepted' => true, 'id' => 'd1', 'regions' => ['barracks', 'battle']])]);
    commandCheck(str_contains(implode("\n", $civ->replies), 'Deploy d1 started for barracks, battle'), 'accepted start');
    commandCheck($calls === ['start', 'start', 'start'], 'one launch per confirmation');

    // Router: the command is registered for the staff role only.
    $source = file_get_contents(__DIR__.'/../../src/Civ13/MessageServiceManager.php');
    commandCheck(preg_match('/offsetSet\("\{\$gameserver->key\}deploy", new Commands\\\\Civ13GameServerDeploy\(\$this->civ13, \$gameserver\), \[\'Ambassador\'\]\)/', $source) === 1, 'Ambassador-only registration');
    echo "PASS deploy command: unavailable adapter, bot/webhook and unverified denial launch nothing, wrong code, lost transport, concurrent refusal, accepted start, staff-only registration\n";
} finally {
    foreach (glob("{$root}/*") ?: [] as $file) { unlink($file); }
    rmdir($root);
}
