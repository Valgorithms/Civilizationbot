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
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\World\AgentBridgeError;
use Civ13\World\AiJobs;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\SelectMenuOption;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ ai view`: the caller's characters and the AI jobs they can send to
 * the ones they aren't playing. Personal, so it only answers privately.
 */
final class AiView extends BaseAction
{
    public const KEY = 'ai.view';
    public const ACCENT = 0x5B8DEF;

    public function __construct(private AiJobs $jobs)
    {
    }

    public function path(): array
    {
        return ['ai', 'view'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'AI jobs';
    }

    public function description(): string
    {
        return 'Give your other characters AI jobs while you are away, or check and reclaim them';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if ($refusal = self::privateOnly($invocation)) {
            return resolve($refusal);
        }

        $prefix = CustomId::activePrefix();

        return $this->jobs->slots($invocation->userId)->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found)), fn (\Throwable $e) => self::failure($e));
    }

    public static function privateOnly(Invocation $invocation): ?Reply
    {
        return in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true) ? null
            : Reply::error('AI jobs are private. Use `/civ ai view`.');
    }

    public static function failure(\Throwable $e): Reply
    {
        if ($e instanceof AgentBridgeError && in_array($e->code_name, ['refused', 'not_found', 'invalid_args'], true)) {
            return Reply::error($e->getMessage());
        }

        return Reply::error("The game didn't answer. Try again in a moment.");
    }

    /** @param array{slots: list<array>, jobs: bool, starts: bool} $found */
    public static function card(array $found, ?string $notice = null): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)->addComponent(TextDisplay::new('## AI jobs'));
        if ($notice !== null) {
            $container->addComponent(TextDisplay::new(Reply::clip($notice, 1200)));
        }
        $rows = [];
        $others = 0;
        $options = 0;
        $select = StringSelect::new(CustomId::pick(AiRun::KEY))->setPlaceholder('Choose a character and a job');
        $truncated = false;
        foreach ($found['slots'] as $slot) {
            $name = self::name($slot);
            if ($slot['active']) {
                $container->addComponent(Separator::new())->addComponent(TextDisplay::new("**$name** · played now"));
                continue;
            }
            ++$others;
            $wait = $slot['return_wait'] > 0 ? ' · can be played again in '.self::duration($slot['return_wait']) : '';
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new("**$name**$wait"));
            if (! $found['jobs']) {
                continue;
            }
            // One menu for every character: custom ids must be unique in a message, capped at Discord's 25 options.
            $short = $slot['name'] !== null ? Reply::clip($slot['name'], 40) : "Character {$slot['slot']}";
            foreach (AiJobs::JOBS as $job => $label) {
                if (in_array($job, ['status', 'reclaim'], true) || $found['starts']) {
                    if ($options >= Registry::MAX_OPTIONS) {
                        $truncated = true;
                        break;
                    }
                    $select->addOption(SelectMenuOption::new(Reply::clip("$short: $label", 100), "$job-{$slot['slot']}"));
                    ++$options;
                }
            }
        }
        if ($options) {
            $rows[] = ActionRow::new()->addComponent($select);
        }
        if (! $others) {
            $container->addComponent(TextDisplay::new('You have no other unlocked characters. AI jobs are for the characters you are not playing.'));
        } elseif (! $found['jobs']) {
            $container->addComponent(TextDisplay::new("-# No land that's awake can reach the AI job service right now."));
        } elseif (! $found['starts']) {
            $container->addComponent(TextDisplay::new("-# You can check and reclaim jobs. Starting one needs a land that's awake with AI jobs switched on."));
        }
        if ($truncated) {
            $container->addComponent(TextDisplay::new('-# Showing the first '.Registry::MAX_OPTIONS.' character/job choices (Discord menu limit). Use `/civ ai run` directly for other combinations.'));
        }
        $container->addComponent(TextDisplay::new('-# Your character must be asleep in their home land while that land is online. Requests never wake a sleeping land. Only you see this.'));
        $buttons = ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(self::KEY))->setLabel('Refresh'));
        if ($others && $found['starts']) {
            $buttons->addComponent(Button::new(Button::STYLE_PRIMARY, CustomId::run(AiOrder::KEY))->setLabel('Workshop order'));
        }

        return Reply::v2([$container, ...$rows, $buttons]);
    }

    public static function name(array $slot): string
    {
        return $slot['name'] !== null ? self::escape($slot['name'])." (character {$slot['slot']})" : "Character {$slot['slot']}";
    }

    public static function duration(int $seconds): string
    {
        return $seconds >= 3600 ? intdiv($seconds, 3600).' h '.intdiv($seconds % 3600, 60).' min' : max(1, intdiv($seconds + 59, 60)).' min';
    }

    public static function escape(string $text): string
    {
        return addcslashes($text, '\\*_~`|>#<[]()@:');
    }

    /** The reply after a job request: the home land's answer, then a fresh card. */
    public static function answered(AiJobs $jobs, string $userId, array $outcome): PromiseInterface
    {
        $icon = in_array($outcome['state'], ['ASSIGNED', 'RECLAIMED', 'WORKING', 'WORKSHOP', 'PLANKS_QUEUED', 'ORDER_QUEUED', 'WAITING_WORKER'], true) ? '✅' : 'ℹ️';
        $notice = "$icon ".self::escape($outcome['message']);
        $prefix = CustomId::activePrefix();

        return $jobs->slots($userId)->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found, $notice)), fn () => Reply::text($notice, 'AI jobs'));
    }
}
