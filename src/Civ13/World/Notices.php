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

use Civ13\Command\Actions\WorkRequests;
use Civ13\Command\Reply;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\all;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Opt-in notices about a player's own characters (Civ13 discord_notices.dm
 * sends a `player_notice` webhook). Everything is off until the player turns it
 * on with `/civ notify settings`. Only the verified owner of the character's
 * game account is ever told, in their own private thread (never a DM), and each
 * player gets at most a few notices an hour.
 */
final class Notices
{
    /** Kind => [toggle label, notice heading]. */
    public const KINDS = [
        'died' => ['Died while I was away', 'Your character died'],
        'hurt' => ['Hurt while I was away', 'Your character was hurt'],
        'siege' => ['My fortress is under siege', 'Fortress under siege'],
        'megabeast' => ['A megabeast arrived', 'Megabeast arrived'],
        'caravan' => ['A caravan arrived', 'Caravan arrived'],
        'restart' => ['My land is restarting', 'Planned restart'],
        'order_filled' => ['My work order was filled', 'Work order filled'],
        'ai_job' => ['My AI job ended', 'AI job ended'],
        'letter' => ['A letter arrived for me', 'A letter arrived'],
        'plan_waiting' => ['A request needs my approval', 'A request needs your approval'],
    ];
    public const FILE = 'notify_prefs.json';
    public const PER_HOUR = 6;
    /** Seconds before the same text may be sent to the same person again. */
    public const REPEAT = 600;
    private const TEXT = 300;

    /** @var array<string, array<string, true>> Discord ID => kinds turned on */
    private array $prefs;
    /** @var array<string, list<int>> Discord ID => send times in the last hour */
    private array $recent = [];
    /** @var array<string, int> Discord ID + text hash => last send time */
    private array $repeats = [];
    private \Closure $save;
    private \Closure $accounts;
    private \Closure $send;
    private \Closure $clock;

    private static ?\WeakMap $bots = null;

    /**
     * @param array|null                          $prefs    Saved preferences, as written by `$save`.
     * @param callable(array): mixed              $save     Persists the preferences.
     * @param callable(string): list<string>      $accounts The Discord IDs verified to a game account (ckey or `d:<id>`).
     * @param callable(string, MessageBuilder): mixed $send Delivers to one person (their private notice thread); may return a promise.
     */
    public function __construct(?array $prefs, callable $save, callable $accounts, callable $send, ?callable $clock = null, private ?LoggerInterface $logger = null, private string $customIdPrefix = \Civ13\Command\CustomId::PREFIX)
    {
        $this->prefs = self::cleanPrefs($prefs ?? []);
        $this->save = \Closure::fromCallable($save);
        $this->accounts = \Closure::fromCallable($accounts);
        $this->send = \Closure::fromCallable($send);
        $this->clock = $clock ? \Closure::fromCallable($clock) : fn (): int => time();
    }

    /** The one service of a running bot (shared by `/civ notify` and the webhook). */
    public static function forBot(\Civ13\Civ13 $civ13): self
    {
        self::$bots ??= new \WeakMap();

        if (isset(self::$bots[$civ13])) {
            return self::$bots[$civ13];
        }
        try {
            $saved = is_file($civ13->filecache_path.self::FILE) ? $civ13->VarLoad(self::FILE) : null;
        } catch (\Throwable) {
            $saved = null; // never blocks booting: settings start empty
        }

        $threads = NoticeThreads::forBot($civ13);

        $customIdPrefix = \Civ13\Command\CustomId::prefixForRoot($civ13->command_root ?? \Civ13\Command\Registry::ROOT);

        return self::$bots[$civ13] = new self(
            $saved,
            fn (array $prefs) => $civ13->VarSave(self::FILE, $prefs),
            function (string $account) use ($civ13): array {
                if (str_starts_with($account, 'd:')) {
                    return [substr($account, 2)];
                }
                try {
                    $id = ($civ13->verifier ?? null)?->get('ss13', $account)['discord'] ?? null;
                } catch (\Throwable) {
                    $id = null;
                }

                return is_string($id) || is_int($id) ? [(string) $id] : [];
            },
            // Never a DM: each player's notices go to their own private thread in #mail-pers.
            function (string $id, MessageBuilder $message) use ($threads): PromiseInterface {
                return $threads ? $threads->send($id, $message) : reject(new \RuntimeException('No notice channel (channel_ids.'.NoticeThreads::CHANNEL_KEY.') is configured.'));
            },
            null,
            $civ13->logger,
            $customIdPrefix,
        );
    }

    /** @return array<string, bool> Every kind and whether this person has it on. */
    public function settings(string $discordId): array
    {
        $out = [];
        foreach (array_keys(self::KINDS) as $kind) {
            $out[$kind] = isset($this->prefs[$discordId][$kind]);
        }

        return $out;
    }

    public function wants(string $discordId, string $kind): bool
    {
        return isset($this->prefs[$discordId][$kind]);
    }

    /** Turns one kind on or off; returns its new state. */
    public function toggle(string $discordId, string $kind): bool
    {
        if (! isset(self::KINDS[$kind]) || ! self::validId($discordId)) {
            throw new \InvalidArgumentException("That notice isn't one of the choices.");
        }
        $on = ! isset($this->prefs[$discordId][$kind]);
        if ($on) {
            $this->prefs[$discordId][$kind] = true;
        } else {
            unset($this->prefs[$discordId][$kind]);
            if (! $this->prefs[$discordId]) {
                unset($this->prefs[$discordId]);
            }
        }
        try {
            ($this->save)($this->prefs);
        } catch (\Throwable $e) {
            $this->logger?->warning("Notice settings not saved: {$e->getMessage()}");
        }

        return $on;
    }

    /**
     * Sends one game notice to each verified owner who wants it.
     *
     * @return PromiseInterface<int> How many notices were delivered.
     */
    public function deliver(array $notice): PromiseInterface
    {
        $notice = self::validate($notice);
        if ($notice === null) {
            throw new \InvalidArgumentException('Not a valid notice.');
        }
        $now = ($this->clock)();
        $sends = [];
        foreach (array_unique(($this->accounts)($notice['ckey'])) as $id) {
            if (! self::validId($id) || ! $this->wants($id, $notice['kind']) || ! $this->allow($id, $notice['text'], $now)) {
                continue;
            }
            try {
                $prefix = $this->customIdPrefix;
                $built = \Civ13\Command\CustomId::withPrefix($prefix, static fn () => self::message($notice, $id));
                $sends[] = resolve(($this->send)($id, $built))->then(fn () => 1, function (\Throwable $e) use ($notice) {
                    $this->logger?->info("Notice `{$notice['kind']}` not delivered: {$e->getMessage()}");

                    return 0;
                });
            } catch (\Throwable $e) {
                $this->logger?->info("Notice `{$notice['kind']}` not delivered: {$e->getMessage()}");
            }
        }

        return all($sends)->then(fn (array $sent) => array_sum($sent));
    }

    /** At most PER_HOUR notices an hour per person, and never the same text twice in REPEAT seconds. */
    private function allow(string $id, string $text, int $now): bool
    {
        $this->recent[$id] = array_values(array_filter($this->recent[$id] ?? [], fn (int $at) => $now - $at < 3600 && $at <= $now));
        $repeat = $id.':'.md5($text);
        if (count($this->recent[$id]) >= self::PER_HOUR || (isset($this->repeats[$repeat]) && $now - $this->repeats[$repeat] < self::REPEAT)) {
            return false;
        }
        $this->recent[$id][] = $now;
        $this->repeats[$repeat] = $now;
        if (count($this->repeats) > 2000) {
            $this->repeats = array_filter($this->repeats, fn (int $at) => $now - $at < self::REPEAT);
        }

        return true;
    }

    /**
     * A notice with every field checked, or null.
     *
     * @return array{ckey: string, kind: string, text: string, land: ?string, character: ?string, request: ?array{slot: int, ticket: string, region: string}}|null
     */
    public static function validate(array $notice): ?array
    {
        $ckey = $notice['ckey'] ?? null;
        $kind = $notice['kind'] ?? null;
        $text = $notice['text'] ?? null;
        if (! is_string($kind) || ! isset(self::KINDS[$kind]) || ! is_string($text) || ($text = self::plain($text)) === '' || ! is_string($ckey)) {
            return null;
        }
        if (! preg_match('/^[a-z0-9]{1,32}$/D', $ckey) && ! (str_starts_with($ckey, 'd:') && self::validId(substr($ckey, 2)))) {
            return null;
        }
        $land = is_string($notice['land'] ?? null) ? self::plain($notice['land'], 80) : '';
        $region = is_string($notice['region_name'] ?? null) ? self::plain($notice['region_name'], 80) : '';
        $server = is_string($notice['server'] ?? null) ? self::plain($notice['server'], 80) : (is_string($notice['server_name'] ?? null) ? self::plain($notice['server_name'], 80) : '');
        // What a waiting request's buttons answer. The game checks who presses them.
        $request = null;
        $slot = $notice['slot'] ?? null;
        $ticket = $notice['plan'] ?? null;
        if ($kind === 'plan_waiting' && is_int($slot) && is_string($ticket) && is_string($notice['region'] ?? null) && WorkBoards::answerValue('approve', $slot, $ticket, $notice['region']) !== null) {
            $request = ['slot' => $slot, 'ticket' => $ticket, 'region' => $notice['region']];
        }

        $origin = $land !== '' ? $land : ($region !== '' ? $region : ($server !== '' ? $server : null));

        return ['ckey' => $ckey, 'kind' => $kind, 'text' => mb_substr($text, 0, self::TEXT), 'land' => $origin, 'character' => null, 'request' => $request];
    }

    /** The notice card, posted in the person's own private #mail thread (or DM fallback); it pings only them. */
    public static function message(array $notice, ?string $mention = null): MessageBuilder
    {
        $heading = self::KINDS[$notice['kind']][1];
        $origin = is_string($notice['land'] ?? null) && $notice['land'] !== '' ? $notice['land'] : (is_string($notice['server'] ?? null) && $notice['server'] !== '' ? $notice['server'] : null);
        $where = $origin !== null ? " · {$origin}" : '';
        $footer = $origin !== null
            ? "-# From: {$origin} · You get this because you turned it on. Change it with `/civ notify settings`."
            : '-# You get this because you turned it on. Change it with `/civ notify settings`.';
        $container = Container::new()->setAccentColor(0x6b8e23);
        if ($mention !== null && self::validId($mention)) {
            $container->addComponent(TextDisplay::new("<@$mention>"));
        }
        $container->addComponent(TextDisplay::new("### $heading$where\n".self::escape($notice['text'])))
            ->addComponent(TextDisplay::new($footer));

        $components = [$container];
        if ($notice['kind'] === 'plan_waiting') {
            $components[] = WorkRequests::noticeButtons($notice['request'] ?? null);
        }

        return Reply::v2($components)->toMessage()
            ->setAllowedMentions(['parse' => [], 'users' => $mention !== null && self::validId($mention) ? [$mention] : []]);
    }

    /** Game text as one plain line: no control characters or Markdown tricks. */
    private static function plain(string $text, int $limit = self::TEXT): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text));

        return mb_substr($text, 0, $limit);
    }

    private static function escape(string $text): string
    {
        return addcslashes($text, '\\*_~`|>#<[]()@:');
    }

    private static function validId(string $id): bool
    {
        return preg_match('/^[1-9][0-9]{16,19}$/D', $id) === 1;
    }

    /** @return array<string, array<string, true>> */
    private static function cleanPrefs(array $prefs): array
    {
        $out = [];
        foreach ($prefs as $id => $kinds) {
            if (! is_string($id) && ! is_int($id) || ! self::validId((string) $id) || ! is_array($kinds)) {
                continue;
            }
            foreach ($kinds as $kind => $on) {
                if (is_string($kind) && isset(self::KINDS[$kind]) && $on === true) {
                    $out[(string) $id][$kind] = true;
                }
            }
        }

        return $out;
    }
}
