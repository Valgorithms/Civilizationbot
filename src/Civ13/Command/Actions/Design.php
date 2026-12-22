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
use Civ13\World\PlayerHelp;
use Civ13\World\PlayerHelpError;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\File;
use Discord\Builders\Components\MediaGallery;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ design <request>`: a furnished room or house from plain words, as a
 * picture of each storey and the design code to build it from in game. The
 * Help worker plans it ({@see PlayerHelp::room()}). "Another layout" keeps the
 * room and moves the furniture, "Change it" adds to the request, and "Share in
 * this channel" posts the card as it is. Each version is a room and a card of its
 * own, under the one it came from. Rooms live in memory for a few hours; only the
 * person who asked can use the buttons.
 */
final class Design extends BaseAction
{
    public const KEY = 'design';
    public const ACCENT = 0xb7791f;
    public const REQUEST_CHARS = 200;
    /** The planner reads at most this much, changes included. */
    public const WORDS_CHARS = 400;
    public const KEEP_SECONDS = 21600;
    public const MAX_ROOMS = 100;
    /** A longer design code goes along as a text file. */
    public const CODE_CHARS = 2600;
    private const PURPOSES = ['living' => 'living room', 'bedroom' => 'bedroom', 'kitchen' => 'kitchen', 'workshop' => 'workshop', 'store' => 'store', 'inn' => 'tavern', 'hall' => 'meeting hall'];
    private const SIDES = ['N' => 'north', 'S' => 'south', 'E' => 'east', 'W' => 'west'];
    private const FLOORS = ['Ground floor', 'Second floor', 'Third floor', 'Fourth floor'];

    /** @var array<string, array{owner: string, words: string, seed: int, next: int, made: array, at: int}> */
    private array $rooms = [];
    private \Closure $clock;

    public function __construct(private PlayerHelp $help, ?callable $clock = null)
    {
        $this->clock = \Closure::fromCallable($clock ?? 'time');
    }

    public function path(): array
    {
        return [self::KEY];
    }

    public function category(): string
    {
        return 'General';
    }

    public function label(): string
    {
        return 'Design a room';
    }

    public function description(): string
    {
        return 'Describe a room or house and get a picture and the design code to build it';
    }

    public function params(): array
    {
        return [Param::string('request', 'Such as: a small stone smithy, bedroom upstairs, door to the east', true, self::REQUEST_CHARS)];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $this->forget();
        $id = $invocation->arg('value');
        $kept = is_string($id) ? ($this->rooms[$id] ?? null) : null;
        if ($kept !== null && $kept['owner'] !== $invocation->userId) {
            return resolve(Reply::error('Only the person who asked can change this room. Use `/civ design` to ask for your own.'));
        }
        $words = $invocation->arg('request');
        $words = is_string($words) ? trim(preg_replace('/\s+/u', ' ', $words) ?? '') : '';
        if ($words === '') {
            // A button on the card: share it, or lay it out again.
            if ($kept === null) {
                return resolve(Reply::error("That room isn't kept any more. Use `/civ design` to ask again."));
            }
            if ($invocation->source === Invocation::SOURCE_SHARE) {
                return resolve(self::card($kept['words'], $kept['made'], $id, $kept['seed'], $invocation->source));
            }

            return $this->plan($invocation, $kept['words'], $this->rooms[$id]['next']++, true, $kept['made']);
        }
        if ($kept === null && is_string($id) && $id !== '') {
            return resolve(Reply::error("That room isn't kept any more. Use `/civ design` and describe the whole room again.")->under());
        }
        if ($kept !== null) {
            $words = $kept['words'].'. Change: '.$words;
            if (mb_strlen($words) > self::WORDS_CHARS) {
                return resolve(Reply::error('That is a lot of changes. Use `/civ design` and describe the whole room again.')->under());
            }
        }

        return $this->plan($invocation, $words, 1, $kept !== null);
    }

    /**
     * @param bool       $under  Whether this comes from a room's card, which stays where it is.
     * @param null|array $before The room to lay out again: the same choices, no model.
     */
    private function plan(Invocation $invocation, string $words, int $seed, bool $under, ?array $before = null): PromiseInterface
    {
        return $this->help->room($invocation->userId, $words, $seed, $before['room'] ?? null)->then(
            function (array $made) use ($invocation, $words, $seed, $under, $before): Reply {
                $made['cannot'] = $before['cannot'] ?? $made['cannot'];
                $id = 'r'.bin2hex(random_bytes(5));
                $this->rooms[$id] = ['owner' => $invocation->userId, 'words' => $words, 'seed' => $seed, 'next' => $seed + 1, 'made' => $made, 'at' => ($this->clock)()];
                $this->forget();

                $card = self::card($words, $made, $id, $seed, $invocation->source);

                return $under ? $card->under() : $card;
            },
            function (\Throwable $e) use ($under): Reply {
                $error = Reply::error($e instanceof PlayerHelpError ? $e->getMessage() : "The planner couldn't draw that right now. Try again later.");

                return $under ? $error->under() : $error;
            }
        );
    }

    /** The room's card: the request, a picture of each storey, what was left out and the design code. Pure. */
    public static function card(string $words, array $made, string $id, int $seed, string $source): Reply
    {
        $room = $made['room'];
        $purposes = array_map(fn ($p): string => self::PURPOSES[$p] ?? (string) $p, $room['storeys']);
        $facts = ['Inside '.(int) $room['width'].' by '.(int) $room['height'].' tiles', $room['walls'] === 'stone' ? 'stone walls' : 'timber walls', 'door to the '.(self::SIDES[$room['door']] ?? 'south')];
        if ($room['wooden']) {
            $facts[] = 'wooden furniture only';
        }
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new('## '.ucfirst(implode(', ', $purposes))."\n> ".Reply::clip($words, self::WORDS_CHARS)."\n".implode(', ', $facts).'.'));
        $files = [];
        foreach ($made['pictures'] as $i => $picture) {
            $name = "$id-$seed-".($i + 1).'.png';
            $files[$name] = $picture['bytes'];
            $floor = self::FLOORS[$i] ?? 'Floor '.($i + 1);
            $container->addComponent(TextDisplay::new('**'.$floor.':** '.($purposes[$i] ?? '')))
                ->addComponent(MediaGallery::new()->addItem("attachment://$name", $floor.' of the '.($purposes[$i] ?? 'house').', seen from above'));
        }
        if ($made['cannot']) {
            $container->addComponent(TextDisplay::new('**Left out:** '.Reply::clip(implode(', ', $made['cannot']), 300)));
        }
        $container->addComponent(Separator::new());
        $how = '**To build it:** import this code on a design sheet in game, then peg the house out.';
        if (mb_strlen($made['code']) <= self::CODE_CHARS) {
            $container->addComponent(TextDisplay::new($how."\n```\n".$made['code']."\n```"));
        } else {
            $name = "$id-$seed.txt";
            $files[$name] = $made['code'];
            $container->addComponent(TextDisplay::new(str_replace('this code', 'the code in this file', $how)))->addComponent(File::new("attachment://$name"));
        }
        $components = [$container];
        if ($source !== Invocation::SOURCE_SHARE) {
            $buttons = ActionRow::new()
                ->addComponent(Button::new(Button::STYLE_PRIMARY, CustomId::act(self::KEY, $id))->setLabel('Another layout'))
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::open(self::KEY, $id))->setLabel('Change it'));
            if ($source !== Invocation::SOURCE_PREFIX) {
                $buttons->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::share(self::KEY, $id))->setLabel('Share in this channel'));
            }
            $components[] = $buttons;
        }
        $reply = Reply::v2($components);
        foreach ($files as $name => $bytes) {
            $reply = $reply->withFile($name, $bytes);
        }

        return $reply;
    }

    /** Drops rooms idle for KEEP_SECONDS, then the oldest past MAX_ROOMS. */
    private function forget(): void
    {
        $now = ($this->clock)();
        $this->rooms = array_filter($this->rooms, fn (array $room): bool => $now - $room['at'] < self::KEEP_SECONDS);
        while (count($this->rooms) > self::MAX_ROOMS) {
            array_shift($this->rooms);
        }
    }
}
