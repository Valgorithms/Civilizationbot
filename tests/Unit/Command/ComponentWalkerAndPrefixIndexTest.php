<?php

declare(strict_types=1);

namespace Civ13\Tests\Unit\Command;

use Civ13\Civ13;
use Civ13\Command\ComponentWalker;
use Civ13\Relay\MessageContext;
use Civ13\Relay\PrefixCommandIndex;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Channel\Message;
use Discord\Parts\Guild\Guild;
use Discord\Parts\User\User;
use PHPUnit\Framework\TestCase;

final class ComponentWalkerAndPrefixIndexTest extends TestCase
{
    public function testComponentWalkerTextLengthOnCv2BuildersAndArrays(): void
    {
        $t1 = TextDisplay::new('Hello'); // 5
        $t2 = TextDisplay::new('Café ☕'); // 6 multibyte chars
        $section = Section::new()->addComponent($t2);
        $container = Container::new()
            ->addComponent($t1)
            ->addComponent($section);

        $builder = MessageBuilder::new()->addComponent($container);
        self::assertSame(11, ComponentWalker::textLength($builder));

        // Nested plain arrays & JsonSerializable objects.
        $serializable = new class implements \JsonSerializable {
            public function jsonSerialize(): array
            {
                return [
                    'type' => 17,
                    'components' => [
                        ['type' => 10, 'content' => 'Direct'],
                        ['type' => 9, 'components' => [['type' => 10, 'content' => 'Nest']]],
                    ],
                ];
            }
        };
        self::assertSame(10, ComponentWalker::textLength($serializable));

        // Depth limit guard prevents runaway recursion.
        $deep = ['type' => 10, 'content' => 'leaf'];
        for ($i = 0; $i < 40; $i++) {
            $deep = ['type' => 17, 'components' => [$deep]];
        }
        self::assertSame(0, ComponentWalker::textLength($deep));
    }

    public function testComponentWalkerArrayTreeAndFieldExtraction(): void
    {
        $msg = (new \ReflectionClass(Message::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(\Discord\Parts\Part::class, 'attributes'))->setValue($msg, [
            'components' => [
                ['type' => 17, 'components' => [['type' => 10, 'content' => 'Card']]],
            ],
        ]);

        $components = ComponentWalker::messageComponents($msg);
        self::assertCount(1, $components);
        self::assertSame('Card', $components[0]['components'][0]['content']);

        $obj = (object) ['data' => ['options' => ['a' => 1]]];
        self::assertSame(['options' => ['a' => 1]], ComponentWalker::field($obj, 'data'));
        self::assertSame([], ComponentWalker::field($obj, 'missing'));
    }

    public function testPrefixCommandIndexExactBucketAndWildcardPrecedence(): void
    {
        $noop = static fn (): bool => true;
        $handlers = [
            'ban' => $noop,
            'banlist' => $noop,
            'ping' => $noop,
            'pi' => $noop,
            'custom' => $noop,
            '' => $noop,
        ];
        $methods = [
            'ban' => 'str_starts_with',
            'banlist' => 'str_starts_with',
            'ping' => 'exact',
            'pi' => 'str_starts_with',
            'custom' => static fn (string $lower): bool => str_contains($lower, 'magic'),
            '' => 'str_starts_with',
        ];

        $index = new PrefixCommandIndex();
        self::assertTrue($index->needsRebuild($handlers));
        $index->rebuild($handlers, $methods);
        self::assertFalse($index->needsRebuild($handlers));

        // Exact wins over shorter prefix.
        self::assertSame('ping', $index->match('ping', $methods));
        self::assertSame('pi', $index->match('pingpong', $methods));

        // Longest-first inside the 'b' bucket.
        self::assertSame('banlist', $index->match('banlist all', $methods));
        self::assertSame('ban', $index->match('ban urist', $methods));

        // Wildcard matches unmatched strings.
        self::assertSame('', $index->match('unmatched text', $methods));

        // Test callable matcher when no wildcard is present.
        unset($handlers[''], $methods['']);
        self::assertTrue($index->needsRebuild($handlers));
        $index->rebuild($handlers, $methods);
        self::assertSame('custom', $index->match('cast magic spell', $methods));
        self::assertNull($index->match('ordinary chat', $methods));
    }

    public function testMessageContextSinglePassParse(): void
    {
        $civ = (new \ReflectionClass(Civ13::class))->newInstanceWithoutConstructor();
        $civ->owner_id = '111';
        $civ->allow_mention_prefix = true;
        $civ->command_symbol = '@Civilizationbot';
        $civ->discord = new class extends Discord {
            public string $id = '999';
            public function __construct() {}
            public function __destruct() {}
        };

        $attrProp = new \ReflectionProperty(\Discord\Parts\Part::class, 'attributes');
        $guild = (new \ReflectionClass(Guild::class))->newInstanceWithoutConstructor();
        $attrProp->setValue($guild, ['owner_id' => '111']);
        $human = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $attrProp->setValue($human, ['bot' => false]);
        $botAuthor = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $attrProp->setValue($botAuthor, ['bot' => true]);

        $msg = (new \ReflectionClass(StubMessageDouble::class))->newInstanceWithoutConstructor();
        $msg->fixture = [
            'guild' => $guild,
            'author' => $human,
            'webhook_id' => null,
            'content' => '<@!999> WhoIs Alice',
        ];

        $ctx = MessageContext::fromMessage($msg, $civ);
        self::assertTrue($ctx->called);
        self::assertSame('WhoIs Alice', $ctx->content);
        self::assertSame('whois alice', $ctx->contentLower);
        self::assertSame('whois', $ctx->firstToken);
        self::assertTrue($ctx->ownGuild);
        self::assertFalse($ctx->isBotOrWebhook);
        self::assertSame([
            'message_content' => 'WhoIs Alice',
            'message_content_lower' => 'whois alice',
            'called' => true,
        ], $ctx->toFilteredArray());

        // Bot message in non-command text.
        $msg->fixture['author'] = $botAuthor;
        $msg->fixture['content'] = 'plain OOC line';
        $botCtx = MessageContext::fromMessage($msg, $civ);
        self::assertFalse($botCtx->called);
        self::assertTrue($botCtx->isBotOrWebhook);
        self::assertSame('plain', $botCtx->firstToken);
    }
}

final class StubMessageDouble extends Message
{
    public array $fixture = [];

    public function __get(string $key): mixed
    {
        return $this->fixture[$key] ?? null;
    }

    public function __isset(string $key): bool
    {
        return isset($this->fixture[$key]);
    }

    public function __destruct()
    {
    }
}
