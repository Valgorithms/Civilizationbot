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
use Civ13\Polls;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Discord;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civstaff poll`: builds Discord native polls from Civ13 presets or custom options.
 *
 * Replaces the retired CV2Poll message command with proper `PollCreateRequest`
 * delivery (never setting `IS_COMPONENTS_V2` on poll messages) plus a CV2 preset
 * launcher card when invoked without arguments.
 */
final class StaffPoll extends BaseAction
{
    public const KEY = 'poll';
    public const ACCENT = 0x5865f2;

    private const PRESETS = [
        'version' => ['label' => 'Version (13/14)', 'summary' => '13 / 14'],
        'gamemode' => ['label' => 'Gamemode (Nomads/TDM/RP)', 'summary' => 'Nomads / TDM / RP'],
        'epoch' => ['label' => 'Epoch', 'summary' => 'Stone through Modern'],
        'research' => ['label' => 'Research method', 'summary' => 'Auto / Classic / Locked'],
        'mapswap' => ['label' => 'Map swap (Yes/No)', 'summary' => 'Yes / No'],
    ];

    /** @var \Closure(): Discord */
    private \Closure $discord;

    /**
     * @param callable(): Discord $discord Factory returning the Discord instance used to build {@see \Discord\Parts\Channel\Message\Poll\PollCreateRequest}.
     */
    public function __construct(callable $discord)
    {
        $this->discord = \Closure::fromCallable($discord);
    }

    public function path(): array
    {
        return ['poll'];
    }

    public function category(): string
    {
        return 'Staff';
    }

    public function label(): string
    {
        return 'Create poll';
    }

    public function description(): string
    {
        return 'Create a Discord native poll from a preset or custom options';
    }

    public function tier(): Tier
    {
        return Tier::Admin;
    }

    public function ephemeral(): bool
    {
        return false;
    }

    public function params(): array
    {
        return [
            Param::choice(
                'preset',
                'Use a built-in Civ13 poll preset (leave blank for custom)',
                [
                    'Version (13/14)' => 'version',
                    'Gamemode (Nomads/TDM/RP)' => 'gamemode',
                    'Epoch' => 'epoch',
                    'Research method' => 'research',
                    'Map swap (Yes/No)' => 'mapswap',
                ],
                false
            ),
            Param::string('question', 'Custom poll question (max 300 chars)', false, 300),
            Param::string('options', 'Custom choices separated by | or newlines (2-10 options, max 55 chars each)', false, 600),
            Param::integer('hours', 'Duration in hours (1 to 768, default 24)', false),
            Param::choice(
                'multiselect',
                'Allow choosing multiple answers?',
                [
                    'Single choice' => 'no',
                    'Multiple choices' => 'yes',
                ],
                false
            ),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $value = (string) ($invocation->arg('value') ?? '');
        $preset = $invocation->arg('preset');
        $question = $invocation->arg('question');
        $options = $invocation->arg('options');
        $hours = $invocation->arg('hours');
        $multiselect = $invocation->arg('multiselect');

        // One-click preset button on the CV2 launcher card: p_<preset>
        if (preg_match('/^p_([a-z0-9_]+)$/D', $value, $m)) {
            $preset = $m[1];
        }

        if (is_string($preset) && $preset !== '') {
            return resolve($this->buildPreset(
                $preset,
                is_int($hours) ? $hours : null,
                is_string($multiselect) ? ($multiselect === 'yes') : null,
            ));
        }

        $hasQuestion = is_string($question) && trim($question) !== '';
        $hasOptions = is_string($options) && trim($options) !== '';
        if ($hasQuestion || $hasOptions) {
            if (! $hasQuestion || ! $hasOptions) {
                return resolve(Reply::error('Custom polls require both a `question` and at least 2 `options` separated by `|` or newlines.'));
            }

            return resolve($this->buildCustom(
                $question,
                $options,
                is_int($hours) ? $hours : 24,
                is_string($multiselect) && $multiselect === 'yes',
            ));
        }

        if ($value === 'custom') {
            return resolve(Reply::error('Provide a poll `question` and 2–10 `options` (or select a `preset`).'));
        }

        return resolve($this->launcherCard());
    }

    private function buildPreset(string $preset, ?int $hoursOverride, ?bool $multiOverride): Reply
    {
        $key = strtoupper(trim($preset));
        if (! isset(Polls::listPolls()[$key])) {
            return Reply::error('Unknown poll preset `'.trim($preset).'`. Available presets: `'.implode('`, `', array_keys(self::PRESETS)).'`.');
        }

        $question = (string) constant(Polls::class.'::'.$key.'_QUESTION');
        $answers = (array) constant(Polls::class.'::'.$key.'_ANSWERS');
        $duration = $hoursOverride ?? (int) constant(Polls::class.'::'.$key.'_DURATION');
        $allowMulti = $multiOverride ?? (bool) constant(Polls::class.'::'.$key.'_ALLOW_MULTISELECT');

        try {
            $poll = Polls::create(($this->discord)(), $question, $answers, $duration, $allowMulti);
        } catch (\InvalidArgumentException|\LengthException|\OutOfRangeException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::poll($poll);
    }

    private function buildCustom(string $question, string $rawOptions, int $hours, bool $allowMulti): Reply
    {
        $answers = preg_split('/\r\n|\r|\n|\|/', $rawOptions) ?: [];
        try {
            $poll = Polls::create(($this->discord)(), $question, $answers, $hours, $allowMulti);
        } catch (\InvalidArgumentException|\LengthException|\OutOfRangeException $e) {
            return Reply::error($e->getMessage());
        }

        return Reply::poll($poll);
    }

    private function launcherCard(): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## 📊 Create Poll\nPick a built-in Civ13 preset for a one-click native Discord poll, or open the custom form."))
            ->addComponent(Separator::new());

        foreach (self::PRESETS as $slug => $meta) {
            $key = strtoupper($slug);
            $duration = (int) constant(Polls::class.'::'.$key.'_DURATION');
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new("**{$meta['label']}**\n{$meta['summary']} · {$duration}h"))
                    ->setAccessory(
                        Button::new(Button::STYLE_SECONDARY, CustomId::share(self::KEY, "p_{$slug}"))
                            ->setLabel('Post poll')
                    )
            );
        }

        $container->addComponent(Separator::new())
            ->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new("**Custom poll**\nSet your own question, 2–10 options, duration (1–768h), and multi-select."))
                    ->setAccessory(
                        Button::new(Button::STYLE_PRIMARY, CustomId::open(self::KEY, 'custom'))
                            ->setLabel('Custom poll')
                    )
            );

        return Reply::v2([$container]);
    }
}
