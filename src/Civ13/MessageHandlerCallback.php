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

namespace Civ13;

use Civ13\Interfaces\MessageHandlerCallbackInterface;
use Discord\Parts\Channel\Message;
use React\Promise\PromiseInterface;

final class MessageHandlerCallback implements MessageHandlerCallbackInterface
{
    public const array PARAMETER_TYPES = [Message::class, 'string', 'array'];

    private \Closure $callback;

    /**
     * @param  \Closure|callable         $callback The callback function to be executed
     * @throws \InvalidArgumentException If the callback does not have the expected number of parameters, if any parameter does not have a type hint, or a type hint is of the wrong type.
     */
    public function __construct(\Closure|callable $callback)
    {
        $this->setCallback($callback);
    }

    /**
     * Validates that the given callback matches the expected parameter types defined in self::PARAMETER_TYPES.
     *
     * @param  callable $callback The callback to validate.
     * @throws \InvalidArgumentException
     */
    public static function validate(callable $callback, bool $fatal = false): callable|false
    {
        $reflection = is_object($callback)
            ? new \ReflectionMethod($callback, '__invoke')
            : new \ReflectionFunction($callback);
        $parameters = $reflection->getParameters();
        if (count($parameters) !== $count = count(self::PARAMETER_TYPES)) {
            if ($fatal) {
                throw new \InvalidArgumentException("The callback must take exactly $count parameters: " . implode(', ', self::PARAMETER_TYPES));
            }

            return false;
        }

        foreach ($parameters as $index => $parameter) {
            if (! $parameter->hasType()) {
                if ($fatal) {
                    throw new \InvalidArgumentException("Parameter $index must have a type hint.");
                }

                return false;
            }
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType) {
                $type = $type->getName();
            }
            if ($type !== self::PARAMETER_TYPES[$index]) {
                if ($fatal) {
                    throw new \InvalidArgumentException("Parameter $index must be of type " . self::PARAMETER_TYPES[$index] . '.');
                }

                return false;
            }
        }

        return $callback;
    }

    public function setCallback(\Closure|callable $closure): self
    {
        if (is_callable($closure)) {
            self::validate($closure, true);
            $this->callback = is_object($closure)
                ? \Closure::fromCallable([$closure, '__invoke'])
                : \Closure::fromCallable($closure);
        } else {
            $this->callback = $closure;
        }

        return $this;
    }

    public function __invoke(Message $message, string $endpoint = '', array $message_filtered = []): ?PromiseInterface
    {
        return ($this->callback)($message, $endpoint, $message_filtered);
    }
}
