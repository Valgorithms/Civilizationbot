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

namespace Civ13\Character;

use Civ13\Async\FileReader;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Characters a player chose to show on their civ13.com profile page.
 *
 * Every character starts hidden. The owner presses "Show on website" on their
 * own `/civ character view` card, which only ever lists their own characters.
 * The bot that holds the character records (the desktop bot beside the region
 * group) builds a public copy of each shown character - no examine text, no
 * owner IDs, nothing from ban or connection records - keeps it, and sends it
 * sealed to the primary bot on civ13.com. Each bot answers the profile page's
 * `GET /profiles/<ckey>` from its own copies (web/collectibles/docs/profile-api.md).
 */
final class WebProfiles
{
    public const FILE = 'web_profiles.json';         // ckey => shown slots (bot with the records)
    public const PUBLIC_FILE = 'web_profiles_public.json'; // ckey => public profile (every bot)
    public const MAX_CHARACTERS = 12;
    public const MAX_SKILLS = 24;
    public const MAX_ITEMS = 16;
    public const MAX_PORTRAIT = 90000; // base64 characters per facing, as the website accepts
    public const MAX_PROFILES = 5000;
    public const REFRESH_SECONDS = 1800;
    private const TEXT = 200;
    private const FLAVOR = 2000;

    /** @var array<string, list<int>> */
    private array $shown;
    /** @var array<string, array> */
    private array $public;
    private \Closure $saveShown;
    private \Closure $savePublic;
    private ?\Closure $push;

    private static ?\WeakMap $bots = null;

    /**
     * @param array|null                          $shown      Saved opt-ins, as written by `$saveShown`.
     * @param callable(array): mixed              $saveShown
     * @param array|null                          $public     Saved public profiles, as written by `$savePublic`.
     * @param callable(array): mixed              $savePublic
     * @param ?callable(array): PromiseInterface  $push       Sends a public profile to the primary bot (desktop bots only).
     */
    public function __construct(?array $shown, callable $saveShown, ?array $public, callable $savePublic, ?callable $push = null, private ?LoggerInterface $logger = null)
    {
        $this->shown = self::cleanShown($shown ?? []);
        $this->public = [];
        foreach ($public ?? [] as $ckey => $profile) {
            if (is_string($ckey) && CharacterRecords::validCkey($ckey) && is_array($profile) && ($clean = self::validate($profile)) !== null) {
                $this->public[$ckey] = $clean;
            }
        }
        $this->saveShown = \Closure::fromCallable($saveShown);
        $this->savePublic = \Closure::fromCallable($savePublic);
        $this->push = $push ? \Closure::fromCallable($push) : null;
    }

    /** The one service of a running bot. */
    public static function forBot(\Civ13\Civ13 $civ13): self
    {
        self::$bots ??= new \WeakMap();
        if (isset(self::$bots[$civ13])) {
            return self::$bots[$civ13];
        }
        $load = static function (string $file) use ($civ13): ?array {
            try {
                return is_file($civ13->filecache_path.$file) ? ($civ13->VarLoad($file) ?: null) : null;
            } catch (\Throwable) {
                return null; // never blocks booting
            }
        };
        $push = null;
        if (($civ13->verifier ?? null)?->readOnly ?? false) {
            $push = fn (array $profile): PromiseInterface => $civ13->httpServiceManager->relayWebProfile($profile);
        }

        return self::$bots[$civ13] = new self(
            $load(self::FILE),
            fn (array $shown) => $civ13->VarSave(self::FILE, $shown),
            $load(self::PUBLIC_FILE),
            fn (array $public) => $civ13->VarSave(self::PUBLIC_FILE, $public),
            $push,
            $civ13->logger
        );
    }

    /** @return list<int> The slots of this ckey shown on the website. */
    public function shown(string $ckey): array
    {
        return $this->shown[$ckey] ?? [];
    }

    /** @return list<string> Every ckey with at least one shown character. */
    public function ckeys(): array
    {
        return array_keys($this->shown);
    }

    /** Shows or hides one character; returns whether it is now shown. */
    public function toggle(string $ckey, int $slot): bool
    {
        if (! CharacterRecords::validCkey($ckey) || $slot < 1 || $slot > 99) {
            throw new \InvalidArgumentException('That character can\'t be shown on the website.');
        }
        $slots = $this->shown[$ckey] ?? [];
        $on = ! in_array($slot, $slots, true);
        $slots = $on ? [...$slots, $slot] : array_values(array_diff($slots, [$slot]));
        sort($slots);
        if ($slots) {
            $this->shown[$ckey] = $slots;
        } else {
            unset($this->shown[$ckey]);
        }
        ($this->saveShown)($this->shown);

        return $on;
    }

    /**
     * Rebuilds the public copy of one player from their character slots, keeps
     * it and sends it on to the primary bot. Resolves to the public profile.
     *
     * @param  array<int, array{summary: ?array, portraits: ?array, equipment?: ?array}> $slots
     * @return PromiseInterface<array>
     */
    public function publish(string $ckey, array $slots): PromiseInterface
    {
        $profile = self::publicProfile($ckey, $slots, $this->shown($ckey));
        // One character's portraits per loop tick, so drawing never holds the event loop for long.
        $chain = resolve($profile);
        foreach (array_keys($profile['characters']) as $i) {
            $chain = $chain->then(fn (array $profile) => FileReader::later(fn () => self::withPortraits($profile, $slots, $i)));
        }

        return $chain->then(function (array $profile) use ($ckey) {
            $this->store($ckey, $profile);
            if (! $this->push) {
                return $profile;
            }

            return ($this->push)($profile)->then(fn () => $profile, function (\Throwable $e) use ($profile, $ckey) {
                $this->logger?->warning('[WEB PROFILE] Could not send the profile to the main bot', ['ckey' => $ckey, 'error' => $e->getMessage()]);

                return $profile;
            });
        });
    }

    /** A profile the primary bot received from a desktop bot. False when it isn't valid. */
    public function receive(mixed $profile): bool
    {
        $ckey = is_array($profile) && is_string($profile['ckey'] ?? null) ? $profile['ckey'] : '';
        if (! CharacterRecords::validCkey($ckey) || ($clean = self::validate($profile)) === null) {
            return false;
        }
        $this->store($ckey, $clean);

        return true;
    }

    /** The public profile of a ckey, or null when nothing is shown. */
    public function get(string $ckey): ?array
    {
        return $this->public[$ckey] ?? null;
    }

    private function store(string $ckey, array $profile): void
    {
        if (! $profile['characters']) {
            unset($this->public[$ckey]);
        } else {
            unset($this->public[$ckey]); // newest last, so the cap drops the stalest
            $this->public[$ckey] = $profile;
            while (count($this->public) > self::MAX_PROFILES) {
                array_shift($this->public);
            }
        }
        ($this->savePublic)($this->public);
    }

    /**
     * The public profile of one player without portraits: only the shown
     * characters, only fields safe for anyone to read.
     *
     * @param array<int, array{summary: ?array, portraits: ?array, equipment?: ?array}> $slots
     * @param list<int>                                                                  $shown
     */
    public static function publicProfile(string $ckey, array $slots, array $shown, ?int $now = null): array
    {
        $characters = [];
        foreach ($slots as $slot => $entry) { // CharacterRecords orders the most recently played first
            if (! in_array($slot, $shown, true) || ! is_array($entry['summary'] ?? null) || ! is_string($entry['summary']['name'] ?? null)) {
                continue;
            }
            $s = $entry['summary'];
            $skills = [];
            foreach (array_slice($s['skills'] ?? [], 0, self::MAX_SKILLS, true) as $name => $level) {
                $skills[] = ['name' => (string) $name, 'level' => (float) $level];
            }
            $equipment = [];
            foreach (array_slice($entry['equipment'] ?? [], 0, self::MAX_ITEMS) as $item) {
                $equipment[] = ['slot' => $item['slot'], 'name' => $item['name']]; // never the examine text
            }
            $characters[] = array_filter([
                'slot' => $slot,
                'name' => $s['name'],
                'age' => $s['age'] ?? null,
                'faction' => $s['faction'] ?? null,
                'land' => $s['land'] ?? null,
                'sign' => $s['sign'] ?? null,
                'sign_text' => $s['sign_text'] ?? null,
                'flavor' => $s['flavor'] ?? null,
                'saved_at' => ctype_digit((string) ($s['at'] ?? '')) ? (int) $s['at'] : null,
                'skills' => $skills,
                'equipment' => $equipment,
            ], fn ($v) => $v !== null && $v !== []);
            if (count($characters) >= self::MAX_CHARACTERS) {
                break;
            }
        }

        return ['ckey' => $ckey, 'updated' => $now ?? time(), 'characters' => $characters];
    }

    /** Adds the four-facing portraits (base64 PNG) to the shown characters, or only to character `$only`. */
    public static function withPortraits(array $profile, array $slots, ?int $only = null): array
    {
        foreach ($profile['characters'] as $i => $character) {
            if ($only !== null && $i !== $only) {
                continue;
            }
            $entry = $slots[$character['slot']] ?? [];
            $facings = $entry['portraits'] ?? null;
            if (! $facings && ! empty($entry['summary']['portrait'])) {
                $facings = ['south' => $entry['summary']['portrait']];
            }
            $portraits = [];
            foreach (Portrait::FACINGS as $facing) {
                if (isset($facings[$facing]) && ($png = Portrait::png($facings[$facing], 4)) !== null) {
                    $b64 = base64_encode($png);
                    if (strlen($b64) <= self::MAX_PORTRAIT) {
                        $portraits[$facing] = $b64;
                    }
                }
            }
            if ($portraits) {
                $profile['characters'][$i]['portraits'] = $portraits;
            }
        }

        return $profile;
    }

    /** A received profile with every field checked and cut to size, or null. */
    public static function validate(array $profile): ?array
    {
        if (! is_array($profile['characters'] ?? null)) {
            return null;
        }
        $out = ['ckey' => is_string($profile['ckey'] ?? null) ? $profile['ckey'] : '', 'updated' => is_int($profile['updated'] ?? null) ? $profile['updated'] : 0, 'characters' => []];
        foreach (array_slice($profile['characters'], 0, self::MAX_CHARACTERS) as $c) {
            if (! is_array($c) || ($name = self::text($c['name'] ?? null, 80)) === null) {
                continue;
            }
            $clean = ['slot' => is_int($c['slot'] ?? null) ? $c['slot'] : 0, 'name' => $name];
            foreach (['faction', 'land', 'sign'] as $field) {
                if (($v = self::text($c[$field] ?? null, self::TEXT)) !== null) {
                    $clean[$field] = $v;
                }
            }
            foreach (['sign_text' => 600, 'flavor' => self::FLAVOR] as $field => $limit) {
                if (($v = self::text($c[$field] ?? null, $limit)) !== null) {
                    $clean[$field] = $v;
                }
            }
            if (is_int($c['age'] ?? null) && $c['age'] >= 0 && $c['age'] < 1000) {
                $clean['age'] = $c['age'];
            }
            if (is_int($c['saved_at'] ?? null) && $c['saved_at'] > 0) {
                $clean['saved_at'] = $c['saved_at'];
            }
            foreach (array_slice((array) ($c['skills'] ?? []), 0, self::MAX_SKILLS) as $skill) {
                if (is_array($skill) && is_string($skill['name'] ?? null) && preg_match('/^[a-z_ ]{1,32}$/D', $skill['name']) && is_numeric($skill['level'] ?? null)) {
                    $clean['skills'][] = ['name' => $skill['name'], 'level' => round((float) $skill['level'], 1)];
                }
            }
            foreach (array_slice((array) ($c['equipment'] ?? []), 0, self::MAX_ITEMS) as $item) {
                if (is_array($item) && in_array($item['slot'] ?? null, CharacterRecords::ITEM_SLOTS, true) && ($n = self::text($item['name'] ?? null, 100)) !== null) {
                    $clean['equipment'][] = ['slot' => $item['slot'], 'name' => $n];
                }
            }
            foreach (Portrait::FACINGS as $facing) {
                $png = $c['portraits'][$facing] ?? null;
                if (is_string($png) && strlen($png) <= self::MAX_PORTRAIT && preg_match('#^[A-Za-z0-9+/]+=*$#D', $png) && str_starts_with((string) base64_decode(substr($png, 0, 12), true), "\x89PNG")) {
                    $clean['portraits'][$facing] = $png;
                }
            }
            $out['characters'][] = $clean;
        }

        return $out;
    }

    private static function text(mixed $value, int $limit): ?string
    {
        if (! is_string($value) || ($value = trim($value)) === '' || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        return mb_substr($value, 0, $limit);
    }

    /** @return array<string, list<int>> */
    private static function cleanShown(array $shown): array
    {
        $out = [];
        foreach ($shown as $ckey => $slots) {
            if (is_string($ckey) && CharacterRecords::validCkey($ckey) && is_array($slots)) {
                $slots = array_values(array_unique(array_filter($slots, fn ($s) => is_int($s) && $s >= 1 && $s <= 99)));
                sort($slots);
                if ($slots) {
                    $out[$ckey] = $slots;
                }
            }
        }

        return $out;
    }
}
