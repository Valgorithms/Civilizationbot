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
 * order; quotes keep spaces together and the last text parameter takes the rest,
 * even with optional choices after it.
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
            if ($action instanceof HubOnly || $this->registry->rootFor($action) !== $root) {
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
            // Free text takes the rest of the line. Choices that may be left out after it are for the slash command and the form.
            $after = array_filter(array_slice($params, $index + 1), fn (Param $p): bool => $p->required || ! $p->choices);
            if (! $after && $param->type === Param::STRING && ! $param->choices) {
                $raw[$param->name] = $rest ? implode(' ', $rest) : null;
                $raw += array_fill_keys(array_map(fn (Param $p): string => $p->name, $params), null);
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
