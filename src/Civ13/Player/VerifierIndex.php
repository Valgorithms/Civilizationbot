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

namespace Civ13\Player;

use Civ13\Civ13;
use Discord\Discord;
use Discord\Parts\User\Member;
use Discord\Parts\User\User;

/**
 * O(1) dual-indexed (`discord`, `ss13`) verification lookup and identity resolution.
 */
final class VerifierIndex
{
    /** @var array<string, array<string, mixed>> */
    private array $byDiscord = [];

    /** @var array<string, array<string, mixed>> */
    private array $bySs13 = [];

    private mixed $syncedVerified = null;
    private mixed $syncedProvisional = null;
    private int $syncedVerifiedCount = -1;
    private int $syncedProvisionalCount = -1;

    public function invalidate(): void
    {
        $this->syncedVerified = null;
        $this->syncedProvisional = null;
        $this->syncedVerifiedCount = -1;
        $this->syncedProvisionalCount = -1;
    }

    public function sync(mixed $verified, mixed $provisional): void
    {
        $vCount = is_countable($verified) ? count($verified) : -1;
        $pCount = is_countable($provisional) ? count($provisional) : -1;

        if (
            $this->syncedVerified === $verified
            && $this->syncedProvisional === $provisional
            && $this->syncedVerifiedCount === $vCount
            && $this->syncedProvisionalCount === $pCount
        ) {
            return;
        }

        $this->byDiscord = [];
        $this->bySs13 = [];

        foreach ([$provisional, $verified] as $source) {
            if (! is_iterable($source)) {
                continue;
            }
            foreach ($source as $item) {
                if (! is_array($item)) {
                    continue;
                }
                if (isset($item['discord']) && (string) $item['discord'] !== '') {
                    $this->byDiscord[(string) $item['discord']] = $item;
                }
                if (isset($item['ss13']) && (string) $item['ss13'] !== '') {
                    $this->bySs13[(string) $item['ss13']] = $item;
                }
            }
        }

        $this->syncedVerified = $verified;
        $this->syncedProvisional = $provisional;
        $this->syncedVerifiedCount = $vCount;
        $this->syncedProvisionalCount = $pCount;
    }

    public function get(string $discrim, mixed $key, mixed $verified, mixed $provisional): mixed
    {
        $this->sync($verified, $provisional);
        $k = (string) $key;

        return match ($discrim) {
            'discord' => $this->byDiscord[$k] ?? null,
            'ss13' => $this->bySs13[$k] ?? null,
            default => null,
        };
    }

    public static function getVerifiedItem(Member|User|array|string $input, callable $lookupFn): ?array
    {
        switch (true) {
            case is_string($input):
                if (! $input = Civ13::sanitizeInput($input)) {
                    return null;
                }
                if (is_numeric($input) && $item = $lookupFn('discord', $input)) {
                    return $item;
                }
                if ($item = $lookupFn('ss13', $input)) {
                    return $item;
                }
                break;

            case ($input instanceof Member || $input instanceof User):
                if ($item = $lookupFn('discord', $input->id)) {
                    return $item;
                }
                break;

            case is_array($input):
                if (! isset($input['discord']) && ! isset($input['ss13'])) {
                    return null;
                }
                if (isset($input['discord']) && is_numeric($input['discord'])) {
                    $discordId = Civ13::sanitizeInput((string) $input['discord']);
                    if ($item = $lookupFn('discord', $discordId)) {
                        return $item;
                    }
                }
                if (isset($input['ss13']) && is_string($input['ss13'])) {
                    $ss13 = Civ13::sanitizeInput($input['ss13']);
                    if ($item = $lookupFn('ss13', $ss13)) {
                        return $item;
                    }
                }
                break;
        }

        return null;
    }

    public static function resolveDiscordId(Member|User|array|string|null $input, callable $lookupFn): ?string
    {
        if (! $input) {
            return null;
        }

        return match (true) {
            $input instanceof Member, $input instanceof User => $input->id,
            is_string($input) => is_numeric($clean = Civ13::sanitizeInput($input))
                ? $clean
                : ($lookupFn('ss13', $clean)['discord'] ?? null),
            is_array($input) => (isset($input['discord']) && is_numeric($discordId = Civ13::sanitizeInput((string) $input['discord'])))
                ? $discordId
                : ($lookupFn('ss13', Civ13::sanitizeInput((string) ($input['ss13'] ?? '')))['discord'] ?? null),
            default => null,
        };
    }

    public static function plainMessage(string $message): string
    {
        $message = preg_replace('/<@[&!]?[0-9]+>/', 'staff', $message) ?? '';
        $message = str_replace(['`', '**', "\r\n", "\r", "\n"], ['', '', ' ', ' ', ' '], $message);

        return mb_substr(trim($message), 0, 400);
    }

    public static function discordName(?Discord $discord, string $discordId): string
    {
        $user = $discord?->users?->get('id', $discordId);

        return $user ? (string) ($user->global_name ?? $user->username) : 'your Discord account';
    }
}
