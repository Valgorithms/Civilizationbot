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
 * `/civ design <request> [designer]`: anything a design sheet can draw, from
 * plain words: a house, a vehicle, a ship, a train, a contraption. The card has
 * the pictures and the design code to build it from in game. The Help worker
 * makes it ({@see PlayerHelp::design()}). "Another design" keeps the wishes and
 * shows the next one, "Change it" adds to the request, and "Share in this
 * channel" posts the card as it is. Each version is a design and a card of its
 * own, under the one it came from. Designs live in memory for a few hours; only
 * the person who asked can use the buttons.
 */
final class Design extends BaseAction
{
    public const KEY = 'design';
    public const ACCENT = 0xb7791f;
    public const REQUEST_CHARS = 200;
    /** The designer reads at most this much, changes included. */
    public const WORDS_CHARS = 400;
    public const KEEP_SECONDS = 21600;
    public const MAX_DESIGNS = 100;
    /** A longer design code goes along as a text file. */
    public const CODE_CHARS = 1800;
    /** What to choose from => the worker's name for that designer. */
    public const DESIGNERS = [
        'House or room' => 'house', 'Car, truck or bus' => 'car', 'Tank or armoured car' => 'tank', 'Plane' => 'plane', 'Airship' => 'airship', 'Ship or boat' => 'ship',
        'Submarine' => 'submarine', 'Train' => 'train', 'Railway' => 'railway', 'Rocket' => 'rocket', 'Spacecraft' => 'spacecraft', 'Space station' => 'station',
        'Underwater base' => 'underwater base', 'Aqueduct or sewer' => 'waterworks', 'Harbor' => 'harbor', 'Contraption' => 'contraption',
    ];

    /** @var array<string, array{owner: string, words: string, designer: ?string, seed: int, next: int, made: array, at: int}> */
    private array $designs = [];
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
        return 'Design something';
    }

    public function description(): string
    {
        return 'Describe a building or vehicle and get a picture and the design code to build it';
    }

    public function params(): array
    {
        return [
            Param::string('request', 'Such as: a stone smithy with a bedroom upstairs, or a diesel truck for 100 crates', true, self::REQUEST_CHARS),
            Param::choice('designer', 'What to draw it with. Leave it out and your words decide', self::DESIGNERS, false),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $this->forget();
        $id = $invocation->arg('value');
        $kept = is_string($id) ? ($this->designs[$id] ?? null) : null;
        if ($kept !== null && $kept['owner'] !== $invocation->userId) {
            return resolve(Reply::error('Only the person who asked can change this design. Use `/civ design` to ask for your own.'));
        }
        $words = $invocation->arg('request');
        $words = is_string($words) ? trim(preg_replace('/\s+/u', ' ', $words) ?? '') : '';
        if ($words === '') {
            // A button on the card: share it, or show another.
            if ($kept === null) {
                return resolve(Reply::error("That design isn't kept any more. Use `/civ design` to ask again."));
            }
            if ($invocation->source === Invocation::SOURCE_SHARE) {
                return resolve(self::card($kept['words'], $kept['made'], $id, $kept['seed'], $invocation->source));
            }

            return $this->plan($invocation, $kept['words'], $kept['designer'], $this->designs[$id]['next']++, true, $kept['made']['picked']);
        }
        $designer = $invocation->arg('designer');
        $designer = is_string($designer) && $designer !== '' ? $designer : ($kept['designer'] ?? null);
        if ($kept === null && is_string($id) && $id !== '') {
            return resolve(Reply::error("That design isn't kept any more. Use `/civ design` and describe the whole thing again.")->under());
        }
        if ($kept !== null) {
            $words = $kept['words'].'. Change: '.$words;
            if (mb_strlen($words) > self::WORDS_CHARS) {
                return resolve(Reply::error('That is a lot of changes. Use `/civ design` and describe the whole thing again.')->under());
            }
        }

        return $this->plan($invocation, $words, $designer, 1, $kept !== null);
    }

    /**
     * @param bool       $under  Whether this comes from a design's card, which stays where it is.
     * @param null|array $picked The wishes of the design to show another of: no model.
     */
    private function plan(Invocation $invocation, string $words, ?string $designer, int $seed, bool $under, ?array $picked = null): PromiseInterface
    {
        $prefix = CustomId::activePrefix();

        return $this->help->design($invocation->userId, $words, $seed, $designer, $picked)->then(
            function (array $made) use ($invocation, $words, $designer, $seed, $under, $prefix): Reply {
                $id = 'd'.bin2hex(random_bytes(5));
                $this->designs[$id] = ['owner' => $invocation->userId, 'words' => $words, 'designer' => $designer, 'seed' => $seed, 'next' => $seed + 1, 'made' => $made, 'at' => ($this->clock)()];
                $this->forget();

                $card = CustomId::withPrefix($prefix, static fn () => self::card($words, $made, $id, $seed, $invocation->source));

                return $under ? $card->under() : $card;
            },
            function (\Throwable $e) use ($under): Reply {
                $error = Reply::error($e instanceof PlayerHelpError ? $e->getMessage() : "The designer couldn't draw that right now. Try again later.");

                return $under ? $error->under() : $error;
            }
        );
    }

    /** The design's card: the request, the facts, its pictures, its parts, what was left out and the code. Pure. */
    public static function card(string $words, array $made, string $id, int $seed, string $source): Reply
    {
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new('## '.Reply::clip($made['title'], 100)."\n> ".Reply::clip($words, self::WORDS_CHARS)."\n".Reply::clip(implode("\n", $made['facts']), 500)));
        $files = [];
        foreach ($made['pictures'] as $i => $picture) {
            $name = "$id-$seed-".($i + 1).'.png';
            $files[$name] = $picture['bytes'];
            if ($picture['caption'] !== '') {
                $container->addComponent(TextDisplay::new('**'.Reply::clip($picture['caption'], 60).'**'));
            }
            $container->addComponent(MediaGallery::new()->addItem("attachment://$name", Reply::clip(($picture['caption'] !== '' ? $picture['caption'] : $made['title']).', as drawn on the design sheet', 200)));
        }
        if ($made['parts'] !== '') {
            $container->addComponent(TextDisplay::new('**Parts:** '.Reply::clip($made['parts'], 400)));
        }
        if ($made['left']) {
            $container->addComponent(TextDisplay::new('**Left out:** '.Reply::clip(implode('; ', $made['left']), 300)));
        }
        $container->addComponent(Separator::new());
        $how = '**To build it:** import this code on a design sheet in game.'.($made['built'] !== '' ? ' '.Reply::clip($made['built'], 100) : '');
        if (mb_strlen($made['code']) <= self::CODE_CHARS) {
            $container->addComponent(TextDisplay::new($how."\n```\n".$made['code']."\n```"));
        } else {
            $name = "$id-$seed.txt";
            $files[$name] = $made['code'];
            $container->addComponent(TextDisplay::new(str_replace('this code', 'the code in this file', $how)))->addComponent(File::new($name));
        }
        $components = [$container];
        if ($source !== Invocation::SOURCE_SHARE) {
            $buttons = ActionRow::new();
            if ($made['more']) {
                $buttons->addComponent(Button::new(Button::STYLE_PRIMARY, CustomId::act(self::KEY, $id))->setLabel($made['designer'] === 'house' ? 'Another layout' : 'Another design'));
            }
            $buttons->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::open(self::KEY, $id))->setLabel('Change it'));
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

    /** Drops designs idle for KEEP_SECONDS, then the oldest past MAX_DESIGNS. */
    private function forget(): void
    {
        $now = ($this->clock)();
        $this->designs = array_filter($this->designs, fn (array $design): bool => $now - $design['at'] < self::KEEP_SECONDS);
        while (count($this->designs) > self::MAX_DESIGNS) {
            array_shift($this->designs);
        }
    }
}
