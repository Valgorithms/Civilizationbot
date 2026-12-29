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

use Exception;
use Clue\React\Redis\Factory as Redis;
use Discord\Discord;
use Discord\Stats;
use Discord\Helpers\CacheConfig;
use Discord\WebSockets\Intents;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use React\EventLoop\Loop;
use React\Filesystem\Factory as FilesystemFactory;
use React\Http\Browser;
use React\Socket\Connector;
use WyriHaximus\React\Cache\Redis as RedisCache;

use function React\Async\async;
use function React\Promise\set_rejection_handler;

// Stack traces never carry call arguments: the Discord client is built with the bot token,
// and an argument list in a logged trace would write that token into the logs.
ini_set('zend.exception_ignore_args', '1');
// Xdebug's develop mode prints its own stack trace, with every argument, for each notice or
// uncaught exception, whatever zend.exception_ignore_args says. Until the full error handler
// below takes over, report notices and uncaught exceptions as one line each, never as a trace.
// A handler set by whoever included this file (a test harness) is kept.
if (set_error_handler(static function (int $errno, string $errstr, ?string $errfile = null, ?int $errline = null): bool {
    if (error_reporting() & $errno) {
        error_log("PHP error $errno: $errstr in ".($errfile ?? '?').':'.($errline ?? 0));
    }

    return true;
}) !== null) {
    restore_error_handler();
}
if (set_exception_handler(static function (\Throwable $e): void {
    error_log('PHP uncaught '.$e::class.': '.$e->getMessage().' in '.$e->getFile().':'.$e->getLine().PHP_EOL.$e->getTraceAsString());
    exit(255);
}) !== null) {
    restore_exception_handler();
}
if (extension_loaded('xdebug') && ! in_array((string) ini_get('xdebug.mode'), ['', 'off'], true)) {
    // Fatal errors bypass both handlers; only Xdebug being off keeps their traces argument-free.
    error_log('Xdebug is on (xdebug.mode='.ini_get('xdebug.mode').'): its fatal-error traces can show the bot token. Start the bot with -d xdebug.mode=off.');
}

define('CIVILIZATIONBOT_START', microtime(true));
ini_set('display_errors', 1);
error_reporting(E_ALL);

set_time_limit(0);
ignore_user_abort(true);
ini_set('max_execution_time', 0);
ini_set('memory_limit', '-1'); // Unlimited memory usage
define('MAIN_INCLUDED', 1); // Token and SQL credential files may be protected locally and require this to be defined to access

//if (! $token_included = require getcwd() . '/token.php') // $token
//throw new \Exception('Token file not found. Create a file named token.php in the root directory with the bot token.');
/**
 * The project base directory. Works when run as `php bot.php` from the repo, and
 * when run as a phpacker/phpmicro binary (nested under
 * `bin/build/<name>/<platform>/`) launched directly or from a shortcut, from any
 * working directory: walk up from the real executable path, then the working
 * directory, to the first ancestor with `vendor/autoload.php` or a `.env`.
 */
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
            if (\is_file($dir.'/vendor/autoload.php') || \is_file($dir.'/.env')) {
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
    $filteredLines = array_filter($trimmedLines, fn ($line) => $line && ! str_starts_with($line, '#'));

    $names = [];
    array_walk($filteredLines, function ($line) use ($explicit, &$names) {
        [$name, $value] = array_map('trim', explode('=', $line, 2));
        $names[] = $name;
        if ($explicit || ! array_key_exists($name, $_ENV)) {
            putenv(sprintf('%s=%s', $name, $value));
        }
    });
    return $names;
}
require_once __DIR__.'/src/Civ13/PortableProfile.php';
require_once __DIR__.'/src/Civ13/PortableProcess.php';
require_once __DIR__.'/src/Civ13/DefaultBranchGuard.php';
require_once __DIR__.'/src/Civ13/LogLevelSetting.php';
$portable = null;
$portableLock = null;
$portablePath = getenv('CIVILIZATIONBOT_PROFILE');
if (PHP_OS_FAMILY === 'Windows' && !$portablePath) {
    throw new \RuntimeException('Windows requires an explicit portable profile; default production configuration is not permitted');
}
if ($portablePath) {
    if (defined('CIVILIZATIONBOT_PACKAGED_PROFILE')) {
        // The immutable entry already verified fresh main and exact source/lock binding.
        $portable = CIVILIZATIONBOT_PACKAGED_PROFILE;
        PortableProfile::assertRoot($portable, CIVILIZATIONBOT_PACKAGED_SOURCE_ROOT);
    } else {
        // Before profile credentials, Composer, sockets or Discord. A failed source check is a warning,
        // never a boot blocker; the launcher's Update / Repair and update fix what it reports.
        try { \Civ13\DefaultBranchGuard::verify(__DIR__); }
        catch (\RuntimeException $sourceCheck) { fwrite(STDERR, 'Source check warning (starting anyway): '.$sourceCheck->getMessage().PHP_EOL); }
        $portable = PortableProfile::load($portablePath);
        PortableProfile::assertRoot($portable, __DIR__);
    }
    $baseDir = __DIR__;
    $errors = PortableProfile::preflight($portable, extension_loaded(...), PHP_VERSION, __DIR__);
    if ($errors !== []) { throw new \RuntimeException(implode('; ', $errors)); }
    $portableLock = \Civ13\PortableProcess::lock($portable['state_dir']);
    if (is_file($portable['state_dir'].'/stop.request')) { throw new \RuntimeException('Unresolved stop request; inspect previous instance before starting'); }
    chdir($portable['state_dir']);
}
if (! $autoloader = require file_exists(__DIR__.'/vendor/autoload.php') ? __DIR__.'/vendor/autoload.php' : $baseDir.'/vendor/autoload.php') {
    throw new \Exception('Composer autoloader not found. Run `composer install`, or keep the binary inside the project directory.');
}
// Pure admin-sync preflight uses existing GameServer rank keys after Composer is available.
if ($portable !== null) {
    $adminSyncOptions = PortableProfile::runtimeOptions($portable);
    $adminSyncSettings = $adminSyncOptions['admin_file_sync'];
    if ($adminSyncSettings['enabled'] === true) {
        \Civ13\AdminFileSync::validateConfiguration($adminSyncSettings, $adminSyncSettings['admin_file'] ?? '',
            $adminSyncOptions['civ13_guild_id'], $adminSyncOptions['role_ids']);
    }
    unset($adminSyncOptions, $adminSyncSettings);
}
$loadedNames = loadEnv($portable['env_file'] ?? $baseDir.'/.env', $portable !== null);
if ($portable !== null && (!in_array('TOKEN', $loadedNames, true) || !getenv('TOKEN'))) { throw new \RuntimeException('Separate profile environment must explicitly supply TOKEN'); }

if ($portable === null) { file_put_contents($baseDir.'/output.log', ''); } // Clear the contents of 'output.log'
// Profile log_level (set from the launcher's Civilizationbot tab), else LOG_LEVEL, else info. Never blocks boot.
[$logLevelName, $logLevelWarning] = \Civ13\LogLevelSetting::resolve($portable['log_level'] ?? null, getenv('LOG_LEVEL'));
$logLevel = Level::fromName($logLevelName);
$fileHandler = (new StreamHandler(($portable['state_dir'] ?? $baseDir).'/output.log', $logLevel))->setFormatter(new LineFormatter(null, null, true, true, true));
$stdoutHandler = (new StreamHandler('php://stdout', $logLevel))->setFormatter(new LineFormatter(null, null, true, true, true));
$logger = new Logger('Civ13', [$fileHandler, $stdoutHandler]);
Loop::addPeriodicTimer(60 * 10, fn () => $logger->reset()); // Flush all buffers every 10 minutes
if ($logLevelWarning !== null) { $logger->warning($logLevelWarning); }
$logger->notice('Log level: '.$logLevelName);
$logger->info('Loading configurations for the bot...');
set_rejection_handler(function (\Throwable $e) use ($logger) {
    if ($e->getMessage() !== 'Cannot resume a fiber that is not suspended') {
        $logger->warning("Unhandled Promise Rejection: {$e->getMessage()} [{$e->getFile()}:{$e->getLine()}] ".str_replace('#', '\n#', $e->getTraceAsString()));
    }
});

// One nameserver for Discord and the shared Browser, so neither runs the
// blocking system DNS lookup (its WMIC probe fails on current Windows).
$dns = '8.8.8.8';
$discord = new Discord([
    'loop' => Loop::get(),
    'logger' => $logger,
    /*
    'cache' => new CacheConfig(
        $interface = new RedisCache(
            (new Redis(Loop::get()))->createLazyClient('127.0.0.1:6379'),
            'dphp:cache:
        '),
        $compress = true, // Enable compression if desired
        $sweep = false // Disable automatic cache sweeping if desired
    ),
    */
    'socket_options' => [
        'dns' => $dns, // can change dns
    ],
    // Without this DiscordPHP runs the blocking system DNS lookup, whose WMIC probe
    // raises a PHP deprecation on current Windows during this very constructor call.
    'dnsConfig' => $dns,
    'token' => getenv('TOKEN'),
    'loadAllMembers' => true,
    'storeMessages' => true, // Because why not?
    'intents' => Intents::getAllIntents(),
    'disableVoiceClient' => true,
    'useTransportCompression' => false, // Disable zlib-stream
    'usePayloadCompression' => true,
]);

$stats = Stats::new($discord);
$browser = new Browser(new Connector(['dns' => $dns], Loop::get()), Loop::get());
$filesystem = FilesystemFactory::create();
include $baseDir.'/variable_functions.php';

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

/* Format:
    'word' => 'bad word' // Bad word to look for
    'duration' => duration ['1 minute', '1 hour', '1 day', '1 week', '1 month', '999 years'] // Duration of the ban
    'reason' => 'reason' // Reason for the ban
    'category' => rule category ['racism/discrimination', 'toxic', 'advertisement'] // Used to group bad words together by category
    'method' => detection method ['exact', 'str_contains', 'str_ends_with', 'str_starts_with'] // Exact ignores partial matches, str_contains matches partial matches, etc.
    'warnings' => 1 // Number of warnings before a ban
*/
$ic_badwords = $ooc_badwords = [
    //['word' => 'badwordtestmessage', 'duration' => '1 minute', 'reason' => 'Violated server rule.', 'category' => 'test', 'method' => 'str_contains', 'warnings' => 1], // Used to test the system

    ['word' => 'beaner',      'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
    ['word' => 'chink',       'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
    ['word' => 'coon',        'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'exact', 'warnings' => 1],
    ['word' => 'fag',         'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
    ['word' => 'gook',        'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
    ['word' => 'kike',        'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
    ['word' => 'nigg',        'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
    ['word' => 'nlgg',        'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
    ['word' => 'niqq',        'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
    ['word' => 'tranny',      'duration' => '1 month',  'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],

    ['word' => 'cunt',        'duration' => '1 minute',  'reason' => 'You must not be toxic or too agitated in any OOC communication channels.', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 5],
    ['word' => 'retard',      'duration' => '1 minute',  'reason' => 'You must not be toxic or too agitated in any OOC communication channels.', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 5],
    ['word' => 'stfu',        'duration' => '1 minute',  'reason' => 'You must not be toxic or too agitated in any OOC communication channels.', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 5],
    ['word' => 'kys',         'duration' => '1 week',    'reason' => 'You must not be toxic or too agitated in any OOC communication channels.', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 1], // This is more severe than the others, so ban after only one warning

    ['word' => 'penis',       'duration' => '1 month',  'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'str_contains', 'warnings' => 1], // This is more severe than the others, so ban after only one warning
    ['word' => 'vagina',      'duration' => '1 month',  'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'str_contains', 'warnings' => 1], // This is more severe than the others, so ban after only one warning
    ['word' => 'sex',         'duration' => '1 month',  'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'exact', 'warnings' => 1], // This is more severe than the others, so ban after only one warning
    ['word' => 'cum',         'duration' => '1 month',  'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'exact', 'warnings' => 1], // This is more severe than the others, so ban after only one warning
    ['word' => 'rape',        'duration' => '1 month',  'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'exact', 'warnings' => 1], // This is more severe than the others, so ban after only one warning
    ['word' => 'bbc',         'duration' => '1 month',  'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'exact', 'warnings' => 1], // This is more severe than the others, so ban after only one warning

    ['word' => 'discord.gg',  'duration' => '1 month', 'reason' => 'You must not post unauthorized Discord invitation links in any OOC communication channels.', 'category' => 'advertisement', 'method' => 'str_contains', 'warnings' => 2],
    ['word' => 'discord.com', 'duration' => '1 month', 'reason' => 'You must not post unauthorized Discord invitation links in any OOC communication channels.', 'category' => 'advertisement', 'method' => 'str_contains', 'warnings' => 2],
    
    ['word' => 'RU',          'duration' => '2 minutes', 'reason' => 'только английский.', 'category' => 'language', 'method' => 'russian',  'warnings' => 2],
    ['word' => 'CN',          'duration' => '2 minutes', 'reason' => '仅英语.',             'category' => 'language', 'method' => 'chinese',  'warnings' => 2],
    ['word' => 'KR',          'duration' => '2 minutes', 'reason' => '영어로만 제공.',       'category' => 'language', 'method' => 'korean',   'warnings' => 2],
];
$options = [
    'github' => 'https://github.com/VZGCoders/Civilizationbot',
    'command_symbol' => '@Civilizationbot',
    'owner_id' => '196253985072611328', // Taislin
    'technician_id' => '116927250145869826', // Valithor
    'civ13_guild_id' => '468979034571931648', // Civ13
    'discord_invite' => 'https://civ13.com/discord',
    'discord_formatted' => 'civ13.com slash discord',
    'rules' => 'civ13.com slash rules',
    'gitdir' => '/home/civ13/civ13-git', // Path to the git repository
    'legacy' => true, // Whether to use the filesystem or SQL database system
    'moderate' => true, // Whether to moderate in-game chat
    // The Verify URL is where verification requests are sent to and where the verification list is retrieved from
    // The website must return valid json when no parameters are passed to it and MUST allow POST requests including 'token', 'ckey', and 'discord'
    // Reach out to Valithor if you need help setting up your website
    'webserver_url' => 'www.valzargaming.com',
    //'verify_url' => 'http://valzargaming.com:8080/verified/', // Leave this blank if you do not want to use the webserver, ckeys will be stored locally as provisional
    'verify_url' => getenv('VERIFIER_HOST_ADDR').':'.getenv('VERIFIER_HOST_PORT').'/verified/', // Local/Integrated Verifier Server
    // 'serverinfo_url' => '', // URL of the serverinfo.json file, defaults to the webserver if left blank
    // 'launcher_directory' => ['civ13.com' => ['tdm', 'nomads']], // Opt-in public status; see docs/launcher-directory.md
    // 'launcher_directory_status_targets' => [], // Separate opt-in status-only inventory; never enables GameServer/pers
    // OOC and join-screen chat through Social SDK lobbies, with the channel relay kept (linked false) and as the
    // cap fallback; see docs/social-lobbies.md. Unknown or disabled servers are ignored.
    'social_lobbies' => [
        'tdm:ooc' => ['linked' => false],
        'tdm:lobby' => ['linked' => false],
        'fortress:ooc' => ['linked' => false],
        'fortress:lobby' => ['linked' => false],
    ],
    // 'calendar_sync' => require $baseDir.'/config/calendar.example.php', // Inactive example; see docs/community-calendar.md
    'ooc_badwords' => $ooc_badwords,
    'ic_badwords' => $ic_badwords,
    'folders' => [
        // 'typespess_path' => '/home/civ13/civ13-typespess',
        'ss14_basedir' => '/home/civ13/civ14',
    ],
    'files' => [ // Server-specific file paths MUST start with the server name as defined in civ13_server_settings unless otherwise specified
        // 'typespess_launch_server_path' => '/home/civ13/civ13-typespess/scripts/launch_server.sh',
    ],
    'channel_ids' => [
        //'get-approved' => '690025163634376738', #get-approved (Deprecated)
        'bot-stuff' => '932431238894092309', #bot-stuff
        'information' => '857295113071362069', #information
        'webserver-status' => '1106967195092783104', #webserver-{status}
        'verifier-status' => '1231988255470125117', #verifier-{status}
        'staff_bot' => '712685552155230278', // #staff-bot
        'parole_logs' => '985606778916048966', // #parole-logs (for tracking)
        'parole_notif' => '977715818731294790', // #parole-notif (for login/logout notifications)
        'email' => '1225600172336353430', // #email
        'ban_appeals' => '1019718839749062687', #ban-appeals
        'mail' => '1579361638614573066', // #mail: each player's private mail thread (notices, clips, and server mail)
        'tickets' => '1583997272415281282', // #tickets: one private thread per admin help (docs/admin-help-tickets.md)
    ],
    'role_ids' => [ // The keys in this array must directly correspond to the expected role names and as defined in GameServer.php. Do not alter these keys unless you know what you are doing.
        /* Discord Staff Roles */
        'Owner' => '468980650914086913', // Discord Server Owner
        'Chief Technical Officer' => '791450326455681034', // Debug Host / Database admin
        'Host' => '677873806513274880', // Server Host
        'Head Admin' => '487608503553490965', // Deprecation TBD
        //'Manager' => '496004389950193667', // Deprecated
        'Ambassador' => '792826030796308503', // High Staff
        //'Supervisor' => '561770271300911105', // Deprecated
        'Admin' => '468982360659066912',
        //'Moderator' => '823302316743589938', // Deprecated
        //'Mentor' => '469297467918254085', // Deprecated
        'Parolemin' => '743971427929030748', // Parole Admin
        'God' => '1579000926205640714', // Staff-played god players: writes `ckey;God;0` (no staff rights); staff roles always win.
        /* Discord Player Roles */
        'SS14 Verified' => '1352299214326992937', // SS14 Verified
        'Verified' => '468982790772228127', // Verified
        'Banished' => '710328377210306641', // Banned in-game
        'Permabanished' => '1126137099209425017', // Permanently banned in-game
        'Paroled' => '745336314689355796', // On parole
        
        /* Factions */
        'Red Faction' => '1132678312301428886', // Redmenia
        'Blue Faction' => '1132678353070067802', // Blugoslavia
        'Faction Organizer' => '1089060051425165362', // Admin / Faction Organizer
        /* Notification pings */
        'mapswap' => '1200520534262284288', // Map Swap Ping
        'round_start' => '1110597830403424328', // Round Start Ping
        '2+' => '981963719804346418', // LowPopStart
        '15+' => '981963721817620511', // 15+ Popping
        '30+' => '981963696895062106', // 30+ Popping
        /* Game Roles */
        'TDM' => '753768519203684445',
        'Nomads' => '753768513671397427',
        'Persistence' => '1564841892145922120',
        'Fortress' => '1583982461757554769',
        'Hotel Delphine' => '1586544091028660326',
        'Outbreak' => '1586544093276676136',
        'Deep Crew' => '1586544095323754729',
        'Kepler Station' => '1586544097584349336',
        'Sol Zero' => '1586889023253905551',
        'MTG' => '1586889173351010487',
    ],
];
$options['welcome_message'] = 'Welcome to the Civ13 Discord Server! Please read the rules and verify your account using the `/civ verify` slash command. For Civ13, click **Get in-game code**, then enter the code in game with the **Verify Discord** verb in the OOC tab. For Civ14, follow the steps it shows.'; // . ' Failure to verify in a timely manner will result in an automatic removal from the server.';
/*
foreach (['а', 'б', 'в', 'г', 'д', 'е', 'ё', 'ж', 'з', 'и', 'й', 'к', 'л', 'м', 'н', 'о', 'п', 'р', 'с', 'т', 'у', 'ф', 'х', 'ц', 'ч', 'ш', 'щ', 'ъ', 'ы', 'ь', 'э', 'ю', 'я', 'і', 'ї', 'є'] as $char) { // // Ban use of Cyrillic characters
    $arr = ['word' => $char, 'duration' => '999 years', 'reason' => 'только английский.', 'category' => 'language', 'method' => 'str_contains', 'warnings' => 2];
    $options['ooc_badwords'][] = $arr;
    $options['ic_badwords'][] = $arr;
}
*/

// Write editable configurations to a single JSON file

//$json = json_encode($options, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
//file_put_contents("config.json", $json);

// Load configurations from the JSON file
/*
$loadedData = [];
$json = file_get_contents("config.json");
$loadedData = json_decode($json, true);
foreach ($loadedData as $key => $value) $options[$key] = $value;
*/

// Portable profiles supply their arrays below; never evaluate production defaults.
if ($portable === null) { // Production server defaults only.
//TODO: Move this to a separate file, like .env
$civ13_server_settings = [ // Server specific settings, listed in the order in which they appear on the VZG server list.
    'tdm' => [
        'supported' => true,
        'enabled' => true,
        'name' => 'TDM',
        //'key' => 'tdm',
        'ip' => $civ13_ip,
        'port' => '1714',
        'host' => 'Taislin',
        'panic_bunker' => false,
        'log_attacks' => false,
        'legacy' => true,
        'moderate' => true,
        'legacy_relay' => false,
        'basedir' => '/home/civ13/civ13-tdm',
        // DreamDaemon runs under this systemd unit (Civ13 scripts/README.md, "Supervised hosting"); a non-root bot uses sudo -n for start/stop/restart.
        // Replaced below by the Barracks region once the sharded TDM group (tdm.json) is set up on the box.
        'systemd' => ['enabled' => true, 'unit' => 'civ13-tdm.service'],
        'play' => ['url' => 'https://civ13.com/tdm/'], // Status Play button (docs/server-play-button.md)
        // Primary channels
        'discussion' => '799952134426591273',
        'playercount' => '1048777462898761789',
        // Chat relay channels
        'ooc' => '1107016184328622233',
        'lobby' => '1107021760483831988',
        'asay' => '1107016769169801216',
        'ic' => '1121531682198138920',
        // Log channels
        'transit' => '1107020747622326313',
        'adminlog' => '1107024305927225455',
        'debug' => '1106248157798600715',
        'garbage' => '1107018726307528735',
        'runtime' => '1107017103883632792',
        'attack' => '1107017830160936980',
    ],
    'nomads' => [ // This is the endpoint you'll add to config.txt, (e.g. WEBHOOK_ADDRESS http://127.0.0.1:55555/webhook/nomads)
        'supported' => true, // Whether the server is supported by the remote webserver
        'enabled' => true, // Whether the server should have commands handled by the bot
        'name' => 'Nomads', // Name of the server and the prefix of the playercount channel (e.g. nomads-999)
        //'key' => 'nomads', // This must match the top-level key in the civ13_server_settings array
        'ip' => $civ13_ip, // IP of the server
        'port' => '1715', // Port of the server
        'host' => 'Taislin', // Host of the server
        'panic_bunker' => true, // Panic mode will ban all users who are not verified
        'log_attacks' => true, // Only recommended to set to false to mitigate logging spam
        'legacy' => true, // Legacy mode will use the file system instead of an SQL database
        'moderate' => true, // Whether chat moderation is enabled
        'legacy_relay' => false, // How messages are relayed to the server
        'basedir' => '/home/civ13/civ13-rp', // Base directory of the server
        'play' => ['url' => 'https://civ13.com/nomads/'], // Status Play button (docs/server-play-button.md)
        // Primary channels
        'discussion' => '799952084505067581', // #nomads
        'playercount' => '1048777424894185484', // nomads-#
        // Chat relay channels
        'ooc' => '1110001963405418616', // #ooc-nomads
        'lobby' => '1110001986134347856', // #lobby-nomads
        'asay' => '1110002005977604186', // #asay-nomads
        'ic' => '1121531739114852432', // #ic-nomads
        // Log channels
        'transit' => '1110002027469221989', // #transit-nomads
        'adminlog' => '1110002047123738624', // #adminlog-nomads
        'debug' => '1106248132779593758', // #debug-nomads (debugging)
        'garbage' => '1110002493259251752', // #garbage-nomads
        'runtime' => '1110002671936602132', // #runtime-nomads
        'attack' => '1110002697383448648', // #attack-nomads
    ],
    'pers' => [
        'supported' => true,
        'enabled' => false,
        'name' => 'Persistence',
        //'key' => 'pers',
        'ip' => $vzg_ip,
        'port' => '1716',
        'host' => 'ValZarGaming',
        'panic_bunker' => true,
        'log_attacks' => true,
        'legacy' => true,
        'moderate' => true,
        'legacy_relay' => false,
        'basedir' => '/home/valithor/VPS/civ13-rp',
        'play' => ['url' => 'https://civ13.com/persistence/'], // Gaia gateway :1714 (docs/server-play-button.md)
        'role_id' => '1564841892145922120',
        // Primary channels
        'discussion' => '799951945346711552',
        'playercount' => '1564841220583460895',
        // Chat relay channels
        'ooc' => '1564849101705842799',
        'lobby' => '1564849103769309246',
        'asay' => '1564849105572991029',
        'ic' => '1564849108844544231',
        // Log channels
        'transit' => '1139614542700216420',
        'adminlog' => '1139614564577722448',
        'debug' => '1139614582931984575',
        'garbage' => '1139614596789964820',
        'runtime' => '1139614629081915492',
        'attack' => '1139614643954921593',
    ],
];
// Sharded TDM (docs/shard-group.md): the always-on Barracks world (region "barracks", port 1714) and the battle
// world (region "battle", port 1715) of Civ13 shard group "tdm", both driven by shard_group.py. Until the group's
// config exists the single civ13-tdm.service server above stays in use, so this file can ship before the move.
$tdm_group = '/home/civ13/tdm.json';
if (is_file($tdm_group)) {
    // The script lives in the group's own Civ13 checkout ("repository" in tdm.json), which the host keeps current.
    $tdm_repository = json_decode((string) file_get_contents($tdm_group), true)['repository'] ?? null;
    $tdm_script = is_string($tdm_repository) && $tdm_repository !== '' ? rtrim($tdm_repository, '/').'/scripts/shard-group/shard_group.py' : '';
    $tdm_shard_group = static fn (string $region): array => [
        'enabled' => true,
        'python' => '/usr/bin/python3',
        'script' => $tdm_script, // empty or missing: host controls refuse with the reason
        'config' => $tdm_group,
        'region' => $region,
        'kill' => 'stop', // save if the world saves, then stop; 'kill' forces it down without saving
        // Run shard_group.py in a systemd scope of its own: its action workers (and any world they start) then
        // live outside the bot's cgroup, so a bot crash or `systemctl restart civilizationbot` cannot end a
        // restart halfway or take a world down. "auto": system scope as root, else the bot user's manager.
        'systemd_scope' => 'auto',
    ];
    unset($civ13_server_settings['tdm']['systemd']);
    // "tdm" is the group's front door, the world on port 1714 that posts to /webhook/tdm: the Barracks, or the
    // gateway once `shard_group.py set-gate` puts one in front. Follow it like a portable profile's
    // follow_front_door (basedir, and the shared front-door/SQL/admins.txt), so a gate move needs only a bot
    // restart. An unreadable group file or a front door that is not set up keeps the Barracks.
    $tdm_front = \Civ13\PortableProfile::followFrontDoor(['region_group' => $tdm_group, 'basedir' => '/home/civ13/tdm/barracks']);
    $civ13_server_settings['tdm']['basedir'] = $tdm_front['basedir'];
    if (isset($tdm_front['admin_file'])) {
        $civ13_server_settings['tdm']['admin_file'] = $tdm_front['admin_file'];
    }
    $civ13_server_settings['tdm']['shard_group'] = $tdm_shard_group(basename($tdm_front['basedir']));
    $civ13_server_settings['tdm']['region_group'] = $tdm_group; // the player-count channel counts every region
    // tdmdeploy (docs/shard-group.md): pull the checkout, restart civ13-tdm-host when its scripts changed, then
    // restart every region but the gateway, all through Civ13's group_deploy.py in a scope outside the bot.
    $civ13_server_settings['tdm']['deploy'] = [
        'enabled' => true,
        'python' => '/usr/bin/python3',
        'script' => $tdm_script === '' ? '' : dirname($tdm_script).'/group_deploy.py', // missing until Civ13 ships it: tdmdeploy refuses
        'config' => $tdm_group,
        'host_unit' => 'civ13-tdm-host.service',
        'systemd_scope' => 'auto',
    ];
    // civ13.com runs one game at a time (Civ13 shard_group.py switch-game): while TDM is kept down, the TDM status
    // shows Fortress Mode (its lobby and fortresses, Pocket Stronghold 13) and Battle reads Off, not a stale heartbeat.
    $civ13_server_settings['tdm']['alternate_group'] = ['config' => '/home/civ13/fortress.json', 'name' => 'Fortress Mode'];
    // Battle posts to /webhook/tdmbattle and shares the TDM channels. It never renames the player-count channel
    // (the front door counts it) but keeps its own round embed there; Discord OOC goes to the front door only,
    // which shares it with the other worlds in game (Civ13 region OOC).
    $civ13_server_settings['tdmbattle'] = array_merge($civ13_server_settings['tdm'], [
        'supported' => false, // hidden from the hub
        'name' => 'TDM Battle',
        'role_name' => 'TDM', // reuses the TDM role
        'port' => '1715',
        'basedir' => '/home/civ13/tdm/battle',
        'shard_group' => $tdm_shard_group('battle'),
        'shard_of' => 'tdm',
    ]);
    // Battle keeps the inherited TDM Play link, so its round embed in the TDM channel enters through the front door
    // too; the aggregate status skips shards (shard_of), so it still shows one TDM button.
    unset($civ13_server_settings['tdmbattle']['region_group']);
    unset($civ13_server_settings['tdmbattle']['deploy']); // one group deploy: tdmdeploy
    // Fortress Mode (Pocket Stronghold 13, docs/shard-group.md): the lobby and every fortress slot post to
    // /webhook/fortress and share the TDM channels, since civ13.com runs one game at a time. Discord chat in
    // those channels reaches the fortress worlds through tdm while it shows Fortress Mode (alternate_group);
    // this server's own chat and bans go to every fortress world (ipc_group). `fortresses` lists them.
    $fortress_group = '/home/civ13/fortress.json';
    if (is_file($fortress_group)) {
        $fortress_front = \Civ13\PortableProfile::followFrontDoor(['region_group' => $fortress_group, 'basedir' => '/home/civ13/fortress/lobby']);
        $civ13_server_settings['fortress'] = array_merge($civ13_server_settings['tdm'], [
            'supported' => false, // hidden from the hub: TDM's status shows Fortress Mode while it runs
            'name' => 'Fortress Mode',
            'role_id' => '1583982461757554769', // Fortress role (a copy of the TDM role)
            'role_name' => 'Fortress', // used when role_id isn't in the guild (downstream forks)
            'game' => 'ps13',
            'port' => '1714',
            'basedir' => $fortress_front['basedir'],
            'ipc_group' => $fortress_group,
            'shard_group' => array_merge($tdm_shard_group(basename($fortress_front['basedir'])), ['config' => $fortress_group]),
            'shard_of' => 'tdm',
            // Fortress chronicles and fortresses founded, woken and put to sleep; '' posts them in discussion.
            'discussion' => '1586543951911854130',
            'playercount' => '1586543188116504619',
            'ooc' => '1586543954474569939',
            'lobby' => '1586543956999675967',
            'asay' => '1586543960237805719',
            'ic' => '1586543962846662797',
            'fortress_chronicle' => '1583978109504458883',
        ]);
        unset($civ13_server_settings['fortress']['region_group'], $civ13_server_settings['fortress']['deploy'], $civ13_server_settings['fortress']['alternate_group'], $civ13_server_settings['fortress']['admin_file']);
    }
}
foreach ($civ13_server_settings as $key => $value) {
    $civ13_server_settings[$key]['key'] = $key;
} // Key is intended to be a shortname for the full server, so defining both a full name and short key are required. Individual server settings will also get passed around and lose their primary key, so we need to reassign it.

$civ14_server_settings = [
    'civ14' => [
        //'supported' => true,
        'enabled' => true,
        'name' => 'Civilization 14',
        'protocol' => 'http',
        //'key' => 'civ14',
        'ip' => $civ13_ip,
        'port' => '1212',
        'host' => 'Taislin',
        //'panic_bunker' => true,
        //'log_attacks' => true,
        //'legacy' => true,
        //'moderate' => true,
        //'legacy_relay' => false,
        'basedir' => '/home/civ13/civ14-server',
        // Primary channels
        'discussion' => '1364992147664932896',
        'playercount' => '1354164249487737013',
    ],
];
foreach ($civ14_server_settings as $key => $value) {
    $civ14_server_settings[$key]['key'] = $key;
} // Key is intended to be a shortname for the full server, so defining both a full name and short key are required. Individual server settings will also get passed around and lose their primary key, so we need to reassign it.

} else {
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
    'http_port' => intval(getenv('http_port')) ?: 55555, // 25565 for testing on Windows
    'http_key' => getenv('WEBAPI_TOKEN') ?: 'CHANGEME',
    'ingame_verify_key' => getenv('INGAME_VERIFY_TOKEN') ?: '', // Shared with desktop bots that relay in-game verification; empty turns the relay endpoint off
    'http_whitelist' => $http_whitelist,
    'civ_token' => getenv('CIV_TOKEN') ?: 'CHANGEME',
    'civ13_server_settings' => $civ13_server_settings, // Server specific settings, listed in the order in which they appear on the VZG server list.
    'functions' => [
        'init' => [
            // 'on_ready' => $on_ready,
            'status_changer_timer' => $status_changer_timer,
            'status_changer_random' => $status_changer_random,
        ],
        'misc' => [ // Custom functions
            //
        ],
    ],
];
if ($portable !== null) {
    // Replace the entire ambient destination/control configuration, never recursively merge it.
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
    $hidden_options['functions'] = []; // No ambient production callbacks.
    // runtimeOptions permits only an explicit hosted GET consumer, never authority writes.
    $options['webserver_url'] = '127.0.0.1';
}
$options = array_merge($options, $hidden_options);
if ($portable !== null) {
    Loop::addPeriodicTimer(1, static function () use (&$civ13, $portable): void {
        if (is_file($portable['state_dir'].'/stop.request')) {
            // A stop cancels any pending reloadconfig, so the supervisor does not relaunch.
            \Civ13\PortableProcess::consumeReload($portable['state_dir']);
            unlink($portable['state_dir'].'/stop.request');
            if ($civ13 !== null) { $civ13->stop(); } else { Loop::stop(); }
        }
    });
}

$civ13 = null;
$global_error_handler = async(function (int $errno, string $errstr, ?string $errfile, ?int $errline) use (&$civ13, &$logger, &$testing) {
    /** @var ?Civ13 $civ13 */
    if (
        $civ13 && // If the bot is running
        isset($civ13->channel_ids['staff_bot']) &&
        ($channel = $civ13->discord->getChannel($civ13->channel_ids['staff_bot']))
        // fsockopen
        && ! str_ends_with($errstr, 'Connection timed out')
        && ! str_ends_with($errstr, '(Connection timed out)')
        && ! str_ends_with($errstr, 'Connection refused') // Usually happens if the verifier server doesn't respond quickly enough
        && ! str_contains($errstr, '(Connection refused)') // Usually happens in localServerPlayerCount
        //&& ! str_ends_with($errstr, 'Network is unreachable')
        //&& ! str_ends_with($errstr, '(Network is unreachable)')
        && ! str_ends_with($errstr, '(A connection attempt failed because the connected party did not properly respond after a period of time, or established connection failed because connected host has failed to respond)')

        // Connectivity issues
        && ! str_ends_with($errstr, 'No route to host') // Usually happens if the verifier server is down
        && ! str_ends_with($errstr, 'No address associated with hostname') // Either the DNS or the VPS is acting up
        && ! str_ends_with($errstr, 'Temporary failure in name resolution') // Either the DNS or the VPS is acting up
        && ! str_ends_with($errstr, 'Bad Gateway') // Usually happens if the verifier server's PHP-CGI is down
        && ! str_ends_with($errstr, '(Network is unreachable)') // stream_socket_connect issues within ReactPHP/socket
        //&& ! str_ends_with($errstr, 'HTTP request failed!')

        //&& ! str_contains($errstr, 'Undefined array key')
    ) {
        $msg = sprintf("[%d] Fatal error on `%s:%d`: %s\nBacktrace:\n", $errno, $errfile, $errline, $errstr);
        $backtrace = implode("\n", array_map(fn ($trace) => ($trace['file'] ?? '').':'.($trace['line'] ?? '').($trace['function'] ?? ''), debug_backtrace()));
        $logger->error($msg.$backtrace);
        if ($testing) {
            return;
        }

        if (isset($civ13->technician_id) && $tech_id = $civ13->technician_id) {
            $msg = "<@{$tech_id}>, $msg";
        }
        
        $civ13->sendMessage($channel, $civ13::createBuilder()->setContent($msg)->addFileFromContent('error.txt', $msg.PHP_EOL.$backtrace));
    }
});
// Honor the @ operator: a silenced warning (for example a file the game deleted between an
// existence check and the read) is already handled by its caller and is not a staff alert.
// PHP 8 keeps real errors in error_reporting() under @, so those are still reported. Check it
// here, not inside the async handler: a fiber does not inherit the caller's @ state.
set_error_handler(static function (int $errno, string $errstr, ?string $errfile = null, ?int $errline = null) use ($global_error_handler): bool {
    if (error_reporting() & $errno) {
        $global_error_handler($errno, $errstr, $errfile, $errline);
    }

    return true;
});

use React\Socket\SocketServer;
use React\Http\HttpServer;
use React\Http\Message\Response;
use Psr\Http\Message\ServerRequestInterface;

$socket = new SocketServer(
    sprintf('%s:%s', $portable !== null ? '127.0.0.1' : '0.0.0.0', $portable['http_port'] ?? (getenv('http_port') ?: 55555)),
    [
        'tcp' => [
            'so_reuseport' => true,
        ],
    ],
    Loop::get()
);
/**
 * Handles the HTTP request using the HttpServiceManager.
 *
 * @param  ServerRequestInterface $request The HTTP request object.
 * @return Response               The HTTP response object.
 */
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
/**
 * This code snippet handles the error event of the web API.
 * It logs the error message, file, line, and trace, and handles specific error cases.
 * If the error message starts with 'Received request with invalid protocol version', it is ignored.
 * If the error message starts with 'The response callback', it triggers a restart process.
 * The restart process includes sending a message to a specific Discord channel and closing the socket connection.
 * After a delay of 5 seconds, the script is restarted by calling the 'restart' function and closing the Discord connection.
 *
 * @param Exception                               $e       The exception object representing the error.
 * @param \Psr\Http\Message\RequestInterface|null $request The HTTP request object associated with the error, if available.
 * @param object                                  $civ13   The main object of the application.
 * @param object                                  $socket  The socket object.
 * @param bool                                    $testing Flag indicating if the script is running in testing mode.
 */
$webapi->on('error', async(function (Exception $e, ?\Psr\Http\Message\RequestInterface $request = null) use (&$civ13, &$logger, &$socket) {
    if (
        str_starts_with($e->getMessage(), 'Received request with invalid protocol version')
    ) {
        return;
    } // Ignore this error, it's not important
    $error = "[WEBAPI] {$e->getMessage()} [{$e->getFile()}:{$e->getLine()}] ".str_replace('\n', PHP_EOL, $e->getTraceAsString());
    $logger->error("[WEBAPI] $error");
    if ($request) {
        $logger->error('[WEBAPI] Request: '.preg_replace('/(?<=key=)[^&]+/', '********', $request->getRequestTarget()));
    }
    if (str_starts_with($e->getMessage(), 'The response callback')) {
        $logger->info('[WEBAPI] ERROR - RESTART');
        /** @var ?Civ13 $civ13 */
        if (! $civ13) {
            return;
        }
        if (! getenv('testing') && isset($civ13->channel_ids['staff_bot']) && $channel = $civ13->discord->getChannel($civ13->channel_ids['staff_bot'])) {
            $builder = Civ13::createBuilder()
                ->setContent('Restarting due to error in HttpServer API...')
                ->addFileFromContent('httpserver_error.txt', preg_replace('/(?<=key=)[^&]+/', '********', $error));
            $channel->sendMessage($builder);
        }
        $socket->close();
        if (! isset($civ13->timers['restart'])) {
            $civ13->timers['restart'] = Loop::addTimer(5, fn () => $civ13->restart());
        }
    }
}));

//$events = ['MESSAGE_UPDATE'];
//$eventLogger = new \EventLogger\EventLogger($discord, $events);

use VerifierServer\Server as VerifierServer;

Loop::futureTick(async(static function () use (&$civ13, &$logger, $options, $civ13_server_settings, $civ14_server_settings, $portable) {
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
    
    } // Portable instances do not construct the official verifier service.
    $civ13 = new Civ13(
        $options,
        $civ13_server_settings,
        $civ14_server_settings,
        $verifier_server
    );
    $civ13->run();
}));
