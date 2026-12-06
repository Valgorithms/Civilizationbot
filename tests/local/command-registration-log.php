<?php
declare(strict_types=1);

// Command registration debug lines. Uses a recording logger and settled
// promises only: no bot bootstrap, command registration or Discord transport.
$loader = require $argv[1] ?? __DIR__.'/../../vendor/autoload.php';
$loader->addPsr4('Civ13\\', __DIR__.'/../../src/Civ13/', true);

use Civ13\Command\RegistrationLog;
use Psr\Log\AbstractLogger;
use function React\Promise\reject;
use function React\Promise\resolve;

function check(bool $ok, string $what): void { if (!$ok) { throw new RuntimeException("FAIL $what"); } }

$logger = new class extends AbstractLogger {
    public array $lines = [];
    public function log($level, string|\Stringable $message, array $context = []): void { $this->lines[] = [$level, (string) $message]; }
};

// A new slash command: "creating" before, "registered (new)" with the id after.
$result = null;
RegistrationLog::track($logger, 'global', ['name' => 'civ', 'type' => 1], fn () => resolve((object) ['id' => '900']))->then(function ($v) use (&$result) { $result = $v; });
check($result?->id === '900', 'the saved command passes through');
check($logger->lines === [['debug', '[COMMAND] creating global slash command /civ'], ['debug', '[COMMAND REGISTERED] global slash command /civ (new) id 900']], 'new command lines');

// An update of a guild user menu.
$logger->lines = [];
RegistrationLog::track($logger, 'guild', ['name' => 'Ckey Info', 'type' => 2, 'id' => '77'], fn () => resolve((object) ['id' => '77']));
check($logger->lines[0] === ['debug', '[COMMAND] updating guild user menu "Ckey Info"'] && $logger->lines[1] === ['debug', '[COMMAND REGISTERED] guild user menu "Ckey Info" (updated) id 77'], 'update lines');

// A refusal is a warning and the rejection still reaches the caller.
$logger->lines = [];
$error = null;
RegistrationLog::track($logger, 'global', ['name' => 'civstaff'], fn () => reject(new RuntimeException('rate limited')))->then(null, function (Throwable $e) use (&$error) { $error = $e; });
check($error?->getMessage() === 'rate limited', 'the rejection passes through');
check($logger->lines[1] === ['warning', '[COMMAND NOT REGISTERED] global slash command /civstaff: rate limited'], 'refusal is a warning');
check(!in_array('[COMMAND REGISTERED]', array_map(fn ($l) => substr($l[1], 0, 20), $logger->lines), true), 'a refusal never logs as registered');

// Kept as they are, and no logger at all.
$logger->lines = [];
RegistrationLog::unchanged($logger, 'global', ['name' => 'civ'], 'schema unchanged, not saved');
check($logger->lines === [['debug', '[COMMAND UNCHANGED] global slash command /civ, schema unchanged, not saved']], 'unchanged line');
$plain = resolve('x');
$calls = 0;
check(RegistrationLog::track(null, 'global', ['name' => 'civ'], function () use ($plain, &$calls) { ++$calls; return $plain; }) === $plain && $calls === 1, 'no logger still saves exactly once and leaves the promise alone');

// The attempt is logged before the save is sent, and the save runs once.
$logger->lines = [];
$order = [];
$recording = new class($logger, $order) extends AbstractLogger {
    public function __construct(private AbstractLogger $inner, private array &$order) {}
    public function log($level, string|\Stringable $message, array $context = []): void { $this->order[] = 'log'; $this->inner->log($level, $message, $context); }
};
RegistrationLog::track($recording, 'global', ['name' => 'civ'], function () use (&$order) { $order[] = 'save'; return resolve(null); });
check($order === ['log', 'save', 'log'], 'attempt line comes before the save is sent');
$thrown = null;
RegistrationLog::track($logger, 'global', ['name' => 'civ'], function () { throw new RuntimeException('bad schema'); })->then(null, function (Throwable $e) use (&$thrown) { $thrown = $e; });
check($thrown?->getMessage() === 'bad schema' && str_contains(end($logger->lines)[1], 'NOT REGISTERED'), 'a save that throws is logged and rejects');
check(RegistrationLog::label('global', ['name' => 'Report', 'type' => 3]) === 'global message menu "Report"', 'message menu label');

echo "command-registration-log: ok\n";
