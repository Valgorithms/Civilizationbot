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

namespace Civ13\Lifecycle;

use Civ13\Civ13;
use Civ13\GameGroupSwitch;
use Civ13\ServerHeartbeat;
use Psr\Log\LoggerInterface;

/**
 * Loads and watches Civ13/PS13 shard-group JSON manifests and synchronizes
 * active/kept-down/alternate region heartbeats.
 */
final class RegionGroupLoader
{
    public static function load(array &$s, string $key, string $basedir, LoggerInterface $logger): void
    {
        $ownFile = $s['regionGroupFile'] !== '' ? $s['regionGroupFile'] : $s['ownGroupFile'];
        if ($ownFile === '') {
            return;
        }
        $stamp = GameGroupSwitch::stamp($ownFile) . '|' . GameGroupSwitch::stamp($s['alternateGroupFile']);
        if ($stamp === $s['regionGroupStamp']) {
            return;
        }
        $own = GameGroupSwitch::read($ownFile);
        $alternate = GameGroupSwitch::read($s['alternateGroupFile']);
        if ($own === null || ($alternate === null && $s['alternateGroupFile'] !== '' && @is_file($s['alternateGroupFile']))) {
            if ($s['regionGroupStamp'] === null && $s['regionGroupFile'] !== '') {
                $logger->warning("GameServer {$key}: region_group {$s['regionGroupFile']} is unreadable; counting this world only.");
            }
            $s['regionGroupStamp'] = $stamp;

            return;
        }

        $s['regionGroupStamp'] = $stamp;
        $s['alternateAwake'] = $alternate !== null && ! GameGroupSwitch::dormant($alternate);
        $s['alternateBanDirectories'] = $alternate !== null && GameGroupSwitch::game($alternate) === 'ps13' ? GameGroupSwitch::directories($alternate) : [];
        $mine = $s['ownRegionId'] !== '' ? GameGroupSwitch::region($own, $s['ownRegionId']) : self::ownRegion($own, $basedir);
        $s['keptDown'] = $mine !== null && GameGroupSwitch::keptDown($mine);

        $follow = $s['keptDown'] && $s['regionGroupFile'] !== '' && $s['alternateAwake'] && GameGroupSwitch::dormant($own) ? $alternate : null;
        $front = $follow === null ? null : GameGroupSwitch::frontDoor($follow);
        $s['following'] = $front !== null ? $s['alternateName'] : '';
        $s['followingDirectories'] = $front !== null ? GameGroupSwitch::directories($follow, true) : [];
        $s['frontKeptDown'] = $front !== null && GameGroupSwitch::keptDown($front);
        $path = $front !== null ? rtrim($follow['root'], '/\\') . '/' . $front['id'] . Civ13::serverdata : '';
        if ($path !== $s['heartbeatPath']) {
            $s['heartbeatPath'] = $path;
            $s['heartbeat'] = null;
        }
        if ($s['regionGroupFile'] === '') {
            return;
        }

        $group = $front !== null ? $follow : $own;
        $s['keptDownShards'] = [];
        $root = rtrim($group['root'], '/\\');
        $listed = [];
        $gateway = false;
        $mainland = is_string($group['mainland'] ?? null) ? $group['mainland'] : (string) ($group['regions'][0]['id'] ?? '');
        $mainlandDirectory = '';
        $self = $front !== null ? $root . '/' . $front['id'] : $basedir;

        foreach ($group['regions'] as $region) {
            if (! is_array($region) || ! is_string($region['id'] ?? null) || preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $region['id']) !== 1) {
                continue;
            }
            $directory = $root . '/' . $region['id'];
            $name = is_string($region['name'] ?? null) && trim($region['name']) !== '' ? trim($region['name']) : ucfirst($region['id']);
            if (self::samePath($directory, $self)) {
                $s['regionName'] = $name;
                $gateway = strtoupper((string) ($region['kind'] ?? '')) === 'GATEWAY';
                continue;
            }
            if ($region['id'] === $mainland) {
                $mainlandDirectory = $directory;
            }
            foreach (array_keys($s['shardHeartbeats']) as $known) {
                if (! isset($s['groupShards'][$known]) && self::samePath((string) $known, $directory)) {
                    $s['shardNames'][$known] = $name;
                    if (GameGroupSwitch::keptDown($region)) {
                        $s['keptDownShards'][$known] = true;
                    }
                    continue 2;
                }
            }
            $listed[$directory] = true;
            if (GameGroupSwitch::keptDown($region)) {
                $s['keptDownShards'][$directory] = true;
            }
            $s['shardNames'][$directory] = $name;
            $s['shardHeartbeats'][$directory] ??= new ServerHeartbeat($directory . Civ13::serverdata);
        }

        foreach (array_keys($s['groupShards']) as $gone) {
            if (! isset($listed[$gone])) {
                unset($s['shardHeartbeats'][$gone], $s['shardNames'][$gone]);
            }
        }
        $s['groupShards'] = $listed;
        foreach (array_keys($s['shardHeartbeats']) as $known) {
            if ($mainlandDirectory !== '' && self::samePath((string) $known, $mainlandDirectory)) {
                $mainlandDirectory = (string) $known;
            }
        }
        $s['mainlandDirectory'] = $gateway ? $mainlandDirectory : '';

        $hidden = $front !== null ? $own : $alternate;
        $others = [];
        foreach ($hidden === null ? [] : GameGroupSwitch::regions($hidden) as $region) {
            $directory = rtrim($hidden['root'], '/\\') . '/' . $region['id'];
            if (self::samePath($directory, $self)) {
                continue;
            }
            foreach (array_keys($s['shardHeartbeats']) as $known) {
                if (self::samePath((string) $known, $directory)) {
                    continue 2;
                }
            }
            $others[$directory] = ['name' => GameGroupSwitch::name($region), 'off' => GameGroupSwitch::keptDown($region)];
        }
        $s['otherRegions'] = $others;
        $s['otherHeartbeats'] = array_intersect_key($s['otherHeartbeats'], array_filter($others, static fn (array $region): bool => ! $region['off']));
    }

    public static function samePath(string $a, string $b): bool
    {
        $norm = static fn (string $path): string => rtrim(str_replace('\\', '/', $path), '/');

        return strcasecmp($norm($a), $norm($b)) === 0;
    }

    private static function ownRegion(array $group, string $basedir): ?array
    {
        $root = rtrim($group['root'], '/\\');
        foreach (GameGroupSwitch::regions($group) as $region) {
            if (self::samePath($root . '/' . $region['id'], $basedir)) {
                return $region;
            }
        }

        return null;
    }
}
