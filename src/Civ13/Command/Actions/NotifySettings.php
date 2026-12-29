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
use Civ13\World\Notices;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ notify settings`: turn each kind of notice about your own characters on
 * or off. Everything starts off. Private: the buttons toggle and re-draw.
 */
final class NotifySettings extends BaseAction
{
    public const KEY = 'notify.settings';
    public const ACCENT = 0x6b8e23;

    public function __construct(private Notices $notices)
    {
    }

    public function path(): array
    {
        return ['notify', 'settings'];
    }

    public function category(): string
    {
        return 'Character';
    }

    public function label(): string
    {
        return 'Notifications';
    }

    public function description(): string
    {
        return 'Choose which notices you get about your characters while you are away';
    }

    public function tier(): Tier
    {
        return Tier::Verified;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('Notification settings are private. Use `/civ notify settings`.'));
        }
        $notice = null;
        $kind = $invocation->arg('value');
        if (is_string($kind) && $kind !== '') {
            try {
                $on = $this->notices->toggle($invocation->userId, $kind);
                $notice = (Notices::KINDS[$kind][0] ?? $kind).($on ? ' is on.' : ' is off.');
            } catch (\InvalidArgumentException $e) {
                return resolve(Reply::error($e->getMessage()));
            }
        }

        return resolve(self::card($this->notices->settings($invocation->userId), $notice));
    }

    /** @param array<string, bool> $settings */
    public static function card(array $settings, ?string $notice = null): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)->addComponent(TextDisplay::new('## Notifications'));
        $lines = [];
        foreach (Notices::KINDS as $kind => [$label]) {
            $lines[] = (($settings[$kind] ?? false) ? '🟢 ' : '⚪ ').$label;
        }
        $container->addComponent(TextDisplay::new(implode("\n", $lines)));
        if ($notice !== null) {
            $container->addComponent(TextDisplay::new(Reply::clip($notice, 200)));
        }
        $container->addComponent(TextDisplay::new('-# Notices about your own characters only, at most '.Notices::PER_HOUR.' an hour, in your own private thread in #mail that only you can see (or by DM if #mail is unavailable and your Discord privacy settings allow DMs). Your Discord must be verified to your game account. Only you see this.'));
        $rows = [];
        $row = ActionRow::new();
        foreach (Notices::KINDS as $kind => [$label]) {
            if (count($row->getComponents()) === 5) {
                $rows[] = $row;
                $row = ActionRow::new();
            }
            $on = $settings[$kind] ?? false;
            $row->addComponent(Button::new($on ? Button::STYLE_SUCCESS : Button::STYLE_SECONDARY, CustomId::act(self::KEY, $kind))->setLabel(Reply::clip($label, 80)));
        }
        $rows[] = $row;

        return Reply::v2([$container, ...$rows]);
    }
}
