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

namespace Civ13\Config;

use Civ13\PortableProfile;

/**
 * Production default options and server inventories extracted from bot.php.
 * Packaged under src/Civ13/Config/ so PHPacker Builder::allowed() includes it automatically.
 */
final class BotConfigBuilder
{
    /**
     * @param list<array<string, mixed>>|null $badwords
     * @return array<string, mixed>
     */
    public static function baseOptions(?array $badwords = null): array
    {
        $badwords ??= BadwordsConfig::defaults();

        return [
            'github' => 'https://github.com/VZGCoders/Civilizationbot',
            'command_symbol' => '@Civilizationbot',
            'owner_id' => '196253985072611328',
            'technician_id' => '116927250145869826',
            'civ13_guild_id' => '468979034571931648',
            'discord_invite' => 'https://civ13.com/discord',
            'discord_formatted' => 'civ13.com slash discord',
            'rules' => 'civ13.com slash rules',
            'gitdir' => '/home/civ13/civ13-git',
            'legacy' => true,
            'moderate' => true,
            'webserver_url' => 'www.valzargaming.com',
            'verify_url' => (getenv('VERIFIER_HOST_ADDR') ?: '') . ':' . (getenv('VERIFIER_HOST_PORT') ?: '') . '/verified/',
            'social_lobbies' => [
                'tdm:ooc' => ['linked' => false],
                'tdm:lobby' => ['linked' => false],
                'fortress:ooc' => ['linked' => false],
                'fortress:lobby' => ['linked' => false],
            ],
            'ooc_badwords' => $badwords,
            'ic_badwords' => $badwords,
            'folders' => [
                'ss14_basedir' => '/home/civ13/civ14',
            ],
            'files' => [],
            'channel_ids' => [
                'bot-stuff' => '932431238894092309',
                'information' => '857295113071362069',
                'webserver-status' => '1106967195092783104',
                'verifier-status' => '1231988255470125117',
                'staff_bot' => '712685552155230278',
                'parole_logs' => '985606778916048966',
                'parole_notif' => '977715818731294790',
                'email' => '1225600172336353430',
                'ban_appeals' => '1019718839749062687',
                'mail' => '1579361638614573066',
                'tickets' => '1583997272415281282',
            ],
            'role_ids' => [
                'Owner' => '468980650914086913',
                'Chief Technical Officer' => '791450326455681034',
                'Host' => '677873806513274880',
                'Head Admin' => '487608503553490965',
                'Ambassador' => '792826030796308503',
                'Admin' => '468982360659066912',
                'Parolemin' => '743971427929030748',
                'God' => '1579000926205640714',
                'SS14 Verified' => '1352299214326992937',
                'Verified' => '468982790772228127',
                'Banished' => '710328377210306641',
                'Permabanished' => '1126137099209425017',
                'Paroled' => '745336314689355796',
                'Red Faction' => '1132678312301428886',
                'Blue Faction' => '1132678353070067802',
                'Faction Organizer' => '1089060051425165362',
                'mapswap' => '1200520534262284288',
                'round_start' => '1110597830403424328',
                '2+' => '981963719804346418',
                '15+' => '981963721817620511',
                '30+' => '981963696895062106',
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
            'welcome_message' => 'Welcome to the Civ13 Discord Server! Please read the rules and verify your account using the `/civ verify` slash command. For Civ13, click **Get in-game code**, then enter the code in game with the **Verify Discord** verb in the OOC tab. For Civ14, follow the steps it shows.',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function productionServers(
        string $civ13Ip,
        string $vzgIp,
        string $tdmGroup = '/home/civ13/tdm.json',
        string $fortressGroup = '/home/civ13/fortress.json',
    ): array {
        $servers = [
            'tdm' => [
                'supported' => true,
                'enabled' => true,
                'name' => 'TDM',
                'ip' => $civ13Ip,
                'port' => '1714',
                'host' => 'Taislin',
                'panic_bunker' => false,
                'log_attacks' => false,
                'legacy' => true,
                'moderate' => true,
                'legacy_relay' => false,
                'basedir' => '/home/civ13/civ13-tdm',
                'systemd' => ['enabled' => true, 'unit' => 'civ13-tdm.service'],
                'play' => ['url' => 'https://civ13.com/tdm/'],
                'discussion' => '799952134426591273',
                'playercount' => '1048777462898761789',
                'ooc' => '1107016184328622233',
                'lobby' => '1107021760483831988',
                'asay' => '1107016769169801216',
                'ic' => '1121531682198138920',
                'transit' => '1107020747622326313',
                'adminlog' => '1107024305927225455',
                'debug' => '1106248157798600715',
                'garbage' => '1107018726307528735',
                'runtime' => '1107017103883632792',
                'attack' => '1107017830160936980',
            ],
            'nomads' => [
                'supported' => true,
                'enabled' => true,
                'name' => 'Nomads',
                'ip' => $civ13Ip,
                'port' => '1715',
                'host' => 'Taislin',
                'panic_bunker' => true,
                'log_attacks' => true,
                'legacy' => true,
                'moderate' => true,
                'legacy_relay' => false,
                'basedir' => '/home/civ13/civ13-rp',
                'play' => ['url' => 'https://civ13.com/nomads/'],
                'discussion' => '799952084505067581',
                'playercount' => '1048777424894185484',
                'ooc' => '1110001963405418616',
                'lobby' => '1110001986134347856',
                'asay' => '1110002005977604186',
                'ic' => '1121531739114852432',
                'transit' => '1110002027469221989',
                'adminlog' => '1110002047123738624',
                'debug' => '1106248132779593758',
                'garbage' => '1110002493259251752',
                'runtime' => '1110002671936602132',
                'attack' => '1110002697383448648',
            ],
            'pers' => [
                'supported' => true,
                'enabled' => false,
                'name' => 'Persistence',
                'ip' => $vzgIp,
                'port' => '1716',
                'host' => 'ValZarGaming',
                'panic_bunker' => true,
                'log_attacks' => true,
                'legacy' => true,
                'moderate' => true,
                'legacy_relay' => false,
                'basedir' => '/home/valithor/VPS/civ13-rp',
                'play' => ['url' => 'https://civ13.com/persistence/'],
                'role_id' => '1564841892145922120',
                'discussion' => '799951945346711552',
                'playercount' => '1564841220583460895',
                'ooc' => '1564849101705842799',
                'lobby' => '1564849103769309246',
                'asay' => '1564849105572991029',
                'ic' => '1564849108844544231',
                'transit' => '1139614542700216420',
                'adminlog' => '1139614564577722448',
                'debug' => '1139614582931984575',
                'garbage' => '1139614596789964820',
                'runtime' => '1139614629081915492',
                'attack' => '1139614643954921593',
            ],
        ];

        if ($tdmGroup !== '' && is_file($tdmGroup)) {
            $tdmRepository = json_decode((string) file_get_contents($tdmGroup), true)['repository'] ?? null;
            $tdmScript = is_string($tdmRepository) && $tdmRepository !== ''
                ? rtrim($tdmRepository, '/').'/scripts/shard-group/shard_group.py'
                : '';
            $tdmShardGroup = static fn (string $region): array => [
                'enabled' => true,
                'python' => '/usr/bin/python3',
                'script' => $tdmScript,
                'config' => $tdmGroup,
                'region' => $region,
                'kill' => 'stop',
                'systemd_scope' => 'auto',
            ];
            unset($servers['tdm']['systemd']);
            $tdmFront = PortableProfile::followFrontDoor(['region_group' => $tdmGroup, 'basedir' => '/home/civ13/tdm/barracks']);
            $servers['tdm']['basedir'] = $tdmFront['basedir'];
            if (isset($tdmFront['admin_file'])) {
                $servers['tdm']['admin_file'] = $tdmFront['admin_file'];
            }
            $servers['tdm']['shard_group'] = $tdmShardGroup(basename($tdmFront['basedir']));
            $servers['tdm']['region_group'] = $tdmGroup;
            $servers['tdm']['deploy'] = [
                'enabled' => true,
                'python' => '/usr/bin/python3',
                'script' => $tdmScript === '' ? '' : dirname($tdmScript).'/group_deploy.py',
                'config' => $tdmGroup,
                'host_unit' => 'civ13-tdm-host.service',
                'systemd_scope' => 'auto',
            ];
            $servers['tdm']['alternate_group'] = ['config' => $fortressGroup, 'name' => 'Fortress Mode'];

            $servers['tdmbattle'] = array_merge($servers['tdm'], [
                'supported' => false,
                'name' => 'TDM Battle',
                'role_name' => 'TDM',
                'port' => '1715',
                'basedir' => '/home/civ13/tdm/battle',
                'shard_group' => $tdmShardGroup('battle'),
                'shard_of' => 'tdm',
            ]);
            unset($servers['tdmbattle']['region_group'], $servers['tdmbattle']['deploy']);

            if ($fortressGroup !== '' && is_file($fortressGroup)) {
                $fortressFront = PortableProfile::followFrontDoor(['region_group' => $fortressGroup, 'basedir' => '/home/civ13/fortress/lobby']);
                $servers['fortress'] = array_merge($servers['tdm'], [
                    'supported' => false,
                    'name' => 'Fortress Mode',
                    'role_id' => '1583982461757554769',
                    'role_name' => 'Fortress',
                    'game' => 'ps13',
                    'port' => '1714',
                    'basedir' => $fortressFront['basedir'],
                    'ipc_group' => $fortressGroup,
                    'shard_group' => array_merge($tdmShardGroup(basename($fortressFront['basedir'])), ['config' => $fortressGroup]),
                    'shard_of' => 'tdm',
                    'discussion' => '1586543951911854130',
                    'playercount' => '1586543188116504619',
                    'ooc' => '1586543954474569939',
                    'lobby' => '1586543956999675967',
                    'asay' => '1586543960237805719',
                    'ic' => '1586543962846662797',
                    'fortress_chronicle' => '1583978109504458883',
                ]);
                unset(
                    $servers['fortress']['region_group'],
                    $servers['fortress']['deploy'],
                    $servers['fortress']['alternate_group'],
                    $servers['fortress']['admin_file']
                );
            }
        }

        foreach ($servers as $key => $value) {
            $servers[$key]['key'] = $key;
        }

        return $servers;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function civ14Servers(string $civ13Ip): array
    {
        $servers = [
            'civ14' => [
                'enabled' => true,
                'name' => 'Civilization 14',
                'protocol' => 'http',
                'ip' => $civ13Ip,
                'port' => '1212',
                'host' => 'Taislin',
                'basedir' => '/home/civ13/civ14-server',
                'discussion' => '1364992147664932896',
                'playercount' => '1354164249487737013',
            ],
        ];

        foreach ($servers as $key => $value) {
            $servers[$key]['key'] = $key;
        }

        return $servers;
    }
}
