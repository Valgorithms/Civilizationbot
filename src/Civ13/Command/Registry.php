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

/**
 * Every {@see Action}, keyed by its path. Player commands live under `/civ`,
 * staff commands (Admin tier and up) under `/civstaff`, because Discord applies
 * permissions to a whole top-level command, never to one subcommand.
 */
final class Registry
{
    public const ROOT = 'civ';
    public const STAFF_ROOT = 'civstaff';

    /** Discord: options per level, name length, description length, characters per command. */
    public const MAX_OPTIONS = 25;
    public const MAX_DESCRIPTION = 100;
    /** Our own budget, well under Discord's 8,000 characters per command. */
    public const SCHEMA_BUDGET = 6000;

    /** @var array<string, Action> */
    private array $actions = [];
    public readonly string $playerRoot;
    public readonly string $staffRoot;
    public readonly string $customIdPrefix;

    public function __construct(string $commandRoot = self::ROOT, ?string $staffRoot = null)
    {
        if (! preg_match('/^[a-z0-9_-]{1,16}$/D', $commandRoot)) {
            throw new \InvalidArgumentException("`$commandRoot` is not a valid command root.");
        }
        $resolvedStaff = $staffRoot ?? self::defaultStaffRoot($commandRoot);
        if ($resolvedStaff === $commandRoot || ! preg_match('/^[a-z0-9_-]{1,32}$/D', $resolvedStaff)) {
            throw new \InvalidArgumentException("`$resolvedStaff` is not a valid distinct staff command root.");
        }
        $this->playerRoot = $commandRoot;
        $this->staffRoot = $resolvedStaff;
        $this->customIdPrefix = CustomId::prefixForRoot($commandRoot);
    }

    /** Default staff command root for `$commandRoot` (`civ` -> `civstaff`; custom `<root>` -> `<root>_staff`). */
    public static function defaultStaffRoot(string $commandRoot = self::ROOT): string
    {
        return $commandRoot === self::ROOT ? self::STAFF_ROOT : $commandRoot.'_staff';
    }

    /** @return array{0: string, 1: string} */
    public function roots(): array
    {
        return [$this->playerRoot, $this->staffRoot];
    }

    public function rootFor(Action $action): string
    {
        return in_array($action->tier(), [Tier::Everyone, Tier::Verified], true) ? $this->playerRoot : $this->staffRoot;
    }

    public function add(Action ...$actions): self
    {
        foreach ($actions as $action) {
            $key = self::key($action);
            if (isset($this->actions[$key])) {
                throw new \LogicException("Command `$key` is already registered.");
            }
            $this->check($action);
            $this->actions[$key] = $action;
        }

        return $this;
    }

    public function get(string $key): ?Action
    {
        return $this->actions[$key] ?? null;
    }

    /** @return array<string, Action> */
    public function all(): array
    {
        return $this->actions;
    }

    public static function key(Action $action): string
    {
        return implode('.', $action->path());
    }

    public static function root(Action $action): string
    {
        return in_array($action->tier(), [Tier::Everyone, Tier::Verified], true) ? self::ROOT : self::STAFF_ROOT;
    }

    public static function slug(string $category): string
    {
        $slug = trim(preg_replace('/[^a-z0-9]+/', '-', strtolower($category)), '-') ?: 'general';

        // A digits-only key would become an int array key and break string-typed lookups.
        return ctype_digit($slug) ? "c-$slug" : $slug;
    }

    /** @return array<string, string> Slug => category name, in first-registered order. */
    public function categories(): array
    {
        $categories = [];
        foreach ($this->actions as $action) {
            $categories[self::slug($action->category())] ??= $action->category();
        }

        return $categories;
    }

    /** @return list<Action> */
    public function inCategory(string $slug): array
    {
        return array_values(array_filter($this->actions, fn (Action $a) => self::slug($a->category()) === $slug));
    }

    /**
     * The slash command schema for one root, checked against Discord's limits.
     *
     * @throws \LengthException When a limit would be exceeded.
     */
    public function schema(string $root): array
    {
        if (! in_array($root, [$this->playerRoot, $this->staffRoot], true)) {
            throw new \InvalidArgumentException("Unknown command root `$root`.");
        }
        $options = [];
        foreach ($this->actions as $action) {
            if ($action instanceof HubOnly || $this->rootFor($action) !== $root) {
                continue;
            }
            $path = $action->path();
            $sub = ['type' => 1, 'name' => end($path), 'description' => $action->description(), 'options' => array_map(fn (Param $p) => $p->toOption(), $action->params())];
            if (count($path) === 1) {
                if (isset($options[$path[0]])) {
                    throw new \LogicException("`{$path[0]}` is both a subcommand and a group under /$root.");
                }
                $options[$path[0]] = $sub;
                continue;
            }
            $options[$path[0]] ??= ['type' => 2, 'name' => $path[0], 'description' => ucfirst($path[0]).' commands', 'options' => []];
            if ($options[$path[0]]['type'] !== 2) {
                throw new \LogicException("`{$path[0]}` is both a subcommand and a group under /$root.");
            }
            $options[$path[0]]['options'][] = $sub;
        }
        if (count($options) > self::MAX_OPTIONS) {
            throw new \LengthException("/$root has more than ".self::MAX_OPTIONS.' subcommands and groups.');
        }
        foreach ($options as $option) {
            if ($option['type'] === 2 && count($option['options']) > self::MAX_OPTIONS) {
                throw new \LengthException("/$root {$option['name']} has more than ".self::MAX_OPTIONS.' subcommands.');
            }
        }
        $schema = [
            'type' => 1,
            'name' => $root,
            'description' => $root === $this->playerRoot ? 'Civ13 commands' : 'Civ13 staff commands',
            'contexts' => [0],
            'options' => array_values($options),
        ];
        if ($root === $this->staffRoot) {
            $schema['default_member_permissions'] = (string) (1 << 40); // MODERATE_MEMBERS
        }
        if (($size = self::schemaSize($schema)) > self::SCHEMA_BUDGET) {
            throw new \LengthException("/$root is $size characters; the budget is ".self::SCHEMA_BUDGET.'.');
        }

        return $schema;
    }

    /** Characters Discord counts towards the 8,000 limit: names, descriptions, choice names and values. */
    public static function schemaSize(array $node): int
    {
        $size = 0;
        foreach (['name', 'description'] as $field) {
            $size += mb_strlen((string) ($node[$field] ?? ''));
        }
        foreach ($node['choices'] ?? [] as $choice) {
            $size += mb_strlen((string) $choice['name']) + mb_strlen((string) $choice['value']);
        }
        foreach ($node['options'] ?? [] as $option) {
            $size += self::schemaSize($option);
        }

        return $size;
    }

    private function check(Action $action): void
    {
        $path = $action->path();
        $key = implode('.', $path);
        if (count($path) < 1 || count($path) > 2) {
            throw new \LengthException("`$key` must be one or two names deep.");
        }
        foreach ($path as $name) {
            if (! preg_match('/^[a-z0-9_-]{1,32}$/', $name)) {
                throw new \InvalidArgumentException("`$name` is not a valid command name.");
            }
        }
        if (mb_strlen($action->description()) < 1 || mb_strlen($action->description()) > self::MAX_DESCRIPTION) {
            throw new \LengthException("`$key` description must be 1-".self::MAX_DESCRIPTION.' characters.');
        }
        if (mb_strlen($action->label()) < 1 || mb_strlen($action->label()) > 45) {
            throw new \LengthException("`$key` label must be 1-45 characters (modal titles).");
        }
        $params = $action->params();
        if (count($params) > 5) {
            throw new \LengthException("`$key` has more than 5 parameters, the most a form can hold.");
        }
        $optionalSeen = false;
        $names = [];
        foreach ($params as $param) {
            if (! preg_match('/^[a-z0-9_-]{1,32}$/', $param->name) || isset($names[$param->name])) {
                throw new \InvalidArgumentException("`$key` parameter `{$param->name}` is invalid or repeated.");
            }
            $names[$param->name] = true;
            if (mb_strlen($param->description) < 1 || mb_strlen($param->description) > self::MAX_DESCRIPTION) {
                throw new \LengthException("`$key` parameter `{$param->name}` needs a 1-".self::MAX_DESCRIPTION.' character description.');
            }
            if (count($param->choices) > self::MAX_OPTIONS) {
                throw new \LengthException("`$key` parameter `{$param->name}` has more than ".self::MAX_OPTIONS.' choices.');
            }
            if ($param->required && $optionalSeen) {
                throw new \LogicException("`$key` lists a required parameter after an optional one.");
            }
            $optionalSeen = $optionalSeen || ! $param->required;
        }
        CustomId::run($key, $this->customIdPrefix);
        CustomId::form($key, null, $this->customIdPrefix);
    }
}
