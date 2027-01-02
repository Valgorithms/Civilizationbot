<?php

declare(strict_types=1);

/*
 * This file is a part of the Civilizationbot project.
 *
 * Copyright (c) 2021-present Valithor Obsidion <valithor@civ13.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace Civ13;

use Civ13\Config\BadwordsConfig;
use Civ13\Config\BotConfigBuilder;
use Discord\Discord;
use Discord\Stats;
use Discord\WebSockets\Intents;
use Exception;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Psr\Http\Message\ServerRequestInterface;
use React\EventLoop\Loop;
use React\Filesystem\Factory as FilesystemFactory;
use React\Http\Browser;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\Connector;
use React\Socket\SocketServer;
use VerifierServer\Server as VerifierServer;

use function React\Async\async;
use function React\Promise\set_rejection_handler;

// Stack traces never carry call arguments: the Discord client is built with the bot token,
// and an argument list in a logged trace would write that token into the logs.
ini_set('zend.exception_ignore_args', '1');
if (set_error_handler(static function (int $errno, string $errstr, ?string $errfile = null, ?int $errline = null): bool {
    if (error_reporting() & $errno) {
        error_log("PHP error $errno: $errstr in " . ($errfile ?? '?') . ':' . ($errline ?? 0));
    }

    return true;
}) !== null) {
    restore_error_handler();
}
if (set_exception_handler(static function (\Throwable $e): void {
    error_log('PHP uncaught ' . $e::class . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL . $e->getTraceAsString());
    exit(255);
}) !== null) {
    restore_exception_handler();
}
if (extension_loaded('xdebug') && ! in_array((string) ini_get('xdebug.mode'), ['', 'off'], true)) {
    error_log('Xdebug is on (xdebug.mode=' . ini_get('xdebug.mode') . '): its fatal-error traces can show the bot token. Start the bot with -d xdebug.mode=off.');
}

define('CIVILIZATIONBOT_START', microtime(true));
ini_set('display_errors', 1);
error_reporting(E_ALL);

set_time_limit(0);
ignore_user_abort(true);
ini_set('max_execution_time', 0);
ini_set('memory_limit', '-1');
define('MAIN_INCLUDED', 1);

$baseDir = (static function (): string {
    $seen = [];
    foreach ([\Phar::running(false) ?: null, __FILE__, \getcwd() ?: null] as $start) {
        if ($start === null) {
            continue;
        }
        $dir = \is_dir($start) ? $start : \dirname((string) \preg_replace('#^phar://#', '', $start));
        for ($i = 0; $i < 12; $i++) {
            if (isset($seen[$dir])) {
                break;
            }
            $seen[$dir] = true;
            if (\is_file($dir . '/vendor/autoload.php') || \is_file($dir . '/.env')) {
                return $dir;
            }
            if (($up = \dirname($dir)) === $dir) {
                break;
            }
            $dir = $up;
        }
    }

    return \getcwd() ?: __DIR__;
})();

function loadEnv(string $filePath, bool $explicit = false): array
{
    if (! file_exists($filePath)) {
        throw new Exception('The .env file does not exist.');
    }
    $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $trimmedLines = array_map('trim', $lines);
    $filteredLines = array_filter($trimmedLines, static fn ($line) => $line && ! str_starts_with($line, '#'));

    $names = [];
    array_walk($filteredLines, static function ($line) use ($explicit, &$names): void {
        [$name, $value] = array_map('trim', explode('=', $line, 2));
        $names[] = $name;
        if ($explicit || ! array_key_exists($name, $_ENV)) {
            putenv(sprintf('%s=%s', $name, $value));
        }
    });

    return $names;
}

require_once __DIR__ . '/src/Civ13/PortableProfile.php';
require_once __DIR__ . '/src/Civ13/PortableProcess.php';
require_once __DIR__ . '/src/Civ13/DefaultBranchGuard.php';
require_once __DIR__ . '/src/Civ13/LogLevelSetting.php';

$portable = null;
$portableLock = null;
$portablePath = getenv('CIVILIZATIONBOT_PROFILE');
if (PHP_OS_FAMILY === 'Windows' && ! $portablePath) {
    throw new \RuntimeException('Windows requires an explicit portable profile; default production configuration is not permitted');
}
if ($portablePath) {
    if (defined('CIVILIZATIONBOT_PACKAGED_PROFILE')) {
        $portable = CIVILIZATIONBOT_PACKAGED_PROFILE;
        PortableProfile::assertRoot($portable, CIVILIZATIONBOT_PACKAGED_SOURCE_ROOT);
    } else {
        try {
            DefaultBranchGuard::verify(__DIR__);
        } catch (\RuntimeException $sourceCheck) {
            fwrite(STDERR, 'Source check warning (starting anyway): ' . $sourceCheck->getMessage() . PHP_EOL);
        }
        $portable = PortableProfile::load($portablePath);
        PortableProfile::assertRoot($portable, __DIR__);
    }
    $baseDir = __DIR__;
    $errors = PortableProfile::preflight($portable, extension_loaded(...), PHP_VERSION, __DIR__);
    if ($errors !== []) {
        throw new \RuntimeException(implode('; ', $errors));
    }
    $portableLock = PortableProcess::lock($portable['state_dir']);
    if (is_file($portable['state_dir'] . '/stop.request')) {
        throw new \RuntimeException('Unresolved stop request; inspect previous instance before starting');
    }
    chdir($portable['state_dir']);
}

if (! $autoloader = require file_exists(__DIR__ . '/vendor/autoload.php') ? __DIR__ . '/vendor/autoload.php' : $baseDir . '/vendor/autoload.php') {
    throw new \Exception('Composer autoloader not found. Run `composer install`, or keep the binary inside the project directory.');
}

if ($portable !== null) {
    $adminSyncOptions = PortableProfile::runtimeOptions($portable);
    $adminSyncSettings = $adminSyncOptions['admin_file_sync'];
    if ($adminSyncSettings['enabled'] === true) {
        \Civ13\AdminFileSync::validateConfiguration(
            $adminSyncSettings,
            $adminSyncSettings['admin_file'] ?? '',
            $adminSyncOptions['civ13_guild_id'],
            $adminSyncOptions['role_ids']
        );
    }
    unset($adminSyncOptions, $adminSyncSettings);
}

$loadedNames = loadEnv($portable['env_file'] ?? $baseDir . '/.env', $portable !== null);
if ($portable !== null && (! in_array('TOKEN', $loadedNames, true) || ! getenv('TOKEN'))) {
    throw new \RuntimeException('Separate profile environment must explicitly supply TOKEN');
}

if ($portable === null) {
    file_put_contents($baseDir . '/output.log', '');
}
[$logLevelName, $logLevelWarning] = LogLevelSetting::resolve($portable['log_level'] ?? null, getenv('LOG_LEVEL'));
$logLevel = Level::fromName($logLevelName);
$fileHandler = (new StreamHandler(($portable['state_dir'] ?? $baseDir) . '/output.log', $logLevel))->setFormatter(new LineFormatter(null, null, true, true, true));
$stdoutHandler = (new StreamHandler('php://stdout', $logLevel))->setFormatter(new LineFormatter(null, null, true, true, true));
$logger = new Logger('Civ13', [$fileHandler, $stdoutHandler]);
Loop::addPeriodicTimer(60 * 10, static fn () => $logger->reset());
if ($logLevelWarning !== null) {
    $logger->warning($logLevelWarning);
}
$logger->notice('Log level: ' . $logLevelName);
$logger->info('Loading configurations for the bot...');
set_rejection_handler(static function (\Throwable $e) use ($logger): void {
    if ($e->getMessage() !== 'Cannot resume a fiber that is not suspended') {
        $logger->warning("Unhandled Promise Rejection: {$e->getMessage()} [{$e->getFile()}:{$e->getLine()}] " . str_replace('#', '\n#', $e->getTraceAsString()));
    }
});

$dns = '8.8.8.8';
$discord = new Discord([
    'loop' => Loop::get(),
    'logger' => $logger,
    'socket_options' => ['dns' => $dns],
    'dnsConfig' => $dns,
    'token' => getenv('TOKEN'),
    'loadAllMembers' => true,
    'storeMessages' => true,
    'intents' => Intents::getAllIntents(),
    'disableVoiceClient' => true,
    'useTransportCompression' => false,
    'usePayloadCompression' => true,
]);

$stats = Stats::new($discord);
$browser = new Browser(new Connector(['dns' => $dns], Loop::get()), Loop::get());
$filesystem = FilesystemFactory::create();
include $baseDir . '/variable_functions.php';

if ($portable === null) {
    $civ13_ip = gethostbyname('www.civ13.com');
    $vzg_ip = gethostbyname('www.valzargaming.com');
    $val_ip = gethostbyname('www.valgorithms.com');
    $http_whitelist = [$civ13_ip, $vzg_ip, $val_ip];
} else {
    $http_whitelist = ['127.0.0.1'];
}

$webapi = null;
$socket = null;

// Portable profiles supply their arrays below; never evaluate production defaults.
if ($portable === null) { // Production server defaults only.
    require_once __DIR__ . '/src/Civ13/Config/BadwordsConfig.php';
    require_once __DIR__ . '/src/Civ13/Config/BotConfigBuilder.php';
    $ic_badwords = $ooc_badwords = BadwordsConfig::defaults();
    $options = BotConfigBuilder::baseOptions($ooc_badwords);
    $civ13_server_settings = BotConfigBuilder::productionServers($civ13_ip, $vzg_ip);
    $civ14_server_settings = BotConfigBuilder::civ14Servers($civ13_ip);
} else {
    $ic_badwords = $ooc_badwords = [];
    $options = [];
    $civ13_server_settings = [];
    $civ14_server_settings = [];
}

$hidden_options = [
    'loop' => Loop::get(),
    'discord' => $discord,
    'browser' => $browser,
    'filesystem' => $filesystem,
    'logger' => $logger,
    'stats' => $stats,

    'webapi' => &$webapi,
    'socket' => &$socket,
    'web_address' => getenv('web_address') ?: 'www.civ13.com',
    'http_port' => intval(getenv('http_port')) ?: 55555,
    'http_key' => getenv('WEBAPI_TOKEN') ?: 'CHANGEME',
    'ingame_verify_key' => getenv('INGAME_VERIFY_TOKEN') ?: '',
    'http_whitelist' => $http_whitelist,
    'civ_token' => getenv('CIV_TOKEN') ?: 'CHANGEME',
    'civ13_server_settings' => $civ13_server_settings,
    'functions' => [
        'init' => [
            'status_changer_timer' => $status_changer_timer,
            'status_changer_random' => $status_changer_random,
        ],
        'misc' => [],
    ],
];
if ($portable !== null) {
    $options = PortableProfile::runtimeOptions($portable);
    $hidden_options['http_key'] = PortableProfile::environmentValue('WEBAPI_TOKEN', $loadedNames);
    $hidden_options['civ_token'] = PortableProfile::environmentValue('CIV_TOKEN', $loadedNames);
    $hidden_options['ingame_verify_key'] = PortableProfile::environmentValue('INGAME_VERIFY_TOKEN', $loadedNames);
    $civ13_server_settings = $portable['servers'];
    $civ14_server_settings = [];
    $hidden_options['civ13_server_settings'] = $civ13_server_settings;
    $hidden_options['http_whitelist'] = ['127.0.0.1'];
    $hidden_options['web_address'] = '127.0.0.1';
    $hidden_options['http_port'] = $portable['http_port'];
    $hidden_options['functions'] = [];
    $options['webserver_url'] = '127.0.0.1';
}
$options = array_merge($options, $hidden_options);
if ($portable !== null) {
    Loop::addPeriodicTimer(1, static function () use (&$civ13, $portable): void {
        if (is_file($portable['state_dir'] . '/stop.request')) {
            PortableProcess::consumeReload($portable['state_dir']);
            unlink($portable['state_dir'] . '/stop.request');
            if ($civ13 !== null) {
                $civ13->stop();
            } else {
                Loop::stop();
            }
        }
    });
}

$civ13 = null;
$global_error_handler = async(function (int $errno, string $errstr, ?string $errfile, ?int $errline) use (&$civ13, &$logger, &$testing): void {
    /** @var ?Civ13 $civ13 */
    if (
        $civ13
        && isset($civ13->channel_ids['staff_bot'])
        && ($channel = $civ13->discord->getChannel($civ13->channel_ids['staff_bot']))
        && ! str_ends_with($errstr, 'Connection timed out')
        && ! str_ends_with($errstr, '(Connection timed out)')
        && ! str_ends_with($errstr, 'Connection refused')
        && ! str_contains($errstr, '(Connection refused)')
        && ! str_ends_with($errstr, '(A connection attempt failed because the connected party did not properly respond after a period of time, or established connection failed because connected host has failed to respond)')
        && ! str_ends_with($errstr, 'No route to host')
        && ! str_ends_with($errstr, 'No address associated with hostname')
        && ! str_ends_with($errstr, 'Temporary failure in name resolution')
        && ! str_ends_with($errstr, 'Bad Gateway')
        && ! str_ends_with($errstr, '(Network is unreachable)')
    ) {
        $msg = sprintf("[%d] Fatal error on `%s:%d`: %s\nBacktrace:\n", $errno, $errfile, $errline, $errstr);
        $backtrace = implode("\n", array_map(static fn ($trace) => ($trace['file'] ?? '') . ':' . ($trace['line'] ?? '') . ($trace['function'] ?? ''), debug_backtrace()));
        $logger->error($msg . $backtrace);
        if ($testing) {
            return;
        }
        if (isset($civ13->technician_id) && $techId = $civ13->technician_id) {
            $msg = "<@{$techId}>, $msg";
        }
        $civ13->sendMessage($channel, $civ13::createBuilder()->setContent($msg)->addFileFromContent('error.txt', $msg . PHP_EOL . $backtrace));
    }
});

set_error_handler(static function (int $errno, string $errstr, ?string $errfile = null, ?int $errline = null) use ($global_error_handler): bool {
    if (error_reporting() & $errno) {
        $global_error_handler($errno, $errstr, $errfile, $errline);
    }

    return true;
});

$socket = new SocketServer(
    sprintf('%s:%s', $portable !== null ? '127.0.0.1' : '0.0.0.0', $portable['http_port'] ?? (getenv('http_port') ?: 55555)),
    ['tcp' => ['so_reuseport' => true]],
    Loop::get()
);

$webapi = new HttpServer(Loop::get(), async(function (ServerRequestInterface $request) use (&$civ13, &$logger): Response {
    /** @var ?Civ13 $civ13 */
    if (! $civ13 || ! $civ13 instanceof Civ13) {
        $logger->warning('Civ13 instance not found. Please check the server settings.');

        return new Response(Response::STATUS_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/plain'], 'Service Unavailable');
    }
    if (! isset($civ13->httpServiceManager)) {
        $logger->warning('HttpServiceManager not found. Please check the server settings.');

        return new Response(Response::STATUS_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/plain'], 'Service Unavailable');
    }
    if (! $civ13->ready) {
        return new Response(Response::STATUS_SERVICE_UNAVAILABLE, ['Content-Type' => 'text/plain'], 'Service Not Yet Ready');
    }

    return $civ13->httpServiceManager->handle($request);
}));

$webapi->listen($socket);
$webapi->on('error', static function (Exception $e) use ($logger, &$civ13, $socket): void {
    $error = $e->getMessage();
    if (str_starts_with($error, 'Received request with invalid protocol version')) {
        return;
    }
    $logger->error("API error: {$error} [{$e->getFile()}:{$e->getLine()}] " . str_replace('#', '\n#', $e->getTraceAsString()));
    if (str_starts_with($error, 'The response callback')) {
        $logger->info('Restarting due to error in HttpServer API...');
        if (! getenv('testing') && isset($civ13->channel_ids['staff_bot']) && $channel = $civ13->discord->getChannel($civ13->channel_ids['staff_bot'])) {
            $builder = Civ13::createBuilder()
                ->setContent('Restarting due to error in HttpServer API...')
                ->addFileFromContent('httpserver_error.txt', preg_replace('/(?<=key=)[^&]+/', '********', $error));
            $channel->sendMessage($builder);
        }
        $socket->close();
        if (! isset($civ13->timers['restart'])) {
            $civ13->timers['restart'] = Loop::addTimer(5, static fn () => $civ13->restart());
        }
    }
});

Loop::futureTick(async(static function () use (&$civ13, &$logger, $options, $civ13_server_settings, $civ14_server_settings, $portable): void {
    $verifier_server = null;
    if ($portable === null) {
        $verifier_server = new VerifierServer(
            getenv('VERIFIER_HOST_ADDR'),
            intval(getenv('VERIFIER_HOST_PORT'))
        );
        $verifier_server->init(Loop::get());
        $verifier_server->setLogger($logger);
        $verifier_server->setState([
            getenv('CIV_TOKEN'),
            getenv('VERIFIER_STORAGE_TYPE') ?: 'filesystem',
            getenv('VERIFIER_JSON_PATH') ?: 'json/verified.json',
        ]);
        $verifier_server->setSS14State([
            getenv('CIV_TOKEN'),
            getenv('SS14_VERIFIER_STORAGE_TYPE') ?: 'filesystem',
            getenv('SS14_VERIFIER_JSON_PATH') ?: 'json/ss14verified.json',
        ]);
        $verifier_server->setSS14OAuth2Endpoint(
            getenv('SS14_OAUTH2_CLIENT_ID'),
            getenv('SS14_OAUTH2_CLIENT_SECRET')
        );
        $verifier_server->setDiscordOAuth2Endpoint(
            getenv('dwa_client_id'),
            getenv('dwa_client_secret')
        );
    }
    $civ13 = new Civ13(
        $options,
        $civ13_server_settings,
        $civ14_server_settings,
        $verifier_server
    );
    $civ13->run();
}));
