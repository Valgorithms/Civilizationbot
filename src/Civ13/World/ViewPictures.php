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

namespace Civ13\World;

use Civ13\Async\FileReader;
use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Promise\PromiseInterface;
use React\Socket\Connector;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * A picture of the 15x15 tiles around a character, for the Discord view card.
 *
 * The world sends the view (`discord_view`, in parts) and decides who may see
 * whom: players only their own characters, staff anyone's. The launcher on the
 * host draws it: it announces a loopback picture service in
 * `<root>/launcher-render.json` (port and token), and this posts the view there
 * and gets a PNG back. Lands are asked Gaia first; a land where the character
 * isn't living passes to the next. One view is fetched at a time, because the
 * world keeps one view per bot while its parts are read.
 */
final class ViewPictures
{
    public const ANNOUNCE_FILE = 'launcher-render.json';
    /** The world sends at most 4,000,000 characters in parts of 24,000. */
    public const MAX_PARTS = 200;
    public const MAX_PNG_BYTES = 8 * 1024 * 1024;
    public const RENDER_SECONDS = 60.0;
    /** World errors that end the search: the account or the request is the problem, in every land. */
    public const FINAL = ['not_found', 'refused', 'invalid_args', 'unauthorized', 'forbidden', 'unconfigured', 'too_large'];

    private \Closure $root;
    private \Closure $post;
    private PromiseInterface $queue;

    /**
     * @param callable(): PromiseInterface<?string>                                                   $root The shard group's root folder.
     * @param callable(int, string, string): PromiseInterface<array{status: int, type: string, body: string}> $post Posts a view to the launcher: port, token, body.
     */
    public function __construct(private AgentBridge $bridge, callable $root, callable $post)
    {
        $this->root = \Closure::fromCallable($root);
        $this->post = \Closure::fromCallable($post);
        $this->queue = resolve(null);
    }

    public static function create(LoopInterface $loop, AgentBridge $bridge, callable $root): self
    {
        $browser = (new Browser(new Connector(['tcp' => true, 'tls' => false, 'unix' => false, 'dns' => false, 'timeout' => 5.0], $loop), $loop))
            ->withTimeout(self::RENDER_SECONDS)->withFollowRedirects(false)->withRejectErrorResponse(false)->withResponseBuffer(self::MAX_PNG_BYTES);

        return new self($bridge, $root, fn (int $port, string $token, string $body): PromiseInterface => $browser->post(
            "http://127.0.0.1:$port/render",
            ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json'],
            $body
        )->then(fn ($response) => ['status' => $response->getStatusCode(), 'type' => $response->getHeaderLine('Content-Type'), 'body' => (string) $response->getBody()]));
    }

    /**
     * The view around the asker's character (or, for staff, another player's).
     *
     * @return PromiseInterface<array{name: string, png: string}> Rejects with AgentBridgeError carrying player-safe text.
     */
    public function view(string $discordId, ?int $slot = null, ?string $ckey = null): PromiseInterface
    {
        $args = ['discord' => $discordId] + ($slot !== null ? ['slot' => $slot] : []) + ($ckey !== null ? ['ckey' => $ckey] : []);
        $run = fn () => $this->bridge->regions()
            ->then(fn (array $regions) => $this->firstLand(array_column(AiJobs::ordered($regions), 'port'), $args, null))
            ->then(fn (array $found) => $this->draw($found['name'], $found['dump']));
        $next = $this->queue->then($run, $run);
        $this->queue = $next->then(fn () => null, fn () => null);

        return $next;
    }

    /** Asks each land in turn for part 1; reads the rest from the land that answered. */
    private function firstLand(array $ports, array $args, ?\Throwable $last): PromiseInterface
    {
        $port = array_shift($ports);
        if ($port === null) {
            if ($last instanceof AgentBridgeError && $last->code_name === 'absent') {
                return reject(new AgentBridgeError('absent', isset($args['ckey'])
                    ? "That player's character isn't in a land that's awake now."
                    : "Your character isn't in a land that's awake now. Play them, or pick the slot of one who is."));
            }

            return reject($last ?? new AgentBridgeError('offline', 'No land is awake right now.'));
        }

        return $this->bridge->call($port, 'discord_view', $args)->then(
            function ($first) use ($port, $args) {
                $part = self::part($first, 1, null);
                $name = is_string($first['name'] ?? null) && $first['name'] !== '' ? $first['name'] : 'Character';

                return $this->rest($port, $args['discord'], $part, [$part['text']])->then(fn (string $dump) => ['name' => $name, 'dump' => $dump]);
            },
            fn (\Throwable $e) => $e instanceof AgentBridgeError && in_array($e->code_name, self::FINAL, true) ? reject($e) : $this->firstLand($ports, $args, $e)
        );
    }

    /** @param list<string> $texts */
    private function rest(int $port, string $discordId, array $first, array $texts): PromiseInterface
    {
        $at = count($texts) + 1;
        if ($at > $first['parts']) {
            return resolve(implode('', $texts));
        }

        return $this->bridge->call($port, 'discord_view', ['discord' => $discordId, 'part' => $at, 'view' => $first['view']])->then(function ($reply) use ($port, $discordId, $first, $texts, $at) {
            $texts[] = self::part($reply, $at, $first)['text'];

            return $this->rest($port, $discordId, $first, $texts);
        });
    }

    /**
     * One checked part of the world's answer.
     *
     * @return array{view: int, part: int, parts: int, text: string}
     */
    public static function part(mixed $reply, int $want, ?array $first): array
    {
        $view = $reply['view'] ?? null;
        $part = $reply['part'] ?? null;
        $parts = $reply['parts'] ?? null;
        $text = $reply['text'] ?? null;
        if (! is_array($reply) || ! is_int($view) || $part !== $want || ! is_int($parts) || $parts < 1 || $parts > self::MAX_PARTS || ! is_string($text) || $text === ''
            || ($first !== null && ($view !== $first['view'] || $parts !== $first['parts']))) {
            throw new AgentBridgeError('no_reply', "The land's answer was not a view.");
        }

        return ['view' => $view, 'part' => $part, 'parts' => $parts, 'text' => $text];
    }

    /** Posts the view to the launcher's picture service. */
    private function draw(string $name, string $dump): PromiseInterface
    {
        return ($this->root)()
            ->then(fn (?string $root) => $root ? FileReader::json(rtrim($root, '/\\').'/'.self::ANNOUNCE_FILE, 4096) : null)
            ->then(null, fn () => null)
            ->then(function ($announce) use ($name, $dump) {
                if (! is_array($found = self::service($announce))) {
                    throw new AgentBridgeError('no_picture', "The host's picture service isn't running, so the view can't be drawn right now.");
                }

                return ($this->post)($found['port'], $found['token'], $dump)->then(
                    fn (array $answer) => ['name' => $name, 'png' => self::png($answer)],
                    fn (\Throwable $e) => throw $e instanceof AgentBridgeError ? $e : new AgentBridgeError('no_picture', "The host's picture service didn't answer. Try again in a moment.")
                );
            });
    }

    /** @return ?array{port: int, token: string} */
    public static function service(mixed $announce): ?array
    {
        if (! is_array($announce) || ($announce['schema'] ?? null) !== 1) {
            return null;
        }
        $port = $announce['port'] ?? null;
        $token = $announce['token'] ?? null;
        if (! is_int($port) || $port < 1 || $port > 65535 || ! is_string($token) || preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $token) !== 1) {
            return null;
        }

        return ['port' => $port, 'token' => $token];
    }

    /** The PNG from the launcher's answer, or an error with text a player can read. */
    public static function png(array $answer): string
    {
        $body = (string) ($answer['body'] ?? '');
        if (($answer['status'] ?? 0) === 200 && str_starts_with((string) ($answer['type'] ?? ''), 'image/png')
            && strlen($body) > 8 && strlen($body) <= self::MAX_PNG_BYTES && str_starts_with($body, "\x89PNG\r\n\x1a\n")) {
            return $body;
        }

        throw new AgentBridgeError('no_picture', ($answer['status'] ?? 0) === 503
            ? "The host's picture service is busy or not set up. Try again in a moment."
            : "The host couldn't draw that view.");
    }
}
