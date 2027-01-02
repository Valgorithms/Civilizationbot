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

namespace Civ13;

use Civ13\Exceptions\VerifierException;
use Civ13\Moderation\BadwordMatcher;
use Discord\Discord;
use Monolog\Logger;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * This enum defines various methods for moderating text content.
 */
enum ModerationMethod: string
{
    case EXACT = 'exact';
    case RUSSIAN = 'russian';
    case CHINESE = 'chinese';
    case KOREAN = 'korean';
    case STR_STARTS_WITH = 'str_starts_with';
    case STR_ENDS_WITH = 'str_ends_with';
    case STR_CONTAINS = 'str_contains';

    /**
     * Tests `$lower` against a badword rule. `$badwords` carries `word` and an
     * optional `method` (one of this enum's cases); an unknown method falls
     * back to `str_contains`. Returns a truthy match result.
     */
    public static function matches(string $lower, array $badwords): int|bool
    {
        $method = $badwords['method'] ?? null;
        $moderationMethod = (is_string($method) ? self::tryFrom($method) : null) ?? self::STR_CONTAINS;

        return match ($moderationMethod) {
            self::EXACT => preg_match('/\b' . preg_quote($badwords['word'], '/') . '\b/i', $lower),
            self::RUSSIAN => preg_match('/\p{Cyrillic}/u', $lower),
            self::CHINESE => preg_match('/\p{Han}/u', $lower),
            self::KOREAN => preg_match('/\p{Hangul}/u', $lower),
            self::STR_STARTS_WITH => str_starts_with($lower, $badwords['word']),
            self::STR_ENDS_WITH => str_ends_with($lower, $badwords['word']),
            self::STR_CONTAINS => str_contains($lower, $badwords['word']),
        };
    }
}

class Moderator
{
    public Civ13 $civ13;
    public Discord $discord;
    public Logger $logger;
    public array $timers = [];
    public string $status = 'status.txt';
    public bool $ready = false;

    /** @param Civ13 $civ13 The bot instance; its `discord` and `logger` are bound by reference. */
    public function __construct(Civ13 $civ13)
    {
        $this->civ13 = &$civ13;
        $this->discord = &$civ13->discord;
        $this->logger = &$civ13->logger;
        $this->afterConstruct();
    }

    protected function afterConstruct(): void
    {
        $this->civ13->ready
            ? $this->setup()
            : $this->discord->once('init', fn () => $this->setup());
    }

    /**
     * Registers this instance as `civ13->moderator` and marks it ready.
     *
     * @return PromiseInterface Rejected with {@see \LogicException} if already set up.
     */
    public function setup(): PromiseInterface
    {
        if ($this->ready) {
            return reject(new \LogicException('Moderator already setup'));
        }
        $this->civ13->moderator = &$this;
        $this->logger->info('Added Moderator');
        $this->ready = true;

        return resolve(null);
    }

    /**
     * Scrutinizes the given ckey and applies ban rules if necessary.
     */
    public function scrutinizeCkey(string $ckey): void
    {
        if (! isset($this->civ13->permitted[$ckey]) && ! in_array($ckey, $this->civ13->seen_players, true)) {
            $this->civ13->seen_players[] = $ckey;
            $ckeyinfo = $this->civ13->ckeyinfo($ckey);
            $ban = ['ckey' => $ckey, 'duration' => '999 years', 'reason' => "Account under investigation. Appeal at {$this->civ13->discord_formatted}"];
            if ($ckeyinfo['altbanned']) {
                if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                    $this->civ13->sendMessage($channel, $this->civ13->ban($ban, null, null, true) . ' (Alt Banned)');
                }
            } else {
                foreach ($ckeyinfo['ips'] as $ip) {
                    foreach ($this->civ13->blacklisted_regions as $region) {
                        if (str_starts_with($ip, $region)) {
                            if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                                $this->civ13->sendMessage($channel, $this->civ13->ban($ban, null, null, true) . ' (Blacklisted Region)');
                            }
                            break 2;
                        }
                    }
                }
            }
        }
        try {
            if ($this->civ13->verifier->get('ss13', $ckey)) {
                return;
            }
        } catch (VerifierException $e) {
            $this->logger->warning("Skipped new-account checks for `$ckey`: {$e->getMessage()}");

            return;
        }
        if (! isset($this->civ13->permitted[$ckey]) && ! isset($this->civ13->ages[$ckey]) && ($age = $this->civ13->getByondAge($ckey)) && ! $this->civ13->checkByondAge($age)) {
            $ban = ['ckey' => $ckey, 'duration' => '999 years', 'reason' => "Byond account `$ckey` must register and be approved to play. ($age) Verify at {$this->civ13->discord_formatted}"];
            if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                $this->civ13->sendMessage($channel, $this->civ13->ban($ban, null, null, true));
            }
        }
    }

    /**
     * Moderates game chat by checking for blacklisted words/phrases using compiled BadwordMatcher.
     */
    public function moderate(GameServer $gameserver, string $ckey, string $string, array $badwords_array, array &$badword_warnings, ?string $warnings_file = null): bool
    {
        if ($badwords_array === [] || $string === '') {
            return false;
        }
        $infractions = BadwordMatcher::forRules($badwords_array)->matchLower(strtolower($string));
        if ($infractions === []) {
            return false;
        }
        foreach ($infractions as $badwords_arr) {
            $this->__relayViolation($gameserver, $ckey, $badwords_arr, $badword_warnings, $warnings_file);
        }

        return true;
    }

    private function __relayViolation(GameServer $gameserver, string $ckey, array $badwords_array, array &$badword_warnings, ?string $warnings_file = null): string|false
    {
        if (Civ13::sanitizeInput($ckey) === Civ13::sanitizeInput($this->discord->username)) {
            return false;
        }

        $filtered = self::filterWord((string) ($badwords_array['word'] ?? ''));
        $warning = "You are currently violating a server rule. Further violations will result in an automatic ban that will need to be appealed on our Discord. Review the rules at {$this->civ13->rules}. Reason: {$badwords_array['reason']} ({$badwords_array['category']} => $filtered)";
        if (isset($this->civ13->channel_ids['staff_bot']) && $channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
            $this->civ13->sendMessage($channel, "`$ckey` is" . substr($warning, 7));
        }

        if (isset($this->civ13->verifier)) {
            if ($guild = $this->discord->guilds->get('id', $this->civ13->civ13_guild_id)) {
                try {
                    $item = $this->civ13->verifier->get('ss13', $ckey);
                } catch (VerifierException $e) {
                    $this->logger->warning("Skipped chat-moderation ban for `$ckey`: {$e->getMessage()}");

                    return false;
                }
                if ($item) {
                    if (isset($item['discord']) && $member = $guild->members->get('id', $item['discord'])) {
                        if (isset($this->civ13->role_ids['Admin']) && $member->roles->has($this->civ13->role_ids['Admin'])) {
                            return false;
                        }
                    }
                }
            }
        }

        if (! $this->__relayWarningCounter($ckey, $badwords_array, $badword_warnings, $warnings_file)) {
            return $this->civ13->ban([
                'ckey' => $ckey,
                'duration' => $badwords_array['duration'],
                'reason' => "Blacklisted phrase ($filtered). Review the rules at {$this->civ13->rules}. Appeal at {$this->civ13->discord_formatted}",
            ]);
        }
        $gameserver->DirectMessage($warning, $this->discord->username, $ckey);

        return $warning;
    }

    private function __relayWarningCounter(string $ckey, array $badwords_array, array &$badword_warnings, ?string $warnings_file = null): bool
    {
        $badword_warnings[$ckey][$badwords_array['category']] = ($badword_warnings[$ckey][$badwords_array['category']] ?? 0) + 1;

        if ($warnings_file !== null) {
            $this->civ13->VarSave($warnings_file, $badword_warnings);
        }

        return $badword_warnings[$ckey][$badwords_array['category']] <= ($badwords_array['warnings'] ?? 0);
    }

    public static function filterWord(string $word): string
    {
        $length = mb_strlen($word);
        if ($length <= 2) {
            return $word;
        }

        return mb_substr($word, 0, 1) . str_repeat('%', $length - 2) . mb_substr($word, -1);
    }
}
