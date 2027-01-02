<?php
declare(strict_types=1);
namespace Civ13;

/** Explicit operator configuration. Never discovers or copies another installation's credentials. */
final class PortableProfile
{
    public static function load(string $file): array
    {
        if (!self::absolute($file)) { throw new \InvalidArgumentException('Absolute profile path required'); }
        $stream = @fopen($file, 'rb');
        if ($stream === false) { throw new \RuntimeException('Profile unavailable'); }
        try { $bytes = stream_get_contents($stream, 65537); } finally { fclose($stream); }
        if ($bytes === false || strlen($bytes) > 65536) { throw new \RuntimeException('Profile unavailable or oversized'); }
        $profile = json_decode($bytes, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($profile) || ($profile['schema'] ?? null) !== 'civilizationbot.portable.v1') { throw new \InvalidArgumentException('Unsupported portable profile'); }
        foreach (['root', 'env_file', 'state_dir', 'gitdir'] as $field) {
            if (!is_string($profile[$field] ?? null) || !self::absolute($profile[$field]) || str_contains($profile[$field], "\0")) { throw new \InvalidArgumentException('Absolute configured path required: '.$field); }
        }
        if (!is_dir($profile['root']) || !is_dir($profile['state_dir']) || !is_dir($profile['gitdir'])) { throw new \InvalidArgumentException('Configured directories must exist'); }
        if (!is_array($profile['servers'] ?? null) || $profile['servers'] === [] || count($profile['servers']) > 8) { throw new \InvalidArgumentException('Portable profile requires 1 to 8 explicitly configured servers'); }
        $customRoot = is_array($profile['options'] ?? null)
            && is_string($profile['options']['command_root'] ?? null)
            && $profile['options']['command_root'] !== ''
            && $profile['options']['command_root'] !== 'civ';
        $primarySeen = false;
        foreach ($profile['servers'] as $key => &$server) {
            $isShard = is_array($server) && is_string($server['shard_of'] ?? null) && $server['shard_of'] !== '';
            $validPort = is_array($server) && is_int($server['port'] ?? null) && (
                (!$isShard && !$primarySeen && $server['port'] === 1714)
                || ($customRoot && $server['port'] >= 1024 && $server['port'] <= 65535)
                || (($isShard || $primarySeen) && $server['port'] >= 1024 && $server['port'] <= 65535)
            );
            if (!is_string($key) || !preg_match('/^[a-z0-9_]{1,32}$/D', $key) || !is_array($server) || !is_string($server['basedir'] ?? null) || !self::absolute($server['basedir']) || !is_dir($server['basedir']) || ($server['ip'] ?? null) !== '127.0.0.1' || !$validPort) { throw new \InvalidArgumentException('Expected explicit loopback TEST1714 server'); }
            if (!$isShard) { $primarySeen = true; }
            if ($isShard && (!isset($profile['servers'][$server['shard_of']]) || $server['shard_of'] === $key)) {
                throw new \InvalidArgumentException('shard_of must reference another configured server key');
            }
            foreach (['name', 'host'] as $field) {
                if (!is_string($server[$field] ?? null) || $server[$field] === '') { throw new \InvalidArgumentException('Explicit server identity required'); }
            }
            if (!is_bool($server['enabled'] ?? null)) { throw new \InvalidArgumentException('Explicit enabled flag required'); }
            if (array_key_exists('admin_file', $server) && !self::absoluteAdminFile($server['admin_file'])) {
                throw new \InvalidArgumentException('admin_file must be an explicit absolute filesystem path');
            }
            if (isset($server['native_lifecycle'])) {
                if (!is_array($server['native_lifecycle']) || !is_bool($server['native_lifecycle']['enabled'] ?? null)
                    || ($server['native_lifecycle']['enabled'] && !$server['enabled'])) {
                    throw new \InvalidArgumentException('Explicit native lifecycle and server activation flags required');
                }
            }
            if (isset($server['gaia_host'])) {
                $gaia = $server['gaia_host'];
                if (!is_array($gaia) || !is_bool($gaia['enabled'] ?? null) || ($gaia['enabled'] && !$server['enabled'])) {
                    throw new \InvalidArgumentException('Explicit gaia_host and server activation flags required');
                }
                if ($gaia['enabled']) {
                    if (($server['native_lifecycle']['enabled'] ?? false) === true) { throw new \InvalidArgumentException('Enable either gaia_host or native_lifecycle, not both'); }
                    foreach (['python', 'script', 'config'] as $field) {
                        if (!is_string($gaia[$field] ?? null) || !self::absolute($gaia[$field]) || !is_file($gaia[$field])) { throw new \InvalidArgumentException('gaia_host needs an existing absolute '.$field.' path'); }
                    }
                }
            }
            if (isset($server['shard_group'])) {
                $shard = $server['shard_group'];
                if (!is_array($shard) || !is_bool($shard['enabled'] ?? null) || ($shard['enabled'] && !$server['enabled'])) {
                    throw new \InvalidArgumentException('Explicit shard_group and server activation flags required');
                }
                if ($shard['enabled']) {
                    if (($server['native_lifecycle']['enabled'] ?? false) === true || ($server['gaia_host']['enabled'] ?? false) === true) {
                        throw new \InvalidArgumentException('Enable only one of shard_group, gaia_host or native_lifecycle');
                    }
                    foreach (['python', 'script', 'config'] as $field) {
                        if (!is_string($shard[$field] ?? null) || !self::absoluteAdminFile($shard[$field]) || !is_file($shard[$field])) {
                            throw new \InvalidArgumentException('shard_group needs an existing absolute '.$field.' path');
                        }
                    }
                    if (!is_string($shard['region'] ?? null) || preg_match('/^[a-z0-9_-]{1,32}$/D', $shard['region']) !== 1) {
                        throw new \InvalidArgumentException('shard_group region must be a plain region id');
                    }
                    if (array_key_exists('kill', $shard) && !in_array($shard['kill'], ['stop', 'kill'], true)) {
                        throw new \InvalidArgumentException('shard_group kill must be stop or kill');
                    }
                    if (array_key_exists('systemd_scope', $shard) && !in_array($shard['systemd_scope'], ['', 'auto', 'system', 'user'], true)) {
                        throw new \InvalidArgumentException('shard_group systemd_scope must be auto, system or user');
                    }
                }
            }
            if (isset($server['deploy'])) {
                $deploy = $server['deploy'];
                if (!is_array($deploy) || !is_bool($deploy['enabled'] ?? null) || ($deploy['enabled'] && !$server['enabled'])) {
                    throw new \InvalidArgumentException('Explicit deploy and server activation flags required');
                }
                if ($deploy['enabled']) {
                    foreach (['python', 'script', 'config'] as $field) {
                        if (!is_string($deploy[$field] ?? null) || !self::absoluteAdminFile($deploy[$field]) || !is_file($deploy[$field])) {
                            throw new \InvalidArgumentException('deploy needs an existing absolute '.$field.' path');
                        }
                    }
                    if (array_key_exists('host_unit', $deploy) && $deploy['host_unit'] !== null
                        && (!is_string($deploy['host_unit']) || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.@-]{0,80}\.service$/D', $deploy['host_unit']) !== 1)) {
                        throw new \InvalidArgumentException('deploy host_unit must be a plain *.service name');
                    }
                    if (array_key_exists('systemd_scope', $deploy) && !in_array($deploy['systemd_scope'], ['', 'auto', 'system', 'user'], true)) {
                        throw new \InvalidArgumentException('deploy systemd_scope must be auto, system or user');
                    }
                }
            }
            if (array_key_exists('alternate_group', $server)) {
                $alt = $server['alternate_group'];
                if (!is_array($alt) || !is_string($alt['config'] ?? null) || !self::absoluteAdminFile($alt['config'])) {
                    throw new \InvalidArgumentException('alternate_group config must be an explicit absolute path');
                }
                if (array_key_exists('name', $alt) && (!is_string($alt['name']) || trim($alt['name']) === '' || strlen($alt['name']) > 80)) {
                    throw new \InvalidArgumentException('alternate_group name must be a non-empty string');
                }
            }
            if (array_key_exists('shards', $server)) {
                // Other region worlds of the same shard group, each a directory holding its own serverdata.txt.
                if (!is_array($server['shards']) || !array_is_list($server['shards']) || count($server['shards']) > 16) { throw new \InvalidArgumentException('shards must be a list of at most 16 region directories'); }
                foreach ($server['shards'] as $shard) {
                    if (!self::absoluteAdminFile($shard)) { throw new \InvalidArgumentException('shards needs absolute region directory paths'); }
                }
            }
            if (array_key_exists('region_group', $server)) {
                // A Civ13 shard group file (scripts/shard-group): every region in it is counted and listed by region.
                if (!is_string($server['region_group']) || !self::absoluteAdminFile($server['region_group']) || !is_file($server['region_group'])) { throw new \InvalidArgumentException('region_group must be an existing absolute shard group file path'); }
            }
            if (array_key_exists('follow_front_door', $server)) {
                // The server's paths follow whichever region is the group's front door (followFrontDoor).
                if (!is_bool($server['follow_front_door']) || ($server['follow_front_door'] && !array_key_exists('region_group', $server))) { throw new \InvalidArgumentException('follow_front_door must be true or false and needs region_group'); }
                if ($server['follow_front_door']) { $server = self::followFrontDoor($server); }
            }
            foreach (['discussion','playercount','ooc','lobby','asay','ic','transit','adminlog','debug','garbage','runtime','attack'] as $field) {
                if (!is_string($server[$field] ?? null) || ($server[$field] !== '' && !preg_match('/^[0-9]{17,20}$/D', $server[$field]))) { throw new \InvalidArgumentException('Explicit channel string required'); }
            }
            // Stable GameServer stores its port as a strict string.
            $server['port'] = (string) $server['port'];
            $server['key'] = $key;
        }
        unset($server);
        $serverPorts = array_map(static fn (array $s): int => (int) $s['port'], $profile['servers']);
        if (!is_int($profile['http_port'] ?? null) || $profile['http_port'] < 1024 || $profile['http_port'] > 65535 || $profile['http_port'] === 1714 || in_array($profile['http_port'], $serverPorts, true)) { throw new \InvalidArgumentException('Distinct explicit local HTTP port required'); }
        if (!is_array($profile['options'] ?? null)) { throw new \InvalidArgumentException('Explicit portable options required'); }
        foreach (['channel_ids', 'role_ids'] as $field) {
            if (!is_array($profile['options'][$field] ?? null)) { throw new \InvalidArgumentException('Explicit destination map required: '.$field); }
        }
        self::runtimeOptions($profile);
        return $profile;
    }

    /**
     * Point a server at the front door of its Civ13 shard group: the region players join first, which is the
     * group file's `gate` behind a routing relay (`relay_port`), else its `mainland`. The host can move the
     * front door to another region (Civ13 shard_group.py set-gate); with `follow_front_door` the profile needs
     * no edit afterwards, only a bot restart. Sets `basedir` to <root>/<front door>, `admin_file` to the
     * group's shared <root>/front-door/SQL/admins.txt when the group keeps one (else, where the profile names
     * an admin_file, the front door's own SQL/admins.txt) and an enabled gaia_host's `config` to that region's
     * host config. A group file that cannot be read, or a front door that is not set up, leaves all of the profile's
     * own values in place, so a damaged group file never stops the bot from starting.
     */
    public static function followFrontDoor(array $server): array
    {
        $file = $server['region_group'] ?? null;
        $bytes = is_string($file) && is_file($file) ? @file_get_contents($file, false, null, 0, 1048577) : false;
        $group = is_string($bytes) && strlen($bytes) <= 1048576 ? json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $bytes), true, 32) : null;
        if (!is_array($group) || !is_string($group['root'] ?? null) || !self::absoluteAdminFile($group['root']) || !is_array($group['regions'] ?? null)) { return $server; }
        $ids = [];
        foreach ($group['regions'] as $region) {
            if (is_array($region) && is_string($region['id'] ?? null) && preg_match('/^[a-z0-9_-]{1,32}$/D', $region['id']) === 1) { $ids[] = $region['id']; }
        }
        if ($ids === []) { return $server; }
        $relay = is_int($group['relay_port'] ?? null) && $group['relay_port'] > 0;
        $front = $relay && is_string($group['gate'] ?? null) ? $group['gate'] : (is_string($group['mainland'] ?? null) ? $group['mainland'] : $ids[0]);
        $root = rtrim($group['root'], '/\\');
        if (!in_array($front, $ids, true) || !is_dir($root.'/'.$front)) { return $server; }
        // All of it or none: host control and the region paths must never name two different regions.
        $gaia = ($server['gaia_host']['enabled'] ?? false) === true;
        if ($gaia && !is_file($root.'/'.$front.'/data/shard-host/host.json')) { return $server; }
        $server['basedir'] = $root.'/'.$front;
        if (is_file($root.'/front-door/SQL/admins.txt')) {
            $server['admin_file'] = $root.'/front-door/SQL/admins.txt';
        } elseif (array_key_exists('admin_file', $server)) {
            $server['admin_file'] = $server['basedir'].'/SQL/admins.txt';
        }
        if ($gaia) { $server['gaia_host']['config'] = $server['basedir'].'/data/shard-host/host.json'; }
        if (($server['shard_group']['enabled'] ?? false) === true) {
            $server['shard_group']['region'] = $front;
        }
        return $server;
    }

    /** Replace privileged production defaults; omitted local identities stay disabled. */
    public static function runtimeOptions(array $profile): array
    {
        $options = $profile['options'];
        foreach (['owner_id', 'technician_id', 'civ13_guild_id'] as $field) {
            $value = $options[$field] ?? '';
            if (!is_string($value) || ($value !== '' && preg_match('/^[0-9]{17,20}$/D', $value) !== 1)) {
                throw new \InvalidArgumentException('Expected explicit Discord identity: '.$field);
            }
            $options[$field] = $value;
        }
        if (array_key_exists('command_root', $options)) {
            if (!is_string($options['command_root']) || preg_match('/^[a-z0-9_-]{1,16}$/D', $options['command_root']) !== 1) {
                throw new \InvalidArgumentException('command_root must match ^[a-z0-9_-]{1,16}$');
            }
        }
        if (array_key_exists('command_symbol', $options)) {
            if (!is_string($options['command_symbol']) || trim($options['command_symbol']) === '' || strlen($options['command_symbol']) > 32 || preg_match('/[\x00-\x1F\x7F]/', $options['command_symbol']) === 1) {
                throw new \InvalidArgumentException('command_symbol must be a non-empty single-line string');
            }
        }
        foreach (['legacy_slash_enabled', 'passive_guild_events', 'allow_mention_prefix'] as $boolOption) {
            if (array_key_exists($boolOption, $options) && !is_bool($options[$boolOption])) {
                throw new \InvalidArgumentException($boolOption.' must be a boolean');
            }
        }
        $options['gitdir'] = $profile['gitdir'];
        $options['filecache_path'] = $profile['state_dir'].'/json/';
        $options['portable_state_dir'] = $profile['state_dir'];
        $options['discover_external_ip'] = false;
        $options['verify_url'] = '';
        $options['verification_read_only'] = false;
        if (array_key_exists('verification_source', $profile)) {
            if (!is_array($profile['verification_source']) || count($profile['verification_source']) !== 2
                || ($profile['verification_source']['mode'] ?? null) !== 'read-only'
                || !self::hostedVerificationUrl($profile['verification_source']['url'] ?? null)) {
                throw new \InvalidArgumentException('Expected the explicit hosted read-only verification source');
            }
            $options['verify_url'] = $profile['verification_source']['url'];
            $options['verification_read_only'] = true;
        }
        // Admin-file authority is opt-in here, never inherited through ambient options.
        $options['admin_file_sync'] = self::adminFileSyncOptions($profile, $options);
        $options['access_file_sync'] = self::accessFileSyncOptions($profile, $options);
        $options['status_channels'] = self::statusChannelOptions($options);
        $options['webserver_url'] = '127.0.0.1';
        return $options;
    }

    /**
     * Validate optional extra status channels (beside shard groups, loopback BYOND Topic servers or the loopback card game server).
     *
     * @return list<array<string, mixed>>
     */
    private static function statusChannelOptions(array $options): array
    {
        if (!array_key_exists('status_channels', $options)) {
            return [];
        }
        $raw = $options['status_channels'];
        if (!is_array($raw) || count($raw) > 32) {
            throw new \InvalidArgumentException('status_channels must be an array of at most 32 entries');
        }
        $clean = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new \InvalidArgumentException('Each status_channels entry must be an object');
            }
            $allowedKeys = ['channel', 'region_group', 'byond_topic', 'card_server', 'name', 'host', 'play'];
            if (array_diff(array_keys($entry), $allowedKeys) !== []) {
                throw new \InvalidArgumentException('status_channels entry contains unsupported fields');
            }
            $channel = $entry['channel'] ?? null;
            if (!is_string($channel) || preg_match('/^[0-9]{17,20}$/D', $channel) !== 1) {
                throw new \InvalidArgumentException('status_channels entry requires an explicit Discord channel ID');
            }
            $sources = array_values(array_intersect(['region_group', 'byond_topic', 'card_server'], array_keys($entry)));
            if (count($sources) !== 1) {
                throw new \InvalidArgumentException('status_channels entry requires exactly one of region_group, byond_topic or card_server');
            }
            $source = $sources[0];
            $item = ['channel' => $channel];
            if ($source === 'region_group') {
                if (!self::absoluteAdminFile($entry['region_group'])) {
                    throw new \InvalidArgumentException('status_channels region_group must be an explicit absolute path');
                }
                $item['region_group'] = $entry['region_group'];
            } else {
                $address = $entry[$source];
                if (!is_array($address) || ($address['host'] ?? null) !== '127.0.0.1'
                    || !is_int($address['port'] ?? null) || $address['port'] < 1 || $address['port'] > 65535) {
                    throw new \InvalidArgumentException("status_channels {$source} requires loopback host 127.0.0.1 and valid port");
                }
                $item[$source] = ['host' => '127.0.0.1', 'port' => $address['port']];
            }
            foreach (['name' => 80, 'host' => 120] as $field => $maxLen) {
                if (array_key_exists($field, $entry)) {
                    $val = $entry[$field];
                    if (!is_string($val) || trim($val) === '' || strlen($val) > $maxLen || preg_match('/[\x00-\x1F\x7F]/', $val) === 1) {
                        throw new \InvalidArgumentException("status_channels {$field} must be a non-empty single-line string");
                    }
                    $item[$field] = trim($val);
                }
            }
            if (array_key_exists('play', $entry)) {
                if (!class_exists(ServerPlayLink::class)) {
                    require_once __DIR__.'/ServerPlayLink.php';
                }
                $link = ServerPlayLink::fromConfig($entry['play'], $channel, 'byond');
                if ($link !== null) {
                    $item['play'] = ['url' => $link->url];
                }
            }
            $clean[] = $item;
        }
        return $clean;
    }

    /** Existing HTTP is preview-only. HTTPS must be explicitly selected, never guessed or probed. */
    public static function hostedVerificationUrl(mixed $url, bool $httpsOnly = false): bool
    {
        if (!$httpsOnly && $url === 'http://civ13.com:55555/verified') { return true; }
        if (!is_string($url) || preg_match('~^https://civ13[.]com(?::([1-9][0-9]{0,4}))?/verified$~D', $url, $match) !== 1) { return false; }
        return !isset($match[1]) || (int)$match[1] <= 65535;
    }

    /** Pure configuration mapping; never opens the admin destination. */
    private static function adminFileSyncOptions(array $profile, array $options): array
    {
        $settings = array_key_exists('admin_file_sync', $profile) ? $profile['admin_file_sync'] : ['enabled' => false];
        if (!is_array($settings) || !is_bool($settings['enabled'] ?? null)) {
            throw new \InvalidArgumentException('Explicit admin file sync enabled flag required');
        }
        $keys = array_keys($settings); sort($keys);
        if (!$settings['enabled']) {
            if ($keys !== ['enabled']) { throw new \InvalidArgumentException('Disabled admin file sync accepts only enabled=false'); }
            return ['enabled' => false];
        }
        if ($keys !== ['debounce_seconds', 'enabled', 'max_bytes', 'refresh_timeout_seconds']
            || !is_int($settings['max_bytes']) || $settings['max_bytes'] < 1 || $settings['max_bytes'] > 16777216) {
            throw new \InvalidArgumentException('Explicit bounded admin file sync configuration required');
        }
        foreach (['debounce_seconds' => 5, 'refresh_timeout_seconds' => 300] as $field => $maximum) {
            $value = $settings[$field];
            if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value) || $value <= 0 || $value > $maximum) {
                throw new \InvalidArgumentException('Invalid admin file sync timing limit');
            }
            $settings[$field] = (float)$value;
        }
        if (($options['verification_read_only'] ?? null) !== true
            || ($options['civ13_guild_id'] ?? '') === ''
            || !is_array($options['role_ids'] ?? null) || $options['role_ids'] === []
            || !is_array($profile['servers'] ?? null) || count($profile['servers']) !== 1) {
            throw new \InvalidArgumentException('Admin file sync requires explicit read-only verifier, guild, roles and one server');
        }
        $server = reset($profile['servers']);
        if (!is_array($server) || !self::absoluteAdminFile($server['admin_file'] ?? null)) {
            throw new \InvalidArgumentException('Admin file sync requires the existing explicit admin_file destination');
        }
        $settings['admin_file'] = $server['admin_file'];
        return $settings;
    }

    /** Explicit separate targets; no filesystem reads or access changes in this mapping. */
    private static function accessFileSyncOptions(array $profile, array $options): array
    {
        $settings = array_key_exists('access_file_sync',$profile) ? $profile['access_file_sync'] : ['enabled' => true];
        if (!is_array($settings)) { throw new \InvalidArgumentException('Access sync settings must be an object'); }
        if (!array_key_exists('enabled',$settings)) { $settings['enabled']=true; }
        if (!is_bool($settings['enabled'])) { throw new \InvalidArgumentException('Boolean access sync flag required'); }
        // Keep a retained configuration inert when the operator explicitly opts out.
        if (!$settings['enabled']) { return ['enabled' => false]; }
        // Default-on intent never invents missing target paths or changes verifier mode.
        // An unconfigured existing profile may boot; attach refuses before any listener/I/O.
        if (array_keys($settings) === ['enabled']) { return ['enabled' => true]; }
        $keys = array_keys($settings); sort($keys);
        if (!in_array($keys, [['debounce_seconds','enabled','max_bytes','mode','refresh_timeout_seconds','targets'],
            ['debounce_seconds','enabled','gateway_proposals','max_bytes','mode','refresh_timeout_seconds','targets']], true)
            || ($options['verification_read_only'] ?? null) !== true || count($profile['servers'] ?? []) !== 1) {
            throw new \InvalidArgumentException('Explicit bounded read-only access synchronization required');
        }
        $key = array_key_first($profile['servers']); $server = $profile['servers'][$key];
        if (($server['enabled'] ?? null) !== true) { throw new \InvalidArgumentException('Access server must be explicitly enabled'); }
        $gateway = $settings['gateway_proposals'] ?? false;
        if (array_key_exists('gateway_proposals', $settings) && !is_bool($settings['gateway_proposals'])) {
            throw new \InvalidArgumentException('Boolean gateway proposal flag required');
        }
        unset($settings['gateway_proposals']);
        if ($gateway) {
            if (($server['follow_front_door'] ?? null) !== true || !is_string($server['region_group'] ?? null)) {
                throw new \InvalidArgumentException('Gateway proposals require a followed shard group');
            }
            $settings['gateway_group_config'] = $server['region_group'];
        }
        $settings['server_key'] = $key; $settings['server_basedir'] = $server['basedir'];
        AccessFileSync::validateConfiguration($settings, $options['civ13_guild_id'] ?? '', $options['role_ids'] ?? [], $options['admin_file_sync']['enabled'] ?? false);
        return $settings;
    }

    /** An inherited process environment is not an explicit credential source. */
    public static function environmentValue(string $name, array $loadedNames): string
    {
        return in_array($name, $loadedNames, true) ? (getenv($name) ?: '') : '';
    }

    public static function assertRoot(array $profile, string $root): void
    {
        if (realpath($profile['root']) !== realpath($root)) { throw new \InvalidArgumentException('Profile belongs to another checkout'); }
    }

    public static function absolute(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('~^[A-Za-z]:[\\\\/]~D', $path) === 1;
    }

    /** admin_file only: string validation without opening a path or share. */
    public static function absoluteAdminFile(mixed $path): bool
    {
        if (!is_string($path) || str_contains($path, "\0")) { return false; }
        // Windows /foo is current-drive relative; //host/share is UNC.
        // Require a drive-qualified local path rather than either form.
        return PHP_OS_FAMILY === 'Windows'
            ? preg_match('~^[A-Za-z]:[\\\\/]~D', $path) === 1
            : str_starts_with($path, '/');
    }

    /** No bootstrap, environment load, sockets or external effects. */
    public static function preflight(array $profile, callable $extension, string $version = PHP_VERSION, ?string $dependencyRoot = null): array
    {
        $errors = [];
        if (version_compare($version, '8.3', '<')) { $errors[] = 'PHP 8.3 or newer required (typed class constants)'; }
        foreach (['json', 'mbstring', 'openssl', 'filter', 'zlib', 'curl'] as $name) {
            if (!$extension($name)) { $errors[] = 'Missing extension: '.$name; }
        }
        if (!is_file(($dependencyRoot ?? $profile['root']).'/vendor/autoload.php')) { $errors[] = 'Composer dependencies missing'; }
        if (!is_file($profile['env_file'])) { $errors[] = 'Operator-provisioned separate environment file missing'; }
        return $errors;
    }
}
