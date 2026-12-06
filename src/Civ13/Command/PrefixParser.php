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

namespace Civ13\Command;

/**
 * Reads prefix commands such as `!civ server status` or
 * `!civstaff whois @someone`. Words after the command fill its parameters in
 * order; quotes keep spaces together and the last text parameter takes the rest.
 */
final class PrefixParser
{
    public function __construct(private readonly Registry $registry)
    {
    }

    /**
     * @param  string $text Message text after the bot prefix and the root word.
     * @return array{action: Action, raw: array<string, string|null>}|null Null when no command matches.
     */
    public function parse(string $root, string $text): ?array
    {
        $words = self::words($text);
        $best = null;
        foreach ($this->registry->all() as $action) {
            if ($action instanceof HubOnly || Registry::root($action) !== $root) {
                continue;
            }
            $path = $action->path();
            if (array_map('strtolower', array_slice($words, 0, count($path))) === $path && (! $best || count($path) > count($best->path()))) {
                $best = $action;
            }
        }
        if (! $best) {
            return null;
        }
        $rest = array_slice($words, count($best->path()));
        $raw = [];
        $params = $best->params();
        foreach ($params as $index => $param) {
            if ($index === count($params) - 1 && $param->type === Param::STRING && ! $param->choices) {
                $raw[$param->name] = $rest ? implode(' ', $rest) : null;
                $rest = [];
                break;
            }
            $raw[$param->name] = $rest ? array_shift($rest) : null;
        }

        return ['action' => $best, 'raw' => $raw];
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/u', $text, $matches, PREG_SET_ORDER);

        return array_map(fn (array $m) => $m[3] ?? (($m[2] ?? '') !== '' ? $m[2] : $m[1]), $matches);
    }
}
