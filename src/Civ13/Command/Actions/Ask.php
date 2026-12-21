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

namespace Civ13\Command\Actions;

use Civ13\Command\BaseAction;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\World\PlayerHelp;
use Civ13\World\PlayerHelpError;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ ask <question>`: the game's Ask for Help, from Discord. The answer
 * card has "Ask a follow-up" (a form whose question continues the same
 * conversation) and "Share in this channel" (posts this private card as it
 * is, without asking again). Conversations live in memory for a few hours;
 * only the person who asked can follow up.
 *
 * Built with `$staff`, it is `/civstaff code <question>` (Admin and up): the
 * same Help, which may also search master's code and the full wiki source.
 * Its cards have no Share button, since answers can name hidden systems.
 */
final class Ask extends BaseAction
{
    public const KEY = 'ask';
    public const STAFF_KEY = 'code';
    public const ACCENT = 0x3b82f6;
    public const KEEP_SECONDS = 21600;
    public const MAX_CONVERSATIONS = 500;

    /** @var array<string, array{owner: string, turns: list<array{question: string, answer: string}>, at: int}> */
    private array $conversations = [];
    private \Closure $clock;

    public function __construct(private PlayerHelp $help, ?callable $clock = null, private bool $staff = false)
    {
        $this->clock = \Closure::fromCallable($clock ?? 'time');
    }

    public function path(): array
    {
        return [$this->staff ? self::STAFF_KEY : self::KEY];
    }

    public function tier(): Tier
    {
        return $this->staff ? Tier::Admin : Tier::Everyone;
    }

    public function category(): string
    {
        return $this->staff ? 'Technical' : 'General';
    }

    public function label(): string
    {
        return $this->staff ? 'Ask about the code' : 'Ask for Help';
    }

    public function description(): string
    {
        return $this->staff
            ? "Ask Help about Civ13, searching master's code and the full wiki"
            : 'Ask a Civ13 gameplay question, answered like Ask for Help in game';
    }

    public function params(): array
    {
        return [Param::string('question', $this->staff ? 'Your question about Civ13 or its code' : 'Your Civ13 gameplay question', true, PlayerHelp::QUESTION_BYTES)];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $question = $invocation->arg('question');
        if (! is_string($question) || trim($question) === '') {
            return resolve(Reply::error('Ask a question of 1 to 500 characters.'));
        }
        $this->forget();
        $id = $invocation->arg('value');
        $talk = is_string($id) ? ($this->conversations[$id] ?? null) : null;
        if ($talk !== null && $talk['owner'] !== $invocation->userId) {
            return resolve(Reply::error('Only the person who asked can follow up. Use `'.($this->staff ? '/civstaff code' : '/civ ask').'` to ask your own question.'));
        }
        if ($talk === null) {
            // A new question, or a follow-up to one forgotten since (a restart): start afresh.
            $id = 'c'.bin2hex(random_bytes(5));
            $talk = ['owner' => $invocation->userId, 'turns' => [], 'at' => ($this->clock)()];
        }
        $question = trim($question);

        return $this->help->ask($invocation->userId, $question, $talk['turns'], $this->staff)->then(
            function (string $answer) use ($id, $talk, $question, $invocation): Reply {
                $talk['turns'][] = ['question' => $question, 'answer' => $answer];
                $talk['turns'] = array_slice($talk['turns'], -PlayerHelp::HISTORY_PAIRS);
                $talk['at'] = ($this->clock)();
                unset($this->conversations[$id]);
                $this->conversations[$id] = $talk;
                $this->forget();

                return self::card($question, $answer, $id, count($talk['turns']), $invocation->source, $this->staff);
            },
            fn (\Throwable $e): Reply => Reply::error($e instanceof PlayerHelpError ? $e->getMessage() : "Help couldn't answer that right now. Try again later.")
        );
    }

    /** The answer card. Buttons show where the reply is the asker's own: private, or their prefix reply. Pure. */
    public static function card(string $question, string $answer, string $conversation, int $turn, string $source, bool $staff = false): Reply
    {
        $quoted = '> '.str_replace("\n", "\n> ", Reply::clip($question, PlayerHelp::QUESTION_BYTES));
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new('## '.($staff ? 'Ask about the code' : 'Ask for Help')."\n".$quoted))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new(Reply::clip($answer, Reply::TEXT_LIMIT - 800)));
        if ($turn > 1) {
            $container->addComponent(TextDisplay::new("-# Follow-up $turn in this conversation."));
        }
        if ($source === Invocation::SOURCE_SHARE) {
            return Reply::v2([$container]);
        }
        $buttons = ActionRow::new()->addComponent(Button::new(Button::STYLE_PRIMARY, CustomId::open($staff ? self::STAFF_KEY : self::KEY, $conversation))->setLabel('Ask a follow-up'));
        if ($source !== Invocation::SOURCE_PREFIX && ! $staff) {
            // A prefix reply is already in the channel.
            $buttons->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::repost(self::KEY))->setLabel('Share in this channel'));
        }

        return Reply::v2([$container, $buttons]);
    }

    /** Drops conversations idle for KEEP_SECONDS, then the oldest past MAX_CONVERSATIONS. */
    private function forget(): void
    {
        $now = ($this->clock)();
        $this->conversations = array_filter($this->conversations, fn (array $talk): bool => $now - $talk['at'] < self::KEEP_SECONDS);
        while (count($this->conversations) > self::MAX_CONVERSATIONS) {
            array_shift($this->conversations);
        }
    }

    /** @return int Conversations kept, for tests. */
    public function kept(): int
    {
        return count($this->conversations);
    }
}
