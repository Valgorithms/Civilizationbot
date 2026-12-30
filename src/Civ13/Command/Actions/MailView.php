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
use Civ13\World\Mail;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ mail view`: letters waiting for the caller's characters at their
 * faction boards in every land that is awake, and who each can write to.
 * Private to the caller, like work orders.
 */
final class MailView extends BaseAction
{
    public const KEY = 'mail.view';
    public const ACCENT = 0x8b5a2b;
    private const FOOTER = '-# Letters wait at the work board until collected in game with Collect letters. Only you see this.';
    private const NONE = "None of your characters in a land that's awake belongs to a faction with a work board.\n-# Letters go only to fellow members of your faction in the same land.";

    public function __construct(private Mail $mail)
    {
    }

    public function path(): array
    {
        return ['mail', 'view'];
    }

    public function category(): string
    {
        return 'World';
    }

    public function label(): string
    {
        return 'Letters';
    }

    public function description(): string
    {
        return 'Letters waiting for your characters at their faction board';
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

        return $this->mail->load($invocation->userId)->then(fn (array $found) => CustomId::withPrefix($prefix, static fn () => self::card($found)));
    }

    public static function privateOnly(Invocation $invocation): ?Reply
    {
        return in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true) ? null
            : Reply::error('Letters are private. Use `/civ mail view` to read yours.');
    }

    /** Letter text with its line breaks kept and nothing else formatted. */
    public static function letterText(string $text): string
    {
        $lines = preg_split('/\R/u', $text) ?: [];

        return implode("\n", array_map(fn (string $line) => '> '.WorkOrders::escape($line), $lines));
    }

    /** @param array{writers: list<array>, unreachable: list<string>, unsupported?: list<string>, delay: ?int} $found */
    public static function card(array $found, ?string $notice = null): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)->addComponent(TextDisplay::new('## Letters'));
        if ($notice !== null) {
            $container->addComponent(TextDisplay::new(Reply::clip($notice, 500)));
        }
        if (! $found['writers']) {
            $container->addComponent(TextDisplay::new(self::NONE));
        }
        $silent = $found['unreachable'] ? Reply::clip('-# Couldn\'t read letters from '.implode(', ', array_map([WorkOrders::class, 'escape'], $found['unreachable'])).'.', 300) : null;
        $unsupported = ($found['unsupported'] ?? []) ? Reply::clip("-# Letters from Discord aren't available in ".implode(', ', array_map([WorkOrders::class, 'escape'], $found['unsupported'])).' yet.', 300) : null;
        $budget = WorkOrders::TEXT_BUDGET - 400 - ($notice !== null ? 500 : 0) - ($silent !== null ? mb_strlen($silent) : 0) - ($unsupported !== null ? mb_strlen($unsupported) : 0);
        $omitted = 0;
        foreach ($found['writers'] as $writer) {
            if ($budget < 200) {
                ++$omitted;
                continue;
            }
            $lines = ['### '.WorkOrders::escape($writer['name']).' · '.WorkOrders::escape($writer['faction']).' · '.WorkOrders::escape($writer['land'])];
            if (! $writer['letters']) {
                $lines[] = 'No letters waiting.';
            }
            foreach ($writer['letters'] as $letter) {
                $lines[] = '**From '.WorkOrders::escape($letter['from']).'**';
                $lines[] = self::letterText($letter['text']);
            }
            if ($writer['on_the_way']) {
                $lines[] = "-# {$writer['on_the_way']} of your letters ".($writer['on_the_way'] === 1 ? 'is' : 'are').' on the way.';
            }
            $lines[] = $writer['members']
                ? '-# Can write to: '.implode(', ', array_map([WorkOrders::class, 'escape'], $writer['members']))
                : '-# No other member of your faction lives in this land.';
            $text = Reply::clip(implode("\n", $lines), min(2000, $budget));
            $budget -= mb_strlen($text);
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($text));
        }
        if ($omitted) {
            $container->addComponent(TextDisplay::new("-# $omitted more character".($omitted === 1 ? '' : 's').' left out to fit Discord\'s message limit.'));
        }
        if ($silent !== null) {
            $container->addComponent(TextDisplay::new($silent));
        }
        if ($unsupported !== null) {
            $container->addComponent(TextDisplay::new($unsupported));
        }
        if (is_int($found['delay'])) {
            $container->addComponent(TextDisplay::new('-# A letter takes about '.($found['delay'] < 1 ? 'a minute' : "{$found['delay']} minute".($found['delay'] === 1 ? '' : 's')).' to arrive.'));
        }
        $container->addComponent(TextDisplay::new(self::FOOTER));
        $buttons = ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(self::KEY))->setLabel('Refresh'));
        if (array_filter($found['writers'], fn (array $w) => $w['members'])) {
            $buttons->addComponent(Button::new(Button::STYLE_PRIMARY, CustomId::run(MailSend::KEY))->setLabel('Write a letter'));
        }

        return Reply::v2([$container, $buttons]);
    }
}
