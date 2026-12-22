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
use React\EventLoop\TimerInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Ask for Help from Discord. Civ13's shared Player Help worker (one per shard
 * group, started by the host service) serves a spool for the bot at
 * `<group root>/player-help/discord` (Civ13 docs/player-help.md, "Asking from
 * Discord"). The worker's own config says where the model is hosted, so the
 * bot needs no model settings: it uses whichever local group with
 * `player_help` has a live worker, on civ13.com or on Val's PC alike.
 *
 * The bot writes the files the game writes (`N.request.json`, then `N.ready`)
 * and reads `N.response.json`. The account is a salted hash of the Discord
 * ID; questions are never logged.
 */
final class PlayerHelp
{
    public const SPOOL = 'player-help/discord';
    public const SLOTS = 8;
    public const QUESTION_BYTES = 500;
    /** The worker rewrites health.json every second while it answers. */
    public const FRESH_SECONDS = 15;
    public const DEFAULT_TIMEOUT = 120;
    public const MAX_TIMEOUT = 600;
    /** The worker's conversation limits (Civ13 HISTORY_PAIRS, HISTORY_BYTES, 3,000-byte answers). */
    public const HISTORY_PAIRS = 3;
    public const HISTORY_BYTES = 4096;
    public const HISTORY_ANSWER_BYTES = 3000;
    /** Longest answer kept; the card splits it over several messages. */
    public const ANSWER_CHARS = 8000;

    /** @var array<int, true> */
    private array $busy = [];
    /** @var array<string, true> Discord IDs with a question out. */
    private array $asking = [];
    /** The worker refuses request files over 16 KiB. */
    public const REQUEST_BYTES = 16000;

    /** The largest picture of a room the worker writes. */
    public const PICTURE_BYTES = 1048576;

    private \Closure $groupFiles;
    private ?\Closure $context = null;
    /** @var list<array{command: string, description: string}> */
    private array $commands = [];
    private \Closure $clock;
    private string $salt;

    /**
     * @param callable(): list<string> $groupFiles Shard group files (Civ13 scripts/shard-group) on this host.
     * @param null|string              $spool      A fixed spool folder instead of finding one.
     */
    public function __construct(
        private LoopInterface $loop,
        callable $groupFiles,
        private ?string $spool = null,
        private float $poll = 0.5,
        ?callable $clock = null,
        ?string $salt = null,
    ) {
        $this->groupFiles = \Closure::fromCallable($groupFiles);
        $this->clock = \Closure::fromCallable($clock ?? 'time');
        // A new salt per bot run, like the game's per-server salt.
        $this->salt = $salt ?? bin2hex(random_bytes(16));
    }

    /**
     * What the bot knows live, sent with every question as `discord_context`
     * (Civ13 docs/player-help.md, "Asking from Discord"): the launcher's host
     * status (regions with state and players) and the bot's servers.
     *
     * @param callable(): PromiseInterface<array{status_age_seconds?: int, servers?: list<array>, regions?: list<array>}> $context
     */
    public function useContext(callable $context): void
    {
        $this->context = \Closure::fromCallable($context);
    }

    /**
     * The public commands Help may suggest, `/civ ...` with a description.
     *
     * @param list<array{command: string, description: string}> $commands
     */
    public function useCommands(array $commands): void
    {
        $this->commands = array_slice(array_values($commands), 0, 40);
    }

    /**
     * The `discord_context` for a question, kept under the request size limit
     * (commands go first, then regions from the end). Never rejects.
     *
     * @return PromiseInterface<array>
     */
    public function context(): PromiseInterface
    {
        try {
            $live = $this->context ? ($this->context)() : resolve([]);
        } catch (\Throwable) {
            $live = resolve([]);
        }

        return resolve($live)->then(fn ($live) => is_array($live) ? $live : [], fn () => [])->then(function (array $live) {
            $context = ['version' => 1] + array_intersect_key($live, ['status_age_seconds' => 1, 'servers' => 1, 'regions' => 1]);
            if ($this->commands) {
                $context['commands'] = $this->commands;
            }
            while (strlen(json_encode($context)) > self::REQUEST_BYTES - 3000) {
                if (! empty($context['commands'])) {
                    array_pop($context['commands']);
                } elseif (! empty($context['regions'])) {
                    array_pop($context['regions']);
                } elseif (! empty($context['servers'])) {
                    array_pop($context['servers']);
                } else {
                    break;
                }
            }

            return $context;
        });
    }

    /**
     * The spool of the first group whose Help worker is answering, or null.
     * With `$rooms`, only a worker that can plan rooms counts.
     *
     * @return PromiseInterface<?array{path: string, timeout: int}>
     */
    public function find(bool $rooms = false): PromiseInterface
    {
        $candidates = $this->spool !== null && $this->spool !== '' ? [resolve(rtrim($this->spool, '/\\'))] : [];
        foreach (array_values(array_unique(array_filter(($this->groupFiles)(), 'is_string'))) as $file) {
            if ($file !== '') {
                $candidates[] = FileReader::json($file, 1048576)->then(
                    fn ($group) => is_array($group) && ! empty($group['player_help']) && is_string($group['root'] ?? null) && $group['root'] !== ''
                        ? rtrim($group['root'], '/\\').'/'.self::SPOOL : null
                );
            }
        }
        $next = function (int $i) use (&$next, $candidates, $rooms): PromiseInterface {
            if (! isset($candidates[$i])) {
                return resolve(null);
            }

            return $candidates[$i]->then(fn (?string $path) => $path === null ? $next($i + 1) : $this->health($path, $rooms)->then(fn (?array $found) => $found ?? $next($i + 1)));
        };

        return $next(0);
    }

    /** @return PromiseInterface<?array{path: string, timeout: int}> */
    private function health(string $path, bool $rooms = false): PromiseInterface
    {
        $file = $path.'/health.json';

        return FileReader::json($file, 4096)->then(function ($health) use ($path, $file, $rooms) {
            clearstatcache(true, $file);
            $age = ($this->clock)() - (int) @filemtime($file);
            if (! is_array($health) || ($health['enabled'] ?? null) !== true || $age > self::FRESH_SECONDS || ($rooms && ($health['room_planner'] ?? null) !== 1)) {
                return null;
            }
            $timeout = $health['request_timeout_seconds'] ?? null;

            return ['path' => $path, 'timeout' => is_int($timeout) && $timeout >= 1 ? min(self::MAX_TIMEOUT, $timeout) : self::DEFAULT_TIMEOUT];
        });
    }

    /**
     * Asks one question for a Discord user, after the earlier `$turns` of the
     * same conversation (oldest first). Resolves to the answer (Discord
     * Markdown, at most 8,000 characters); rejects with a {@see PlayerHelpError}
     * whose message can be shown to the user.
     *
     * @param  list<array{question: string, answer: string}> $turns
     * @return PromiseInterface<string>
     */
    public function ask(string $discordId, string $question, array $turns = [], bool $staff = false): PromiseInterface
    {
        $question = trim($question);
        if ($question === '' || strlen($question) > self::QUESTION_BYTES || ! mb_check_encoding($question, 'UTF-8')) {
            return reject(new PlayerHelpError('Ask a question of 1 to 500 characters.'));
        }
        if (isset($this->asking[$discordId])) {
            return reject(new PlayerHelpError('Help is still answering your last question.'));
        }
        $this->asking[$discordId] = true;

        return $this->find()->then(function (?array $spool) use ($discordId, $question, $turns, $staff) {
            if ($spool === null) {
                throw new PlayerHelpError('Ask for Help is not running right now. Try again later.');
            }

            return $this->context()->then(fn (array $context) => $this->send($spool['path'], $spool['timeout'], $discordId, $question, self::history($turns), $context, $staff));
        })->finally(function () use ($discordId) {
            unset($this->asking[$discordId]);
        });
    }

    /**
     * A room for a Discord user, from their words or (`$picked`, no model) as already chosen; another `$seed` is
     * another layout. Resolves to the worker's room with each picture's PNG `bytes`; rejects with a
     * {@see PlayerHelpError} whose message can be shown to the user.
     *
     * @param  null|array{storeys: list<string>, width: int, height: int, door: string, walls: string, wooden: bool} $picked
     * @return PromiseInterface<array{room: array, cannot: list<string>, code: string, pictures: list<array{storey: int, purpose: string, bytes: string}>}>
     */
    public function room(string $discordId, string $words, int $seed, ?array $picked = null): PromiseInterface
    {
        if (isset($this->asking[$discordId])) {
            return reject(new PlayerHelpError('Your last request is still being worked on.'));
        }
        $this->asking[$discordId] = true;

        return $this->find(true)->then(function (?array $spool) use ($discordId, $words, $seed, $picked) {
            if ($spool === null) {
                throw new PlayerHelpError('The room planner is not running right now. Try again later.');
            }
            $plan = ['seed' => (string) $seed] + ($picked === null ? [] : ['room' => $picked]);

            return $this->send($spool['path'], $spool['timeout'], $discordId, $words, more: ['room_plan' => $plan], read: fn (array $response, int $slot) => self::plannedRoom($response, $spool['path'], $slot));
        })->finally(function () use ($discordId) {
            unset($this->asking[$discordId]);
        });
    }

    /** The room in a worker response with its pictures read, or a user-facing error. */
    private static function plannedRoom(array $response, string $path, int $slot): array
    {
        if (($response['status'] ?? null) !== 'ok') {
            self::answer($response); // throws the refusal in words
        }
        $room = $response['room'] ?? null;
        if (is_array($room) && ($room['ok'] ?? null) === false) {
            throw new PlayerHelpError(match ($room['reason'] ?? null) {
                'not-a-building' => 'That doesn\'t read like a room or a building. Try something like "a small stone smithy with a bedroom upstairs".',
                'no-room' => 'No layout of that size passes the building rules. Try a bigger one, or fewer storeys.',
                default => "The planner couldn't read that. Try saying it another way.",
            });
        }
        if (! is_array($room) || ! is_array($room['room'] ?? null) || ! is_string($room['code'] ?? null) || ! str_starts_with($room['code'], 'C13HOUSE/1/')) {
            throw new PlayerHelpError("The planner couldn't draw that right now. Try again later.");
        }
        $pictures = [];
        foreach (array_slice((array) ($room['pictures'] ?? []), 0, 4) as $picture) {
            $file = is_string($picture['file'] ?? null) && preg_match('/^'.$slot.'\.room-[1-4]\.png$/D', $picture['file']) ? $path.'/'.$picture['file'] : null;
            $bytes = $file !== null ? @file_get_contents($file, false, null, 0, self::PICTURE_BYTES + 1) : false;
            if ($bytes === false || strlen($bytes) > self::PICTURE_BYTES || strlen($bytes) !== ($picture['bytes'] ?? null) || ! str_starts_with($bytes, "\x89PNG")) {
                throw new PlayerHelpError("The planner couldn't draw that right now. Try again later.");
            }
            $pictures[] = ['storey' => (int) $picture['storey'], 'purpose' => (string) $picture['purpose'], 'bytes' => $bytes];
        }

        return ['room' => $room['room'], 'cannot' => array_values(array_filter((array) ($room['cannot'] ?? []), 'is_string')), 'code' => $room['code'], 'pictures' => $pictures];
    }

    /**
     * The newest pairs that fit the worker's conversation limits, oldest
     * first; a long answer is cut to fit. Pure.
     *
     * @param  list<array{question: string, answer: string}> $turns
     * @return list<array{question: string, answer: string}>
     */
    public static function history(array $turns): array
    {
        $kept = [];
        $bytes = 0;
        foreach (array_reverse($turns) as $turn) {
            $question = trim((string) ($turn['question'] ?? ''));
            $answer = trim(mb_strcut((string) ($turn['answer'] ?? ''), 0, self::HISTORY_ANSWER_BYTES, 'UTF-8'));
            if ($question === '' || $answer === '' || strlen($question) > self::QUESTION_BYTES) {
                continue;
            }
            if (count($kept) >= self::HISTORY_PAIRS || $bytes + strlen($question) + strlen($answer) > self::HISTORY_BYTES) {
                break;
            }
            $bytes += strlen($question) + strlen($answer);
            array_unshift($kept, ['question' => $question, 'answer' => $answer]);
        }

        return $kept;
    }

    private function send(string $path, int $timeout, string $discordId, string $question, array $history = [], array $context = [], bool $staff = false, array $more = [], ?\Closure $read = null): PromiseInterface
    {
        $slot = null;
        for ($i = 1; $i <= self::SLOTS; $i++) {
            if (! isset($this->busy[$i])) {
                $slot = $i;
                break;
            }
        }
        if ($slot === null) {
            return reject(new PlayerHelpError('Help is busy. Try again in a minute.'));
        }
        $id = ($this->clock)().'-'.random_int(1, 999999999).'-'.$slot;
        $request = [
            'id' => $id,
            'account' => md5($this->salt.':'.$discordId),
            'question' => $question,
            'render_contract' => ['version' => 1, 'capabilities' => ['markdown-basic-v1']],
        ] + $more;
        $read ??= fn (array $response) => self::answer($response);
        if ($history) {
            $request['conversation'] = ['version' => 1, 'turns' => $history];
        }
        if ($staff) {
            // Staff questions may search master's code and the full wiki source.
            $request['staff'] = true;
        }
        if ($context) {
            $request['discord_context'] = $context;
            // History and the question come first; the context gives way.
            foreach (['commands', 'regions', 'servers'] as $list) {
                while (strlen(json_encode($request)) > self::REQUEST_BYTES && ! empty($request['discord_context'][$list])) {
                    array_pop($request['discord_context'][$list]);
                }
            }
        }
        $this->busy[$slot] = true;
        $files = self::files($path, $slot);
        foreach ([$files['ready'], $files['response']] as $old) {
            @unlink($old);
        }
        if (! self::write($files['request'], json_encode($request, JSON_THROW_ON_ERROR)) || ! self::write($files['ready'], $id)) {
            $this->release($files, $slot);

            return reject(new PlayerHelpError('Ask for Help is not running right now. Try again later.'));
        }

        $deferred = new Deferred();
        $deadline = ($this->clock)() + $timeout;
        $reading = false;
        $timer = null;
        $finish = function (string|array|null $answer, ?\Throwable $error) use (&$timer, $files, $slot, $deferred): void {
            if ($timer instanceof TimerInterface) {
                $this->loop->cancelTimer($timer);
            }
            $this->release($files, $slot);
            $error === null ? $deferred->resolve($answer) : $deferred->reject($error);
        };
        $timer = $this->loop->addPeriodicTimer($this->poll, function () use (&$reading, $files, $id, $slot, $deadline, $finish, $read) {
            if ($reading) {
                return;
            }
            if (($this->clock)() > $deadline) {
                $finish(null, new PlayerHelpError('Help took too long to answer. Try again later.'));

                return;
            }
            $reading = true;
            FileReader::json($files['response'], 65536)->then(function ($response) use (&$reading, $id, $slot, $finish, $read) {
                $reading = false;
                if (! is_array($response) || ($response['id'] ?? null) !== $id) {
                    return;
                }
                try {
                    $finish($read($response, $slot), null);
                } catch (PlayerHelpError $e) {
                    $finish(null, $e);
                }
            });
        });

        return $deferred->promise();
    }

    /**
     * The live part of `discord_context` from the launcher's host status
     * ({@see WorldStatus}) and the bot's servers. Pure.
     *
     * @param  list<array{name: string, players: int, play: ?string}> $servers
     * @return array{status_age_seconds?: int, servers?: list<array>, regions?: list<array>}
     */
    public static function liveContext(?array $world, array $servers, int $now): array
    {
        $context = [];
        foreach (array_slice($servers, 0, 20) as $server) {
            $context['servers'][] = array_filter(['name' => $server['name'], 'players' => $server['players'], 'play' => $server['play'] ?? null], fn ($v) => $v !== null);
        }
        if ($world !== null) {
            $context['status_age_seconds'] = max(0, $now - (int) $world['sampled_at']);
            foreach ($world['regions'] as $id => $region) {
                $context['regions'][] = array_filter([
                    'name' => $region['name'],
                    'kind' => $region['kind'],
                    'state' => $region['state'],
                    'players' => $region['players'],
                    'epoch' => $region['epoch'],
                    'season' => $region['season'],
                    'stage' => $region['stage'],
                    'local_time' => $region['clock'],
                    'mainland' => $id === $world['mainland'] ? true : null,
                ], fn ($v) => $v !== null);
            }
        }

        return $context;
    }

    /** The answer in a worker response, or a user-facing error. Pure. */
    public static function answer(array $response): string
    {
        $wait = is_int($response['retry_seconds'] ?? null) ? max(1, $response['retry_seconds']) : null;
        $later = $wait === null ? 'later' : "in $wait second".($wait === 1 ? '' : 's');

        return match ($response['status'] ?? null) {
            'ok' => is_string($response['answer'] ?? null) && trim($response['answer']) !== '' ? mb_substr($response['answer'], 0, self::ANSWER_CHARS) : throw new PlayerHelpError("Help couldn't answer that. Try asking another way."),
            'rate_limited' => throw new PlayerHelpError("You're asking too fast. Try again $later."),
            'pending' => throw new PlayerHelpError('Help is still answering your last question.'),
            'busy' => throw new PlayerHelpError("Help is busy. Try again $later."),
            default => throw new PlayerHelpError("Help couldn't answer that right now. Try again later."),
        };
    }

    /** @return array{request: string, ready: string, response: string} */
    private static function files(string $path, int $slot): array
    {
        return ['request' => "$path/$slot.request.json", 'ready' => "$path/$slot.ready", 'response' => "$path/$slot.response.json"];
    }

    private function release(array $files, int $slot): void
    {
        // The ready marker goes first so the worker never picks up a half-removed slot.
        foreach ([$files['ready'], $files['request'], $files['response']] as $file) {
            @unlink($file);
        }
        foreach (glob(dirname($files['ready'])."/$slot.room-*.png") ?: [] as $picture) {
            @unlink($picture);
        }
        unset($this->busy[$slot]);
    }

    private static function write(string $file, string $bytes): bool
    {
        $temp = $file.'.bot.tmp';
        if (! is_dir(dirname($file)) || @file_put_contents($temp, $bytes) !== strlen($bytes)) {
            @unlink($temp);

            return false;
        }
        if (! @rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }
}
