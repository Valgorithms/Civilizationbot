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

use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Debug lines for application command registration, so the log shows which
 * slash commands and context menus were sent to Discord, which were kept as
 * they were, and which Discord refused. Lines are `debug` (set the bot's log
 * level to debug from the launcher's Civilizationbot tab); a refusal is a
 * `warning`. The promise's outcome is passed through unchanged.
 */
final class RegistrationLog
{
    private const TYPES = [1 => 'slash command', 2 => 'user menu', 3 => 'message menu'];

    /**
     * Logs a save, then sends it, then logs Discord's answer.
     *
     * @param string                                                  $scope   `global` or `guild`
     * @param array{name?: string, type?: int|string, id?: string|null} $command the schema or command being saved
     * @param callable(): PromiseInterface                            $save    sends the save; called exactly once
     */
    public static function track(?LoggerInterface $logger, string $scope, array $command, callable $save): PromiseInterface
    {
        if ($logger === null) {
            return self::send($save);
        }
        $label = self::label($scope, $command);
        $verb = empty($command['id']) ? 'creating' : 'updating';
        $logger->debug("[COMMAND] $verb $label");

        return self::send($save)->then(
            function ($saved) use ($logger, $label, $verb) {
                $id = is_object($saved) ? ($saved->id ?? null) : null;
                $logger->debug('[COMMAND REGISTERED] '.$label.($verb === 'creating' ? ' (new)' : ' (updated)').($id ? " id $id" : ''));

                return $saved;
            },
            function (\Throwable $e) use ($logger, $label) {
                $logger->warning("[COMMAND NOT REGISTERED] $label: {$e->getMessage()}");

                throw $e;
            }
        );
    }

    /** The save's promise; a save that throws becomes a rejection. */
    private static function send(callable $save): PromiseInterface
    {
        try {
            $result = $save();
        } catch (\Throwable $e) {
            return reject($e);
        }

        return $result instanceof PromiseInterface ? $result : resolve($result);
    }

    /** Logs a command left as it is because Discord already has it. */
    public static function unchanged(?LoggerInterface $logger, string $scope, array $command, string $why = 'already registered'): void
    {
        $logger?->debug('[COMMAND UNCHANGED] '.self::label($scope, $command).", $why");
    }

    /** `global slash command /civ`, `guild user menu "Ckey Info"`. */
    public static function label(string $scope, array $command): string
    {
        $type = (int) ($command['type'] ?? 1);
        $name = (string) ($command['name'] ?? '?');

        return $scope.' '.(self::TYPES[$type] ?? "type $type command").' '.($type === 1 ? "/$name" : "\"$name\"");
    }
}
