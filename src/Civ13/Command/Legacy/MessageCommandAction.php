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

namespace Civ13\Command\Legacy;

use Civ13\Command\BaseAction;
use Civ13\Command\HubOnly;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * One older `!` command made runnable from the menu. The command itself is
 * unchanged and keeps working as a message; here it is called with a
 * {@see HubMessage} and whatever it replies is shown in the menu.
 */
final class MessageCommandAction extends BaseAction implements HubOnly
{
    /** Reactions the old commands use to say "done" or "failed". */
    private const OK = ['👍', '✅', '☑️', '✔️'];
    private const FAILED = ['🔥', '❌', '👎', '⚠️'];

    private \Closure $callback;
    private \Closure $messages;
    /** @var ?array{0: string, 1: string, 2: ?array{0: string, 1: bool}} What {@see Catalog} says about it. */
    private ?array $entry;

    /**
     * @param callable(\Discord\Parts\Channel\Message, string, array): mixed $callback The registered message command.
     * @param list<string>                                                $ranks    Its rank list, as the message handler checks it.
     * @param callable(Invocation, string): HubMessage                     $messages Builds the stand-in message for a click.
     * @param array<string, string>                                        $servers  Game server key => name, to name per-server commands.
     */
    public function __construct(
        private readonly string $endpoint,
        callable $callback,
        private readonly array $ranks,
        private readonly string $about,
        private readonly string $prefix,
        callable $messages,
        array $servers = [],
    ) {
        $this->callback = \Closure::fromCallable($callback);
        $this->messages = \Closure::fromCallable($messages);
        $this->entry = Catalog::describe($endpoint, $servers);
    }

    /** The path segment for an endpoint: Discord-safe, at most 32 characters. */
    public static function slug(string $endpoint): string
    {
        return substr(trim(preg_replace('/[^a-z0-9_-]+/', '-', strtolower($endpoint)), '-'), 0, 32) ?: 'command';
    }

    public function path(): array
    {
        return ['legacy', self::slug($this->endpoint)];
    }

    public function category(): string
    {
        return match (true) {
            ! $this->ranks => 'More commands',
            in_array('Verified', $this->ranks, true) => 'Player commands',
            in_array('Admin', $this->ranks, true) => 'Staff commands',
            in_array('Ambassador', $this->ranks, true) => 'Ambassador commands',
            default => 'Technical commands',
        };
    }

    public function label(): string
    {
        return Reply::clip($this->entry[0] ?? Catalog::humanize($this->endpoint), 45);
    }

    public function description(): string
    {
        $about = $this->entry[1] ?? trim(preg_replace('/\s+/', ' ', strip_tags($this->about)));

        return Reply::clip($about !== '' ? $about : 'Older command; type it as `'.$this->usage().'`.', Registry::MAX_DESCRIPTION);
    }

    public function params(): array
    {
        if ($this->entry === null) {
            return [Param::string('text', 'Anything you would type after the command; leave empty if none', false, 1000)];
        }
        if ($this->entry[2] === null) {
            return [];
        }
        [$hint, $required] = $this->entry[2];

        return [Param::string('text', $hint, $required, 1000)];
    }

    public function usage(): string
    {
        return Catalog::typed($this->prefix, $this->endpoint);
    }

    public function ranks(): array
    {
        return $this->ranks;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $text = trim((string) ($invocation->arg('text') ?? ''));
        $content = $this->endpoint.($text !== '' ? " $text" : '');
        $message = ($this->messages)($invocation, $this->prefix.$content);
        $filtered = ['message_content' => $content, 'message_content_lower' => strtolower($content), 'called' => true];

        return resolve(($this->callback)($message, $this->endpoint, $filtered))
            ->then(fn () => self::summarize($message));
    }

    /** What the command said, as a menu reply. */
    public static function summarize(HubMessage $message): Reply
    {
        if ($message->replies) {
            return Reply::fromLegacy(end($message->replies));
        }
        foreach (array_reverse($message->reactions) as $reaction) {
            if (in_array($reaction, self::FAILED, true)) {
                return Reply::error('That command reported a problem ('.$reaction.').');
            }
            if (in_array($reaction, self::OK, true)) {
                return Reply::text('Done.');
            }
        }

        return Reply::text($message->reactions ? 'Done ('.implode(' ', $message->reactions).').' : 'Done.');
    }
}
