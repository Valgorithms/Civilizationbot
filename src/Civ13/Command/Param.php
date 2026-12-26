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
 * One typed argument of a command. The same definition becomes a slash option,
 * a prefix-command word and a form field in the hub.
 */
final class Param
{
    public const STRING = 'string';
    public const INTEGER = 'integer';
    public const BOOLEAN = 'boolean';
    public const USER = 'user';

    /** Discord application command option types. */
    public const OPTION_TYPES = [self::STRING => 3, self::INTEGER => 4, self::BOOLEAN => 5, self::USER => 6];

    /**
     * @param array<string, string> $choices Label => value; at most 25.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $type = self::STRING,
        public readonly bool $required = true,
        public readonly array $choices = [],
        public readonly ?int $maxLength = null,
        public readonly bool $autocomplete = false,
    ) {
        if (! isset(self::OPTION_TYPES[$type])) {
            throw new \InvalidArgumentException("Unknown parameter type `$type`.");
        }
    }

    public static function string(string $name, string $description, bool $required = true, ?int $maxLength = null): self
    {
        return new self($name, $description, self::STRING, $required, [], $maxLength);
    }

    public static function integer(string $name, string $description, bool $required = true): self
    {
        return new self($name, $description, self::INTEGER, $required);
    }

    /** @param array<string, string> $choices */
    public static function choice(string $name, string $description, array $choices, bool $required = true): self
    {
        return new self($name, $description, self::STRING, $required, $choices);
    }

    public static function user(string $name, string $description, bool $required = true): self
    {
        return new self($name, $description, self::USER, $required);
    }

    public static function boolean(string $name, string $description, bool $required = false): self
    {
        return new self($name, $description, self::BOOLEAN, $required);
    }

    /**
     * Converts raw text from a prefix command or form into this parameter's type.
     *
     * @throws \InvalidArgumentException When the text does not fit the type or choices.
     */
    /** The same field with Discord autocomplete on (ignored when it has fixed choices). */
    public function withAutocomplete(): self
    {
        return new self($this->name, $this->description, $this->type, $this->required, $this->choices, $this->maxLength, true);
    }

    public function coerce(?string $raw): string|int|bool|null
    {
        $raw = $raw === null ? null : trim($raw);
        if ($raw === null || $raw === '') {
            if ($this->required) {
                throw new \InvalidArgumentException("`{$this->name}` is required.");
            }

            return null;
        }
        if ($this->maxLength !== null && mb_strlen($raw) > $this->maxLength) {
            throw new \InvalidArgumentException("`{$this->name}` is longer than {$this->maxLength} characters.");
        }
        switch ($this->type) {
            case self::INTEGER:
                if (! preg_match('/^-?\d{1,18}$/', $raw)) {
                    throw new \InvalidArgumentException("`{$this->name}` must be a whole number.");
                }

                return (int) $raw;
            case self::BOOLEAN:
                $lower = strtolower($raw);
                if (in_array($lower, ['1', 'true', 'yes', 'on', 'y'], true)) {
                    return true;
                }
                if (in_array($lower, ['0', 'false', 'no', 'off', 'n'], true)) {
                    return false;
                }

                throw new \InvalidArgumentException("`{$this->name}` must be yes or no.");
            case self::USER:
                if (! preg_match('/^(?:<@!?)?(\d{17,20})>?$/', $raw, $m)) {
                    throw new \InvalidArgumentException("`{$this->name}` must be a user mention or ID.");
                }

                return $m[1];
        }
        if ($this->choices) {
            // Exact values first: selects and slash choices send the value itself.
            foreach ($this->choices as $value) {
                if ($raw === (string) $value) {
                    return $raw;
                }
            }
            $matches = [];
            foreach ($this->choices as $label => $value) {
                if (strcasecmp($raw, (string) $value) === 0 || strcasecmp($raw, (string) $label) === 0) {
                    $matches[(string) $value] = true;
                }
            }
            if (count($matches) === 1) {
                return (string) array_key_first($matches);
            }

            throw new \InvalidArgumentException("`{$this->name}` must be one of: ".implode(', ', array_values($this->choices)).'.');
        }

        return $raw;
    }

    /** The slash command option for this parameter. */
    public function toOption(): array
    {
        $option = ['type' => self::OPTION_TYPES[$this->type], 'name' => $this->name, 'description' => $this->description, 'required' => $this->required];
        if ($this->choices) {
            $option['choices'] = array_map(fn ($label, $value) => ['name' => (string) $label, 'value' => (string) $value], array_keys($this->choices), $this->choices);
        }
        if ($this->maxLength !== null && $this->type === self::STRING) {
            $option['max_length'] = $this->maxLength;
        }
        if ($this->autocomplete && ! $this->choices && in_array($this->type, [self::STRING, self::INTEGER], true)) {
            $option['autocomplete'] = true;
        }

        return $option;
    }
}
