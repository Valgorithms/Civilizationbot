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

use Civ13\Civ13;
use Civ13\Core\StatusPresenceService;
use React\Promise\PromiseInterface;

$status_changer_random = static function (Civ13 $civ13): PromiseInterface {
    $service = new StatusPresenceService($civ13->discord, $civ13->logger, $civ13->discord->getLoop(), $civ13::status);

    return $service->rotateOnce();
};

$status_changer_timer = static function (Civ13 $civ13): void {
    if (! isset($civ13->timers['status_changer_timer'])) {
        $service = new StatusPresenceService($civ13->discord, $civ13->logger, $civ13->discord->getLoop(), $civ13::status);
        $civ13->timers['status_changer_timer'] = $service->start(120);
    }
};
