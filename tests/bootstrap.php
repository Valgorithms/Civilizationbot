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

require_once __DIR__.'/../vendor/autoload.php';
require_once __DIR__.'/functions.php';

// Keep unit test runs offline by default: never implicitly load .env or
// load DiscordSingleton.php unless a legacy test explicitly references it.
spl_autoload_register(static function (string $class): void {
    if ($class === 'DiscordSingleton') {
        require_once __DIR__.'/DiscordSingleton.php';
    }
});
