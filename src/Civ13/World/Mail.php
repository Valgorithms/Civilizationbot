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

namespace Civ13\World;

use React\Promise\PromiseInterface;

use function React\Promise\all;

/**
 * Letters between members of one faction (Civ13 `mail_list` / `mail_send`),
 * gathered from every land that is awake. A letter goes only to a fellow
 * member of the writer's faction in the same land and waits at that faction's
 * work board; the game finds the addressee by name and checks everything.
 */
final class Mail
{
    public const TEXT = 1000;
    public const MAX_LETTERS = 10;
    public const MAX_MEMBERS = 25;
    /** Bridge errors from a land that answered but can't take letters from Discord. */
    public const UNSUPPORTED = ['unknown_action', 'unauthorized', 'forbidden', 'unconfigured'];

    public function __construct(private AgentBridge $bridge)
    {
    }

    public function bridge(): AgentBridge
    {
        return $this->bridge;
    }

    /**
     * @return PromiseInterface<array{writers: list<array>, unreachable: list<string>, unsupported: list<string>, delay: ?int}>
     */
    public function load(string $discordId): PromiseInterface
    {
        return $this->bridge->regions()->then(function (array $regions) use ($discordId) {
            $calls = [];
            foreach ($regions as $id => $region) {
                $calls[$id] = $this->bridge->call($region['port'], 'mail_list', ['discord' => $discordId])
                    ->then(fn ($result) => ['ok' => true, 'result' => $result], fn (\Throwable $e) => ['ok' => false, 'error' => $e]);
            }

            return all($calls)->then(fn (array $replies) => self::collect($regions, $replies));
        });
    }

    /**
     * Pure: turns each land's `mail_list` reply into one row per character
     * that has a faction board there.
     *
     * @param array<string, array{name: string, port: int}> $regions
     */
    public static function collect(array $regions, array $replies): array
    {
        $writers = [];
        $unreachable = [];
        $unsupported = [];
        $delay = null;
        foreach ($replies as $id => $reply) {
            if (! isset($regions[$id])) {
                continue;
            }
            if (! $reply['ok'] && ($reply['error'] ?? null) instanceof AgentBridgeError && in_array($reply['error']->code_name, self::UNSUPPORTED, true)) {
                $unsupported[] = $regions[$id]['name']; // the land answered but has no Discord letters yet
                continue;
            }
            if (! $reply['ok'] || ! is_array($reply['result'] ?? null)) {
                $unreachable[] = $regions[$id]['name'];
                continue;
            }
            $result = $reply['result'];
            if ($delay === null && is_int($result['delay'] ?? null) && $result['delay'] >= 0) {
                $delay = $result['delay'];
            }
            foreach (is_array($result['characters'] ?? null) ? $result['characters'] : [] as $row) {
                if (! is_array($row) || ! is_int($row['slot'] ?? null) || $row['slot'] < 1 || $row['slot'] > 4 || ($row['board'] ?? false) !== true || ! is_string($row['faction'] ?? null)) {
                    continue;
                }
                $members = array_values(array_filter(is_array($row['members'] ?? null) ? $row['members'] : [], fn ($name) => is_string($name) && $name !== '' && mb_strlen($name) <= 80));
                $letters = [];
                foreach (is_array($row['letters'] ?? null) ? $row['letters'] : [] as $letter) {
                    if (is_array($letter) && is_int($letter['id'] ?? null) && is_string($letter['from'] ?? null) && is_string($letter['text'] ?? null)) {
                        $letters[] = ['id' => $letter['id'], 'from' => mb_substr($letter['from'], 0, 80), 'text' => mb_substr($letter['text'], 0, self::TEXT)];
                    }
                    if (count($letters) >= self::MAX_LETTERS) {
                        break;
                    }
                }
                $writers[] = [
                    'region' => $id,
                    'land' => $regions[$id]['name'],
                    'port' => $regions[$id]['port'],
                    'slot' => $row['slot'],
                    'name' => is_string($row['name'] ?? null) ? $row['name'] : "Character {$row['slot']}",
                    'faction' => $row['faction'],
                    'members' => array_slice($members, 0, self::MAX_MEMBERS),
                    'letters' => $letters,
                    'on_the_way' => is_int($row['on_the_way'] ?? null) && $row['on_the_way'] > 0 ? $row['on_the_way'] : 0,
                ];
            }
        }

        return ['writers' => $writers, 'unreachable' => $unreachable, 'unsupported' => $unsupported, 'delay' => $delay];
    }

    /**
     * The writer a letter goes from: the one in $slot, or the only one who
     * can write to $to. Null with a reason when it can't be told apart.
     *
     * @return array{0: ?array, 1: ?string}
     */
    public static function pick(array $writers, ?int $slot, string $to): array
    {
        if ($slot !== null) {
            $own = array_values(array_filter($writers, fn (array $w) => $w['slot'] === $slot));

            return $own ? [$own[0], null] : [null, "Your character in slot $slot isn't a member of a faction with a work board in a land that's awake."];
        }
        if (count($writers) === 1) {
            return [$writers[0], null];
        }
        $knows = array_values(array_filter($writers, fn (array $w) => in_array(mb_strtolower($to), array_map('mb_strtolower', $w['members']), true)));
        if (count($knows) === 1) {
            return [$knows[0], null];
        }

        return [null, 'More than one of your characters could send that letter. Choose which one in `from`.'];
    }
}
