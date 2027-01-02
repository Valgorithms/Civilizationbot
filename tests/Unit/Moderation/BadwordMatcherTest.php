<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Moderation;

use Civ13\Moderation\BadwordMatcher;
use Civ13\Moderator;
use PHPUnit\Framework\TestCase;

final class BadwordMatcherTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        // Civ13\ModerationMethod is declared inside Moderator.php.
        class_exists(Moderator::class);
    }

    protected function tearDown(): void
    {
        BadwordMatcher::clearCache();
    }

    public function testExactWordAndPhraseMatching(): void
    {
        $matcher = new BadwordMatcher([
            ['word' => 'coon', 'method' => 'exact', 'category' => 'racism'],
            ['word' => 'bad phrase', 'method' => 'exact', 'category' => 'phrase'],
        ]);

        self::assertCount(1, $matcher->matchLower('hello coon world'));
        self::assertSame('racism', $matcher->matchLower('hello coon world')[0]['category']);
        self::assertSame([], $matcher->matchLower('look at that raccoon and cocoon'));

        self::assertCount(1, $matcher->matchLower('this is a bad phrase here'));
        self::assertSame('phrase', $matcher->matchLower('this is a bad phrase here')[0]['category']);
        self::assertSame([], $matcher->matchLower('this is a bad phrases test'));
    }

    public function testContainsStartsWithAndEndsWithMethods(): void
    {
        $matcher = new BadwordMatcher([
            ['word' => 'discord.gg', 'method' => 'str_contains', 'category' => 'ad'],
            ['word' => 'prefixbad', 'method' => 'str_starts_with', 'category' => 'starts'],
            ['word' => 'suffixbad', 'method' => 'str_ends_with', 'category' => 'ends'],
        ]);

        self::assertSame('ad', $matcher->matchLower('join discord.gg/civ13 now')[0]['category']);
        self::assertSame('starts', $matcher->matchLower('prefixbad message')[0]['category']);
        self::assertSame([], $matcher->matchLower('not prefixbad message'));
        self::assertSame('ends', $matcher->matchLower('message suffixbad')[0]['category']);
        self::assertSame([], $matcher->matchLower('suffixbad in middle'));
    }

    public function testUnicodeScriptsAndCleanAsciiText(): void
    {
        $matcher = new BadwordMatcher([
            ['word' => 'RU', 'method' => 'russian', 'category' => 'ru'],
            ['word' => 'CN', 'method' => 'chinese', 'category' => 'cn'],
            ['word' => 'KR', 'method' => 'korean', 'category' => 'kr'],
        ]);

        self::assertSame([], $matcher->matchLower('completely clean english ascii sentence!'));
        self::assertSame([], $matcher->matchLower(''));
        self::assertSame('ru', $matcher->matchLower('привет мир')[0]['category']);
        self::assertSame('cn', $matcher->matchLower('你好世界')[0]['category']);
        self::assertSame('kr', $matcher->matchLower('안녕하세요')[0]['category']);
    }

    public function testDeduplicatesPerCategoryAndPreservesRuleOrder(): void
    {
        $rules = [
            ['word' => 'firsttoxic', 'method' => 'exact', 'category' => 'toxic'],
            ['word' => 'secondtoxic', 'method' => 'exact', 'category' => 'toxic'],
            ['word' => 'adlink', 'method' => 'str_contains', 'category' => 'ad'],
        ];
        $matcher = BadwordMatcher::forRules($rules);

        $matches = $matcher->matchLower('adlink and secondtoxic plus firsttoxic');
        self::assertCount(2, $matches);
        // Must preserve original rule order ('toxic' before 'ad') and pick first rule in 'toxic'.
        self::assertSame('firsttoxic', $matches[0]['word']);
        self::assertSame('adlink', $matches[1]['word']);

        // Static cache returns same compiled matcher for identical rules.
        self::assertSame($matcher, BadwordMatcher::forRules($rules));
    }

    public function testForRulesCacheDistinguishesDifferingRuleMetadata(): void
    {
        $oocRules = [
            [
                'word' => 'toxicword',
                'method' => 'exact',
                'category' => 'toxic',
                'reason' => 'OOC Reason',
                'warnings' => 2,
                'duration' => '60 minutes',
            ],
        ];
        $icRules = [
            [
                'word' => 'toxicword',
                'method' => 'exact',
                'category' => 'toxic',
                'reason' => 'IC Reason',
                'warnings' => 0,
                'duration' => '999 years',
            ],
        ];

        $oocMatches = BadwordMatcher::forRules($oocRules)->matchLower('you are a toxicword');
        $icMatches = BadwordMatcher::forRules($icRules)->matchLower('you are a toxicword');

        self::assertCount(1, $oocMatches);
        self::assertCount(1, $icMatches);
        self::assertSame('OOC Reason', $oocMatches[0]['reason']);
        self::assertSame('IC Reason', $icMatches[0]['reason']);
        self::assertSame(0, $icMatches[0]['warnings']);
        self::assertSame('999 years', $icMatches[0]['duration']);
    }

    public function testHandlesTwentyKilobytePathologicalNonMatchingInputsQuickly(): void
    {
        $matcher = new BadwordMatcher([
            ['word' => 'coon', 'method' => 'exact', 'category' => 'exact'],
            ['word' => 'discord.gg', 'method' => 'str_contains', 'category' => 'contains'],
            ['word' => 'spamstart', 'method' => 'str_starts_with', 'category' => 'starts'],
            ['word' => 'spamend', 'method' => 'str_ends_with', 'category' => 'ends'],
            ['word' => '', 'method' => 'russian', 'category' => 'ru'],
            ['word' => '', 'method' => 'chinese', 'category' => 'cn'],
            ['word' => '', 'method' => 'korean', 'category' => 'kr'],
        ]);

        $payloads = [
            str_repeat('raccoon ', 2560),
            str_repeat('discord.g ', 2048),
            str_repeat('αβγδ ', 2500),
        ];

        foreach ($payloads as $payload) {
            $t0 = hrtime(true);
            $result = $matcher->matchLower(strtolower($payload));
            $elapsedMs = (hrtime(true) - $t0) / 1_000_000.0;

            self::assertSame([], $result);
            self::assertLessThan(50.0, $elapsedMs);
        }
    }
}
