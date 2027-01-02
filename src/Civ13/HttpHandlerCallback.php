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

use Civ13\Interfaces\HttpHandlerCallbackInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response as HttpResponse;
use React\Promise\PromiseInterface;

use function React\Async\await;

final class HttpHandlerCallback implements HttpHandlerCallbackInterface
{
    public const array PARAMETER_TYPES = [ServerRequestInterface::class, 'string', 'bool'];

    private \Closure $callback;

    /**
     * @param  callable                  $callback The callback function to be executed.
     * @throws \InvalidArgumentException If the callback does not have the expected number of parameters or if any parameter does not have a type hint or is of the wrong type.
     */
    public function __construct(callable $callback)
    {
        $reflection = new \ReflectionFunction($callback);
        $parameters = $reflection->getParameters();
        if (count($parameters) !== $count = count(self::PARAMETER_TYPES)) {
            throw new \InvalidArgumentException("The callback must take exactly $count parameters: ".implode(', ', self::PARAMETER_TYPES));
        }

        foreach ($parameters as $index => $parameter) {
            if (! $parameter->hasType()) {
                throw new \InvalidArgumentException("Parameter $index must have a type hint.");
            }
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType) {
                $type = $type->getName();
            }
            if ($type !== self::PARAMETER_TYPES[$index]) {
                throw new \InvalidArgumentException("Parameter $index must be of type ".self::PARAMETER_TYPES[$index].'.');
            }
        }

        $this->callback = $callback instanceof \Closure ? $callback : \Closure::fromCallable($callback);
    }

    /**
     * Invokes the HTTP handler, preserving async PromiseInterface return values when present.
     *
     * @return ResponseInterface|PromiseInterface<ResponseInterface>
     */
    public function invokeAsync(ServerRequestInterface $request, string $endpoint = '', bool $whitelisted = false): ResponseInterface|PromiseInterface
    {
        return ($this->callback)($request, $endpoint, $whitelisted);
    }

    /**
     * Invokes the HTTP handler synchronously (or suspends the active Fiber for async callbacks).
     *
     * @param  ServerRequestInterface $request     The server request.
     * @param  string                 $endpoint    The endpoint string.
     * @param  bool                   $whitelisted Indicates if the request is whitelisted.
     * @return HttpResponse           The HTTP response.
     */
    public function __invoke(ServerRequestInterface $request, string $endpoint = '', bool $whitelisted = false): HttpResponse
    {
        $result = $this->invokeAsync($request, $endpoint, $whitelisted);
        if ($result instanceof PromiseInterface) {
            if (\Fiber::getCurrent() === null) {
                throw new \LogicException('Async HTTP callback invoked outside an async Fiber; call invokeAsync() instead.');
            }
            $result = await($result);
        }

        if ($result instanceof HttpResponse) {
            return $result;
        }
        if ($result instanceof ResponseInterface) {
            return new HttpResponse(
                $result->getStatusCode(),
                $result->getHeaders(),
                (string) $result->getBody(),
                $result->getProtocolVersion(),
                $result->getReasonPhrase(),
            );
        }

        throw new \UnexpectedValueException('HTTP callback must return a ResponseInterface or PromiseInterface<ResponseInterface>.');
    }
}
