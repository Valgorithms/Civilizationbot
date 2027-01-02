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

namespace Civ13\Moderation;

use Civ13\ModerationMethod;
use JsonException;
use Throwable;

/**
 * Compiles badword rule sets into fast grouped PCRE prefilters and ASCII-fast-path
 * Unicode script matchers while preserving exact category ordering.
 */
final class BadwordMatcher
{
    private const MAX_COMPILED_CACHE = 16;

    /** @var array<string, self> */
    private static array $compiledCache = [];

    private static ?array $lastRules = null;
    private static ?self $lastMatcher = null;

    /** @var array<int, array<string, mixed>> */
    private array $rulesByIndex = [];

    private ?string $exactPrefilterRegex = null;

    /** @var array<string, list<int>> Lowercased ASCII [a-z0-9_]+ token => rule indices */
    private array $exactTokenMap = [];

    /** @var list<array{index: int, regex: string}> */
    private array $exactFallbackRegexes = [];

    private ?string $containsPrefilterRegex = null;

    /** @var list<array{index: int, word: string}> */
    private array $containsRules = [];

    /** @var list<array{index: int, word: string}> */
    private array $startsWithRules = [];

    /** @var list<array{index: int, word: string}> */
    private array $endsWithRules = [];

    /** @var list<int> */
    private array $russianIndices = [];

    /** @var list<int> */
    private array $chineseIndices = [];

    /** @var list<int> */
    private array $koreanIndices = [];

    /**
     * @param array<int|string, array<string, mixed>> $badwordsArray
     */
    public function __construct(array $badwordsArray = [])
    {
        if ($badwordsArray !== []) {
            $this->compile($badwordsArray);
        }
    }

    /**
     * Returns a cached compiled matcher for `$badwordsArray`.
     *
     * @param array<int|string, array<string, mixed>> $badwordsArray
     */
    public static function forRules(array $badwordsArray): self
    {
        if (self::$lastRules === $badwordsArray && self::$lastMatcher !== null) {
            return self::$lastMatcher;
        }
        $key = self::cacheKey($badwordsArray);
        $matcher = self::$compiledCache[$key] ?? null;
        if ($matcher === null) {
            if (count(self::$compiledCache) >= self::MAX_COMPILED_CACHE) {
                array_shift(self::$compiledCache);
            }
            $matcher = self::$compiledCache[$key] = new self($badwordsArray);
        }
        self::$lastRules = $badwordsArray;
        self::$lastMatcher = $matcher;

        return $matcher;
    }

    public static function clearCache(): void
    {
        self::$compiledCache = [];
        self::$lastRules = null;
        self::$lastMatcher = null;
    }

    /**
     * Matches `$lower` against compiled rules, returning at most one rule per category
     * in original `$badwordsArray` order.
     *
     * @return list<array<string, mixed>>
     */
    public function matchLower(string $lower): array
    {
        if ($this->rulesByIndex === [] || $lower === '') {
            return [];
        }

        /** @var array<int, true> $matchedIndices */
        $matchedIndices = [];

        if ($this->exactPrefilterRegex !== null && preg_match($this->exactPrefilterRegex, $lower) === 1) {
            if ($this->exactTokenMap !== [] && preg_match_all('/[a-z0-9_]+/', $lower, $tokens) > 0) {
                foreach ($tokens[0] as $token) {
                    if (isset($this->exactTokenMap[$token])) {
                        foreach ($this->exactTokenMap[$token] as $idx) {
                            $matchedIndices[$idx] = true;
                        }
                    }
                }
            }
            foreach ($this->exactFallbackRegexes as $entry) {
                if (preg_match($entry['regex'], $lower) === 1) {
                    $matchedIndices[$entry['index']] = true;
                }
            }
        }

        if ($this->containsPrefilterRegex !== null && preg_match($this->containsPrefilterRegex, $lower) === 1) {
            foreach ($this->containsRules as $entry) {
                if (str_contains($lower, $entry['word'])) {
                    $matchedIndices[$entry['index']] = true;
                }
            }
        }

        foreach ($this->startsWithRules as $entry) {
            if (str_starts_with($lower, $entry['word'])) {
                $matchedIndices[$entry['index']] = true;
            }
        }

        foreach ($this->endsWithRules as $entry) {
            if (str_ends_with($lower, $entry['word'])) {
                $matchedIndices[$entry['index']] = true;
            }
        }

        if (
            ($this->russianIndices !== [] || $this->chineseIndices !== [] || $this->koreanIndices !== [])
            && preg_match('/[\x80-\xff]/', $lower) === 1
        ) {
            if ($this->russianIndices !== [] && preg_match('/\p{Cyrillic}/u', $lower) === 1) {
                foreach ($this->russianIndices as $idx) {
                    $matchedIndices[$idx] = true;
                }
            }
            if ($this->chineseIndices !== [] && preg_match('/\p{Han}/u', $lower) === 1) {
                foreach ($this->chineseIndices as $idx) {
                    $matchedIndices[$idx] = true;
                }
            }
            if ($this->koreanIndices !== [] && preg_match('/\p{Hangul}/u', $lower) === 1) {
                foreach ($this->koreanIndices as $idx) {
                    $matchedIndices[$idx] = true;
                }
            }
        }

        if ($matchedIndices === []) {
            return [];
        }

        if (count($matchedIndices) > 1) {
            ksort($matchedIndices);
        }

        $seenCategories = [];
        $infractions = [];
        foreach (array_keys($matchedIndices) as $idx) {
            $rule = $this->rulesByIndex[$idx];
            $category = $rule['category'];
            if (! isset($seenCategories[$category])) {
                $seenCategories[$category] = true;
                $infractions[] = $rule;
            }
        }

        return $infractions;
    }

    /**
     * @param array<int|string, array<string, mixed>> $badwordsArray
     */
    private function compile(array $badwordsArray): void
    {
        $containsQuoted = [];
        $exactQuoted = [];
        $idx = 0;

        foreach ($badwordsArray as $rule) {
            if (! is_array($rule) || ! ($rule['category'] ?? null)) {
                continue;
            }
            $this->rulesByIndex[$idx] = $rule;
            $word = (string) ($rule['word'] ?? '');
            $method = $rule['method'] ?? null;
            $enum = (is_string($method) ? ModerationMethod::tryFrom($method) : null) ?? ModerationMethod::STR_CONTAINS;

            switch ($enum) {
                case ModerationMethod::EXACT:
                    if ($word !== '' && preg_match('/^[a-z0-9_]+$/iD', $word) === 1) {
                        $lowerWord = strtolower($word);
                        $this->exactTokenMap[$lowerWord][] = $idx;
                        $exactQuoted[] = preg_quote($lowerWord, '/');
                    } else {
                        $this->exactFallbackRegexes[] = [
                            'index' => $idx,
                            'regex' => '/\b' . preg_quote($word, '/') . '\b/i',
                        ];
                        $exactQuoted[] = preg_quote(strtolower($word), '/');
                    }
                    break;

                case ModerationMethod::RUSSIAN:
                    $this->russianIndices[] = $idx;
                    break;

                case ModerationMethod::CHINESE:
                    $this->chineseIndices[] = $idx;
                    break;

                case ModerationMethod::KOREAN:
                    $this->koreanIndices[] = $idx;
                    break;

                case ModerationMethod::STR_STARTS_WITH:
                    $this->startsWithRules[] = ['index' => $idx, 'word' => $word];
                    break;

                case ModerationMethod::STR_ENDS_WITH:
                    $this->endsWithRules[] = ['index' => $idx, 'word' => $word];
                    break;

                case ModerationMethod::STR_CONTAINS:
                    if ($word === '') {
                        $this->startsWithRules[] = ['index' => $idx, 'word' => ''];
                    } else {
                        $this->containsRules[] = ['index' => $idx, 'word' => $word];
                        $containsQuoted[] = preg_quote($word, '/');
                    }
                    break;
            }

            $idx++;
        }

        if ($exactQuoted !== []) {
            $this->exactPrefilterRegex = '/\b(?:' . implode('|', $exactQuoted) . ')\b/i';
        }
        if ($containsQuoted !== []) {
            $this->containsPrefilterRegex = '/(?:' . implode('|', $containsQuoted) . ')/';
        }
    }

    /**
     * @param array<int|string, array<string, mixed>> $badwordsArray
     */
    private static function cacheKey(array $badwordsArray): string
    {
        try {
            return hash('sha256', 'j:' . json_encode($badwordsArray, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        } catch (JsonException) {
        }

        try {
            return hash('sha256', 's:' . serialize($badwordsArray));
        } catch (Throwable) {
            return hash('sha256', 'f:' . self::fallbackFingerprint($badwordsArray));
        }
    }

    private static function fallbackFingerprint(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];
            foreach ($value as $k => $v) {
                $parts[] = get_debug_type($k) . ':' . (string) $k . '=>' . self::fallbackFingerprint($v);
            }

            return '[' . implode(',', $parts) . ']';
        }
        if (is_object($value)) {
            return 'object:' . $value::class . '#' . spl_object_id($value);
        }
        if (is_resource($value)) {
            return 'resource:' . get_resource_type($value) . '#' . (int) $value;
        }

        return get_debug_type($value) . ':' . var_export($value, true);
    }
}
