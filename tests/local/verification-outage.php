<?php
declare(strict_types=1);
// Hosted verification outage on a read-only bot: player-join checks degrade instead of failing.
// No bootstrap, .env, sockets, Discord client, or real log files.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13', true);
$loader->addPsr4('Civ14\\', __DIR__.'/../../src/Civ14', true);
use Civ13\Civ13;
use Civ13\Exceptions\VerifierException;
use Discord\Helpers\Collection;
use Discord\Helpers\CollectionInterface;
use Discord\Parts\Embed\Embed;
use Discord\Parts\User\Member;
use Discord\Parts\User\User;
use React\Promise\PromiseInterface;
use function React\Promise\resolve;
set_error_handler(static function (int $severity, string $message, string $file, int $line): never { throw new ErrorException($message, 0, $severity, $file, $line); });
function check(bool $ok, string $why): void { if (!$ok) { throw new RuntimeException($why); } }
function inert(string $class): object { return (new ReflectionClass($class))->newInstanceWithoutConstructor(); }
function row(string $ckey, string $ip, string $cid = ''): array { return compact('ckey', 'ip', 'cid') + ['date' => '2026-01-01']; }
final class DownVerifier extends \Civ13\Verifier {
    public int $calls = 0;
    public function get(string $discrim, $key): mixed { $this->calls++; throw new VerifierException('Hosted verification unavailable'); }
    public function getVerifiedUser(Member|User|array|string|null $input): ?User { throw new VerifierException('Hosted verification unavailable'); }
}
final class UpVerifier extends \Civ13\Verifier {
    public function get(string $discrim, $key): mixed { return $discrim === 'ss13' && $key === 'target' ? ['ss13' => 'target', 'discord' => '123456789012345678'] : null; }
    public function getVerifiedUser(Member|User|array|string|null $input): ?User { return null; }
}
final class OutageEmbed extends Embed {
    public array $captured = [];
    public function setTitle(string $title): self { return $this; }
    public function addFieldValues(string $name, string $value, ?bool $inline = null): self { $this->captured[$name] = $value; return $this; }
}
final class OutageBot extends Civ13 {
    public array $players = [];
    public array $bans = [];
    public array $staff = [];
    public array $issued = [];
    public function playerlogsToCollection(&$log_collection = new Collection([], 'increment'), int &$increment = 0): CollectionInterface { return new Collection($this->players, null); }
    public function bansToCollection($log_collection = new Collection([], 'increment'), int $increment = 0): CollectionInterface { return new Collection($this->bans, null); }
    public function bancheck(string $ckey, bool $bypass = false, bool $use_cache = false): bool { return in_array($ckey, array_column($this->bans, 'ckey'), true); }
    public function getByondAge(string $ckey): string|false { return false; }
    public function getIpData(string $ip): array { return ['countryCode' => 'fixture']; }
    public function createEmbed(?bool $footer = true, int $color = 0xE1452D): Embed { return inert(OutageEmbed::class); }
    public function ban(array $array, ?string $admin = null, string|int|null $server = null, bool $permanent = false): string { $this->issued[] = $array['ckey']; return 'banned '.$array['ckey']; }
}
$logs = new \Monolog\Handler\TestHandler();
$logger = new \Monolog\Logger('offline-outage', [$logs]);
$bot = inert(OutageBot::class);
$bot->logger = $logger;
$bot->verifier = $down = inert(DownVerifier::class);
$bot->permitted = [];
$bot->seen_players = [];
$bot->ages = [];
$bot->blacklisted_regions = [];
$bot->channel_ids = [];
$bot->players = [row('target', '10.1.2.3', 'cid1'), row('altacct', '10.1.2.3', 'cid2')];
$bot->bans = [row('altacct', '10.9.9.9', 'cid2')];

// ckeyinfo keeps log links and ban state, and says verification is unknown.
$info = $bot->ckeyinfo('target');
check($info['verification_unavailable'] === true && $info['verified'] === false && $info['discords'] === [], 'ckeyinfo did not report unknown verification');
check(in_array('altacct', $info['ckeys'], true) && $info['altbanned'] === true && in_array('10.1.2.3', $info['ips'], true), 'ckeyinfo lost log links during an outage');
$embed = $bot->ckeyinfoEmbed('target', $info);
check(str_starts_with($embed->captured['Verified'] ?? '', 'Unknown'), 'ckeyinfo embed claimed a verification result during an outage');

// The join scrutiny no longer throws, and the alt-ban rule still runs without verification.
$moderator = inert(\Civ13\Moderator::class);
$moderator->civ13 = $bot;
$moderator->logger = $logger;
$moderator->scrutinizeCkey('target');
check(in_array('target', $bot->seen_players, true), 'scrutiny did not record the player');
check($logs->hasWarningThatContains('Skipped new-account checks for `target`'), 'scrutiny did not log the skipped verification check');

// Normal operation is unchanged.
$bot->verifier = inert(UpVerifier::class);
$info = $bot->ckeyinfo('target');
check($info['verification_unavailable'] === false && $info['verified'] === true && $info['discords'] === ['123456789012345678'], 'ckeyinfo changed when verification is up');
$embed = $bot->ckeyinfoEmbed('target', $info);
check(($embed->captured['Verified'] ?? '') === 'Yes', 'ckeyinfo embed changed when verification is up');

// Panic bunker treats unknown verification as "do not ban".
$bot->verifier = $down;
$server = inert(\Civ13\GameServer::class);
$server->civ13 = $bot;
$server->logger = $logger;
$server->panic_bunker = true;
$panic = (new ReflectionMethod(\Civ13\GameServer::class, '__panicCheck'))->invoke($server, 'target');
check($panic === false && $logs->hasWarningThatContains('Skipped panic bunker check for `target`'), 'panic bunker failed or banned during an outage');

// Verification's review check cannot pass when linked Discord accounts are unknown.
$verifier = inert(\Civ13\Verifier::class);
$verifier->civ13 = $bot;
$reason = (new ReflectionMethod(\Civ13\Verifier::class, 'reviewCheck'))->invoke($verifier, 'target');
check(is_string($reason) && str_contains($reason, 'temporarily unavailable'), 'review check passed with unknown linked accounts');

echo "PASS verification outage: ckeyinfo degrades, join scrutiny and panic bunker do not throw, review check holds\n";
