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

use Discord\Discord;
use Discord\Parts\Channel\Message\Poll\PollCreateRequest;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Builds Discord native polls ({@see PollCreateRequest}) from presets or custom input.
 */
class Polls
{
    public const int MAX_QUESTION_CHARS = 300;
    public const int MAX_ANSWER_CHARS = 55;
    public const int MIN_ANSWERS = 2;
    public const int MAX_ANSWERS = 10;
    public const int MIN_DURATION_HOURS = 1;
    public const int MAX_DURATION_HOURS = 32 * 24;

    public const string VERSION_QUESTION = 'Version?';
    public const array VERSION_ANSWERS = [
        '13',
        '14',
    ];
    public const bool VERSION_ALLOW_MULTISELECT = false;
    public const int VERSION_DURATION = 1;

    public const string GAMEMODE_QUESTION = 'Gamemode?';
    public const array GAMEMODE_ANSWERS = [
        'Nomads',
        'TDM',
        'RP',
    ];
    public const bool GAMEMODE_ALLOW_MULTISELECT = false;
    public const int GAMEMODE_DURATION = 1;

    public const string EPOCH_QUESTION = 'Epoch?';
    public const array EPOCH_ANSWERS = [
        'Stone',
        'Bronze',
        'Medieval',
        'Imperial',
        'Industrial',
        'Modern',
    ];
    public const bool EPOCH_ALLOW_MULTISELECT = false;
    public const int EPOCH_DURATION = 1;

    public const string RESEARCH_QUESTION = 'Research method?';
    public const array RESEARCH_ANSWERS = [
        'Auto',
        'Classic',
        'Locked',
    ];
    public const bool RESEARCH_ALLOW_MULTISELECT = false;
    public const int RESEARCH_DURATION = 1;

    public const string MAPSWAP_QUESTION = 'Change map?';
    public const array MAPSWAP_ANSWERS = [
        'Yes',
        'No',
    ];
    public const bool MAPSWAP_ALLOW_MULTISELECT = false;
    public const int MAPSWAP_DURATION = 1;

    /**
     * Builds a validated Discord native poll request.
     *
     * @param list<string|array{text: string, emoji?: mixed}> $answers
     *
     * @throws \InvalidArgumentException When the question, answer count/length, or duration is outside Discord's limits.
     */
    public static function create(
        Discord $discord,
        string $question,
        array $answers,
        int $durationHours = 24,
        bool $allowMultiselect = false,
    ): PollCreateRequest {
        $question = trim(preg_replace('/\s+/', ' ', $question) ?? '');
        if ($question === '' || mb_strlen($question) > self::MAX_QUESTION_CHARS) {
            throw new \InvalidArgumentException('Poll question must be between 1 and '.self::MAX_QUESTION_CHARS.' characters.');
        }

        $cleanAnswers = [];
        $seen = [];
        foreach ($answers as $answer) {
            $text = is_array($answer) ? (string) ($answer['text'] ?? '') : (string) $answer;
            $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > self::MAX_ANSWER_CHARS) {
                throw new \InvalidArgumentException('Each poll option must be at most '.self::MAX_ANSWER_CHARS.' characters.');
            }
            $key = mb_strtolower($text);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $cleanAnswers[] = is_array($answer) && isset($answer['emoji'])
                ? ['text' => $text, 'emoji' => $answer['emoji']]
                : $text;
        }

        if (count($cleanAnswers) < self::MIN_ANSWERS || count($cleanAnswers) > self::MAX_ANSWERS) {
            throw new \InvalidArgumentException('A poll must have between '.self::MIN_ANSWERS.' and '.self::MAX_ANSWERS.' distinct options.');
        }

        if ($durationHours < self::MIN_DURATION_HOURS || $durationHours > self::MAX_DURATION_HOURS) {
            throw new \InvalidArgumentException('Poll duration must be between '.self::MIN_DURATION_HOURS.' and '.self::MAX_DURATION_HOURS.' hours.');
        }

        return (new PollCreateRequest($discord))
            ->setQuestion($question)
            ->setAnswers($cleanAnswers)
            ->setAllowMultiselect($allowMultiselect)
            ->setDuration($durationHours);
    }

    /**
     * Parses `Question | Option 1 | Option 2 [| ...]` inline custom poll syntax.
     *
     * @return array{question: string, answers: list<string>}|null
     */
    public static function parseInline(string $input): ?array
    {
        if (! str_contains($input, '|')) {
            return null;
        }
        $parts = array_values(array_filter(array_map('trim', explode('|', $input)), static fn (string $p): bool => $p !== ''));
        if (count($parts) < 3) {
            return null;
        }

        return [
            'question' => array_shift($parts),
            'answers' => $parts,
        ];
    }

    /**
     * Retrieves a preset native poll by type name (or builds a custom inline `Question | A | B` poll).
     *
     * @return PromiseInterface<PollCreateRequest>
     */
    public static function getPoll(Discord $discord, string $type): PromiseInterface
    {
        $trimmed = trim($type);
        if ($trimmed === '') {
            return reject(new \InvalidArgumentException(
                'Available preset polls: `'.implode('`, `', array_keys(self::listPolls())).'` — or pass `Question | Option 1 | Option 2`.'
            ));
        }

        if (str_contains($trimmed, '|')) {
            $parsed = self::parseInline($trimmed);
            if ($parsed === null) {
                return reject(new \InvalidArgumentException('Provide a question and at least 2 options separated by `|`, e.g. `poll Next map? | Nomads | TDM`.'));
            }
            try {
                return resolve(self::create($discord, $parsed['question'], $parsed['answers'], 1, false));
            } catch (\Throwable $e) {
                return reject($e);
            }
        }

        $key = strtoupper($trimmed);
        if (! isset(self::listPolls()[$key])) {
            return reject(new \InvalidArgumentException(
                "Unknown poll preset `$trimmed`. Available presets: `".implode('`, `', array_keys(self::listPolls())).'` — or pass `Question | Option 1 | Option 2`.'
            ));
        }

        return resolve(self::create(
            $discord,
            (string) constant('self::'.$key.'_QUESTION'),
            (array) constant('self::'.$key.'_ANSWERS'),
            (int) constant('self::'.$key.'_DURATION'),
            (bool) constant('self::'.$key.'_ALLOW_MULTISELECT'),
        ));
    }

    /**
     * Lists all built-in poll preset names.
     *
     * @return array<string, int>
     */
    public static function listPolls(): array
    {
        return array_flip(array_map(
            static fn (string $name): string => substr($name, 0, -9),
            array_filter(array_keys((new \ReflectionClass(__CLASS__))->getConstants()), static fn (string $name): bool => str_ends_with($name, '_QUESTION'))
        ));
    }
}
