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
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\World\AgentBridgeError;
use Civ13\World\WorkBoards;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ orders requests`: the plans and orders on the caller's faction boards
 * that wait for a leader's or officer's approval, with Approve and Decline.
 * The same buttons sit on a `plan_waiting` notice (World\Notices). The game
 * finds the character by the Discord ID of whoever pressed the button and
 * checks their standing, so a button grants nothing by itself.
 */
final class WorkRequests extends BaseAction
{
    public const KEY = 'orders.requests';
    /** Requests on one card: each takes four of the 40 components Discord allows. */
    public const SHOWN = 5;
    private const TEXT = 450;

    public function __construct(private WorkBoards $boards)
    {
    }

    public function path(): array
    {
        return ['orders', 'requests'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Requests to approve';
    }

    public function description(): string
    {
        return 'Leaders and officers: approve or decline plans waiting on your work board';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('Requests are private to your faction. Use `/civ orders requests` to see them.'));
        }
        $prefix = CustomId::activePrefix();
        $value = $invocation->arg('value');
        if (is_string($value) && str_starts_with($value, 'w-')) {
            return $this->wake($invocation->userId, substr($value, 2), $prefix);
        }
        if (is_string($value) && $value !== '') {
            $picked = WorkBoards::parseAnswerValue($value);

            return $picked === null ? resolve(Reply::error("That button isn't valid any more. Use `/civ orders requests`.")) : $this->answer($invocation->userId, $picked, $prefix);
        }

        return $this->boards->requests($invocation->userId)->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found)));
    }

    /** @param array{answer: string, slot: int, ticket: string, region: string} $picked */
    private function answer(string $userId, array $picked, string $prefix): PromiseInterface
    {
        return $this->boards->bridge()->regions()->then(function (array $regions) use ($userId, $picked, $prefix) {
            $region = $regions[$picked['region']] ?? null;
            if ($region === null) {
                // Asleep or down: the card offers to wake it.
                return $this->boards->requests($userId)->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found, "That land isn't awake, so nothing was changed.")));
            }

            return $this->boards->bridge()->call($region['port'], 'plans_answer', [
                'discord' => $userId, 'slot' => $picked['slot'], 'plan' => $picked['ticket'], 'answer' => $picked['answer'],
            ])->then(function ($result) use ($userId, $picked, $prefix) {
                $name = is_array($result) && is_string($result['name'] ?? null) ? WorkOrders::escape(mb_substr($result['name'], 0, 80)) : 'the request';
                $done = $picked['answer'] === 'approve' ? "✅ Approved: $name." : "Declined: $name. It is off the board.";

                return $this->boards->requests($userId)->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found, $done)));
            }, fn (\Throwable $e) => self::failure($e));
        });
    }

    private function wake(string $userId, string $regionId, string $prefix): PromiseInterface
    {
        return $this->boards->wake($userId, $regionId)->then(
            fn (array $woke) => $this->boards->requests($userId, $woke['region'])->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found, WorkOrders::escape($woke['land']).($woke['awake'] ? ' is awake.' : ' is still waking. Press Refresh in a minute.')))),
            fn (\Throwable $e) => $e instanceof \InvalidArgumentException || ($e instanceof AgentBridgeError && $e->code_name === 'refused')
                ? Reply::error($e->getMessage())
                : Reply::error("The host didn't answer, so the land may still be asleep. Try again in a moment.")
        );
    }

    /** A game refusal names its reason; a lost reply may still have been applied. */
    public static function failure(\Throwable $e): Reply
    {
        if ($e instanceof AgentBridgeError && in_array($e->code_name, WorkOrders::REFUSALS, true)) {
            return Reply::error($e->getMessage());
        }
        if ($e instanceof AgentBridgeError && in_array($e->code_name, \Civ13\World\Mail::UNSUPPORTED, true)) {
            return Reply::error("That land can't take approvals from Discord yet. Nothing was changed.");
        }

        return Reply::error('No answer came back from the land, so your answer may or may not have gone through. Check with `/civ orders requests`.');
    }

    /** @param array{boards: list<array>, unreachable: list<string>, unsupported?: list<string>, sleeping?: list<array>} $found */
    public static function card(array $found, ?string $notice = null): Reply
    {
        $container = Container::new()->setAccentColor(WorkOrders::ACCENT)->addComponent(TextDisplay::new('## Requests to approve'));
        if ($notice !== null) {
            $container->addComponent(TextDisplay::new(Reply::clip($notice, 300)));
        }
        $shown = 0;
        $left = 0;
        foreach ($found['boards'] as $board) {
            $left += $board['more'];
            foreach ($board['requests'] as $request) {
                $row = $shown < self::SHOWN ? self::buttons($board['slot'], $request['id'], $board['region']) : null;
                if ($row === null) {
                    ++$left;
                    continue;
                }
                ++$shown;
                $title = '### '.WorkOrders::escape($request['name']).($request['wanted'] > 1 ? " × {$request['wanted']}" : '')
                    ."\n-# ".WorkOrders::escape($board['faction']).' · '.WorkOrders::escape($board['land']).($request['what'] !== '' ? ' · '.WorkOrders::escape($request['what']) : '');
                $container->addComponent(TextDisplay::new(Reply::clip($title."\n".WorkOrders::escape($request['text']), self::TEXT)))->addComponent($row);
            }
        }
        if (! $shown && ! $left) {
            $container->addComponent(TextDisplay::new($found['boards'] ? 'Nothing is waiting for your approval.' : "None of your characters in a land that's awake leads a faction with a work board, or keeps its plans."));
        }
        if ($left) {
            $container->addComponent(TextDisplay::new("-# $left more waiting. They show here as you answer these, or at the board in game."));
        }
        [$sleepText, $wakeRow] = WorkOrders::sleepingLands($found['sleeping'] ?? [], self::KEY);
        if ($sleepText !== null) {
            $container->addComponent(TextDisplay::new($sleepText));
        }
        foreach (['unreachable' => 'No answer from ', 'unsupported' => 'No approvals from Discord yet in '] as $key => $label) {
            if ($found[$key] ?? []) {
                $container->addComponent(TextDisplay::new(Reply::clip("-# $label".implode(', ', array_map([WorkOrders::class, 'escape'], $found[$key])).'.', 250)));
            }
        }
        $container->addComponent(TextDisplay::new('-# Only you see this.'));
        $components = [$container, ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(self::KEY))->setLabel('Refresh'))];
        if ($wakeRow !== null) {
            $components[] = $wakeRow;
        }

        return Reply::v2($components);
    }

    /** Approve and Decline for one request, or null when it can't be named in a button. */
    private static function buttons(int $slot, string $ticket, string $region): ?ActionRow
    {
        $approve = WorkBoards::answerValue('approve', $slot, $ticket, $region);
        $decline = WorkBoards::answerValue('decline', $slot, $ticket, $region);
        if ($approve === null || $decline === null) {
            return null;
        }

        return ActionRow::new()
            ->addComponent(Button::new(Button::STYLE_SUCCESS, CustomId::act(self::KEY, $approve))->setLabel('Approve'))
            ->addComponent(Button::new(Button::STYLE_DANGER, CustomId::act(self::KEY, $decline))->setLabel('Decline'));
    }

    /** The buttons under a notice: its own answers when it names the request, and the whole list. */
    public static function noticeButtons(?array $request): ActionRow
    {
        $row = ($request === null ? null : self::buttons($request['slot'], $request['ticket'], $request['region'])) ?? ActionRow::new();

        return $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(self::KEY))->setLabel('All requests'));
    }
}
