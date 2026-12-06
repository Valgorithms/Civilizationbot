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
RegistrationLog::track($logger, 'global', ['name' => 'civ', 'type' => 1], resolve((object) ['id' => '900']))->then(function ($v) use (&$result) { $result = $v; });
check($result?->id === '900', 'the saved command passes through');
check($logger->lines === [['debug', '[COMMAND] creating global slash command /civ'], ['debug', '[COMMAND REGISTERED] global slash command /civ (new) id 900']], 'new command lines');

// An update of a guild user menu.
$logger->lines = [];
RegistrationLog::track($logger, 'guild', ['name' => 'Ckey Info', 'type' => 2, 'id' => '77'], resolve((object) ['id' => '77']));
check($logger->lines[0] === ['debug', '[COMMAND] updating guild user menu "Ckey Info"'] && $logger->lines[1] === ['debug', '[COMMAND REGISTERED] guild user menu "Ckey Info" (updated) id 77'], 'update lines');

// A refusal is a warning and the rejection still reaches the caller.
$logger->lines = [];
$error = null;
RegistrationLog::track($logger, 'global', ['name' => 'civstaff'], reject(new RuntimeException('rate limited')))->then(null, function (Throwable $e) use (&$error) { $error = $e; });
check($error?->getMessage() === 'rate limited', 'the rejection passes through');
check($logger->lines[1] === ['warning', '[COMMAND NOT REGISTERED] global slash command /civstaff: rate limited'], 'refusal is a warning');
check(!in_array('[COMMAND REGISTERED]', array_map(fn ($l) => substr($l[1], 0, 20), $logger->lines), true), 'a refusal never logs as registered');

// Kept as they are, and no logger at all.
$logger->lines = [];
RegistrationLog::unchanged($logger, 'global', ['name' => 'civ'], 'schema unchanged, not saved');
check($logger->lines === [['debug', '[COMMAND UNCHANGED] global slash command /civ, schema unchanged, not saved']], 'unchanged line');
$plain = resolve('x');
check(RegistrationLog::track(null, 'global', ['name' => 'civ'], $plain) === $plain, 'no logger leaves the promise alone');
check(RegistrationLog::label('global', ['name' => 'Report', 'type' => 3]) === 'global message menu "Report"', 'message menu label');

echo "command-registration-log: ok\n";
