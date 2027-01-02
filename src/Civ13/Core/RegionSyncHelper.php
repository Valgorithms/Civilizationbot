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

namespace Civ13\Core;

use Civ13\GameServer;
use Civ13\RegionApprovedList;
use Psr\Log\LoggerInterface;

/**
 * Publishes hosted verified lists to regional `SQL/approved.txt` files.
 */
final class RegionSyncHelper
{
    private ?RegionApprovedList $regionApprovedList = null;

    /**
     * @param array<GameServer>    $enabledGameservers
     * @param array<string, mixed> $accessFileSyncOptions
     * @param array<int, array>    $hostedRecords
     */
    public function publish(array $enabledGameservers, array $accessFileSyncOptions, array $hostedRecords, LoggerInterface $logger): void
    {
        try {
            $directories = [];
            foreach ($enabledGameservers as $gameserver) {
                $group = $gameserver->regionGroupFile();
                if ($group === '' || (($accessFileSyncOptions['mode'] ?? null) === 'publish'
                    && $group === ($accessFileSyncOptions['gateway_group_config'] ?? null))) {
                    continue;
                }
                $directories[] = rtrim(str_replace('\\', '/', $gameserver->basedir), '/');
                foreach (RegionApprovedList::directories($group) as $directory) {
                    $directories[] = rtrim(str_replace('\\', '/', $directory), '/');
                }
            }
            if (! $directories = array_values(array_unique($directories))) {
                return;
            }
            $this->regionApprovedList ??= new RegionApprovedList();
            $result = $this->regionApprovedList->publish($directories, RegionApprovedList::render($hostedRecords));
            if ($result['written'] || $result['failed']) {
                $logger->info('Region verified lists updated', [
                    'written' => count($result['written']),
                    'unchanged' => $result['unchanged'],
                    'skipped' => $result['skipped'],
                    'failed' => $result['failed'],
                ]);
            }
        } catch (\Throwable $e) {
            try {
                $logger->warning('Region verified list update failed: ' . $e->getMessage());
            } catch (\Throwable) {
            }
        }
    }
}
