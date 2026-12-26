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
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\MessageBuilder;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/** Shows the game servers' live status as native Components V2 cards with cross-linked quick actions. */
final class ServerStatus extends BaseAction
{
    public const KEY = 'server.status';

    /** @var \Closure(): MessageBuilder */
    private \Closure $status;

    /** @param callable(): MessageBuilder $status Usually {@see \Civ13\Civ13::createServerstatusCard()}. */
    public function __construct(
        callable $status,
        private readonly bool $hasWorld = false,
        private readonly bool $hasFortress = false,
    ) {
        $this->status = \Closure::fromCallable($status);
    }

    public function path(): array
    {
        return ['server', 'status'];
    }

    public function category(): string
    {
        return 'Server';
    }

    public function label(): string
    {
        return 'Server status';
    }

    public function description(): string
    {
        return 'Show who is playing on each server and how to join';
    }

    public function ephemeral(): bool
    {
        return false;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $reply = Reply::fromLegacy(($this->status)());
        if ($reply->isLegacy() || $invocation->source === Invocation::SOURCE_SHARE) {
            return resolve($reply);
        }

        $components = $reply->components();
        $row = ActionRow::new()->addComponent(
            Button::new(Button::STYLE_SECONDARY, CustomId::run(self::KEY))->setLabel('Refresh')
        );
        if ($this->hasWorld) {
            $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(WorldOverview::KEY))->setLabel('World overview'));
        }
        if ($this->hasFortress) {
            $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(FortressListAction::KEY))->setLabel('Fortresses'));
        }
        if ($invocation->source !== Invocation::SOURCE_PREFIX) {
            $row->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::repost(self::KEY))->setLabel('Share'));
        }
        $components[] = $row;

        return resolve(Reply::v2($components));
    }
}
