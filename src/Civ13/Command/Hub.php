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

namespace Civ13\Command;

use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Checkbox;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Label;
use Discord\Builders\Components\RadioGroup;
use Discord\Builders\Components\RadioGroupOption;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\SelectMenuOption;
use Discord\Builders\Components\SelectMenu;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\TextInput;
use Discord\Builders\Components\UserSelect;
use Discord\Parts\User\Member;

/**
 * Renders the Components V2 hub: a category picker, one page of commands per
 * category with a Run button each, forms for commands that take arguments, and
 * navigation under every result. Only commands the viewer may run are shown.
 */
final class Hub
{
    public const PER_PAGE = 6;
    public const ACCENT = 0x8b5a2b;

    public function __construct(
        private readonly Registry $registry,
        private readonly Gate $gate,
    ) {
    }

    /** @return array<string, string> Slug => name of categories with at least one visible command. */
    public function visibleCategories(?Member $member): array
    {
        return array_filter(
            $this->registry->categories(),
            fn (string $slug) => (bool) $this->visible($slug, $member),
            ARRAY_FILTER_USE_KEY
        );
    }

    /** @return list<Action> */
    public function visible(string $slug, ?Member $member): array
    {
        return array_values(array_filter($this->registry->inCategory($slug), fn (Action $a) => $this->gate->allows($a, $member)));
    }

    /** Quick-launch actions shown on the home dashboard when registered and permitted for the viewer. */
    private const QUICK_LAUNCH = [
        'server.status' => 'Server status',
        'verify' => 'Verify account',
        'world.overview' => 'World overview',
        'character.view' => 'My character',
        'panel' => 'Staff panel',
        'ask' => 'Ask for help',
    ];

    public function home(?Member $member): Reply
    {
        $categories = $this->visibleCategories($member);
        $lines = [];
        foreach ($categories as $slug => $name) {
            $count = count($this->visible($slug, $member));
            $lines[] = "**$name** · $count command".($count === 1 ? '' : 's');
        }
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## Civ13 commands\nUse a shortcut below or pick a category. Everything here also works as `/civ` (or `/civstaff` for staff) and with `!`."))
            ->addComponent(Separator::new())
            ->addComponent(TextDisplay::new($lines ? implode(PHP_EOL, $lines) : 'No commands are available to you here.'));

        $shortcuts = [];
        foreach (self::QUICK_LAUNCH as $key => $label) {
            $action = $this->registry->get($key);
            if ($action !== null && $this->gate->allows($action, $member)) {
                $shortcuts[] = Button::new($key === 'panel' ? Button::STYLE_PRIMARY : Button::STYLE_SECONDARY, CustomId::run($key))
                    ->setLabel($label);
                if (count($shortcuts) >= 5) {
                    break;
                }
            }
        }
        if ($shortcuts !== []) {
            $row = ActionRow::new();
            foreach ($shortcuts as $button) {
                $row->addComponent($button);
            }
            $container->addComponent($row);
        }

        if ($categories) {
            $container->addComponent(ActionRow::new()->addComponent($this->categorySelect($categories, null)));
        }

        return Reply::v2([$container]);
    }

    public function category(string $slug, int $page, ?Member $member): Reply
    {
        $categories = $this->visibleCategories($member);
        if (! isset($categories[$slug])) {
            return $this->home($member);
        }
        $actions = $this->visible($slug, $member);
        $pages = max(1, (int) ceil(count($actions) / self::PER_PAGE));
        $page = min(max(0, $page), $pages - 1);
        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## {$categories[$slug]}".($pages > 1 ? ' · page '.($page + 1)." of $pages" : '')))
            ->addComponent(ActionRow::new()->addComponent($this->categorySelect($categories, $slug)))
            ->addComponent(Separator::new());
        foreach (array_slice($actions, $page * self::PER_PAGE, self::PER_PAGE) as $action) {
            $usage = $action instanceof HubOnly ? $action->usage() : '/'.Registry::root($action).' '.implode(' ', $action->path());
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new("**{$action->label()}**\n{$action->description()}\n-# `$usage`"))
                    ->setAccessory(
                        Button::new($action->params() ? Button::STYLE_SECONDARY : Button::STYLE_PRIMARY, CustomId::run(Registry::key($action)))
                            ->setLabel($action->params() ? 'Fill in' : 'Run')
                    )
            );
        }
        $nav = ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::home())->setLabel('Menu'));
        if ($pages > 1) {
            $nav->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::category($slug, $page - 1))->setLabel('Previous')->setDisabled($page === 0));
            $nav->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::category($slug, $page + 1))->setLabel('Next')->setDisabled($page >= $pages - 1));
        }

        return Reply::v2([$container, $nav]);
    }

    /** Navigation shown under a command's result. @return list<object> */
    public function resultNavigation(Action $action): array
    {
        return [ActionRow::new()
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::category(Registry::slug($action->category())))->setLabel('Back to '.Reply::clip($action->category(), 60)))
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::home())->setLabel('Menu'))];
    }

    /** The form fields for a command's parameters. @return list<Label> */
    public function form(Action $action): array
    {
        $fields = [];
        foreach ($action->params() as $param) {
            if ($param->choices) {
                $useRadio = $param->required
                    && count($param->choices) >= 2
                    && count($param->choices) <= 5
                    && self::choicesFitGroupOption($param->choices);
                if ($useRadio) {
                    $input = RadioGroup::new($param->name)->setRequired(true);
                    foreach ($param->choices as $label => $value) {
                        $input->addOption(new RadioGroupOption((string) $value, (string) $label));
                    }
                } else {
                    $input = $param->required ? StringSelect::new($param->name) : OptionalSelect::new($param->name);
                    foreach ($param->choices as $label => $value) {
                        $input->addOption(SelectMenuOption::new((string) $label, (string) $value));
                    }
                }
            } elseif ($param->type === Param::BOOLEAN) {
                $input = Checkbox::new($param->name);
            } elseif ($param->type === Param::USER) {
                $input = UserSelect::new($param->name);
            } else {
                $input = TextInput::new(null, ($param->maxLength ?? 0) > 200 ? TextInput::STYLE_PARAGRAPH : TextInput::STYLE_SHORT, $param->name)
                    ->setRequired($param->required);
                if ($param->maxLength !== null) {
                    $input->setMaxLength($param->maxLength);
                }
            }
            if ($input instanceof SelectMenu) {
                // The library refuses a required select with no minimum; optional ones may stay empty (OptionalSelect).
                $param->required ? $input->setRequired(true)->setMinValues(1)->setMaxValues(1) : $input->setMinValues(0)->setMaxValues(1);
            }
            $fields[] = Label::new(Reply::clip(ucfirst(str_replace('_', ' ', $param->name)), 45), $input, Reply::clip($param->description, 100));
        }

        return $fields;
    }

    /** @param array<string|int, string> $choices */
    private static function choicesFitGroupOption(array $choices): bool
    {
        foreach ($choices as $label => $value) {
            $l = mb_strlen((string) $label);
            $v = mb_strlen((string) $value);
            if ($l < 1 || $l > 100 || $v < 1 || $v > 100) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, string> $categories */
    private function categorySelect(array $categories, ?string $current): StringSelect
    {
        $select = StringSelect::new(CustomId::select())->setPlaceholder('Choose a category');
        foreach (array_slice($categories, 0, Registry::MAX_OPTIONS, true) as $slug => $name) {
            $option = SelectMenuOption::new($name, $slug);
            if ($slug === $current) {
                $option->setDefault(true);
            }
            $select->addOption($option);
        }

        return $select;
    }
}
