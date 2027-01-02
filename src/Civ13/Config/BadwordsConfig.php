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

/**
 * Default chat-moderation word/script rules used by the production bot configuration.
 */
final class BadwordsConfig
{
    /**
     * @return list<array{word: string, duration: string, reason: string, category: string, method: string, warnings: int}>
     */
    public static function defaults(): array
    {
        return [
            ['word' => 'beaner',      'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'chink',       'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'coon',        'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'exact',        'warnings' => 1],
            ['word' => 'fag',         'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'gook',        'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'kike',        'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'nigg',        'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'nlgg',        'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'niqq',        'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'tranny',      'duration' => '1 month',   'reason' => 'Racism and Discrimination.', 'category' => 'racism/discrimination', 'method' => 'str_contains', 'warnings' => 1],

            ['word' => 'cunt',        'duration' => '1 minute',  'reason' => 'You must not be toxic or too agitated in any OOC communication channels.', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 5],
            ['word' => 'retard',      'duration' => '1 minute',  'reason' => 'You must not be toxic or too agitated in any OOC communication channels.', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 5],
            ['word' => 'stfu',        'duration' => '1 minute',  'reason' => 'You must not be toxic or too agitated in any OOC communication channels.', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 5],
            ['word' => 'kys',         'duration' => '1 week',    'reason' => 'You must not be toxic or too agitated in any OOC communication channels.', 'category' => 'toxic', 'method' => 'exact', 'warnings' => 1],

            ['word' => 'penis',       'duration' => '1 month',   'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'vagina',      'duration' => '1 month',   'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'str_contains', 'warnings' => 1],
            ['word' => 'sex',         'duration' => '1 month',   'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'exact',        'warnings' => 1],
            ['word' => 'cum',         'duration' => '1 month',   'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'exact',        'warnings' => 1],
            ['word' => 'rape',        'duration' => '1 month',   'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'exact',        'warnings' => 1],
            ['word' => 'bbc',         'duration' => '1 month',   'reason' => 'There is a zero tolerance policy towards any type of lewdness.', 'category' => 'erp', 'method' => 'exact',        'warnings' => 1],

            ['word' => 'discord.gg',  'duration' => '1 month',   'reason' => 'You must not post unauthorized Discord invitation links in any OOC communication channels.', 'category' => 'advertisement', 'method' => 'str_contains', 'warnings' => 2],
            ['word' => 'discord.com', 'duration' => '1 month',   'reason' => 'You must not post unauthorized Discord invitation links in any OOC communication channels.', 'category' => 'advertisement', 'method' => 'str_contains', 'warnings' => 2],

            ['word' => 'RU',          'duration' => '2 minutes', 'reason' => 'только английский.', 'category' => 'language', 'method' => 'russian', 'warnings' => 2],
            ['word' => 'CN',          'duration' => '2 minutes', 'reason' => '仅英语.',             'category' => 'language', 'method' => 'chinese', 'warnings' => 2],
            ['word' => 'KR',          'duration' => '2 minutes', 'reason' => '영어로만 제공.',       'category' => 'language', 'method' => 'korean',  'warnings' => 2],
        ];
    }
}
