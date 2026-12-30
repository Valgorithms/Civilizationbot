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

use Civ13\Command\CustomId;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Http\Endpoint;
use Discord\Http\Exceptions\NotFoundException;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Who may play Civ13 from the page inside Discord without a BYOND key
 * (game side: Civ13 code/modules/agent_control/agent_discord_entry.dm).
 *
 * The game sees no address and no computer ID there, so it asks the bot about
 * the Discord account before a new character is made and while it is played.
 * An account of MIN_AGE_DAYS that has been in the Civ13 Discord server for
 * MIN_MEMBER_DAYS gets in by itself, unless another account already plays from
 * the same device. Staff review the rest (Val, 2026-12-22). Off until staff
 * turn it on with `/civstaff discord-play`.
 *
 * Every Discord and file effect is an injected closure, so the class runs
 * offline in tests.
 */
final class DiscordEntry
{
    public const FILE = 'discord_entry.json';
    public const KEY = 'discord-play';
    public const MIN_AGE_DAYS = 90;
    public const MIN_MEMBER_DAYS = 7;
    /** Seconds before the same player's request may be posted to staff again. */
    public const ASK_AGAIN = 86400;
    /** Accounts of one device named on a review card. */
    public const MAX_NAMED = 5;
    /** Requests listed by the staff command. */
    public const MAX_LISTED = 10;
    private const DAY = 86400;
    private const DISCORD_EPOCH = 1420070400000;

    private bool $enabled = false;
    /** @var array<string,array{state:string,by:string,at:int}> Discord ID => "in" (got in by itself), "allowed" or "refused" */
    private array $accounts = [];
    /** @var array<string,int> Discord ID => when staff were asked */
    private array $asked = [];
    /** @var array<string,true> Discord ID => their request is being posted to staff */
    private array $asking = [];

    /**
     * @param ?array                                                                      $saved  what $save was last given
     * @param \Closure(array): mixed                                                      $save   returns false when the state wasn't saved
     * @param \Closure(string $id): PromiseInterface<?array{joined:int,banished:bool}>    $member the user in the Civ13 server, or null when they aren't in it; rejects when unknown
     * @param \Closure(string $id): bool                                                  $linked whether the user is linked to a BYOND key
     * @param \Closure(string $id, MessageBuilder $card): PromiseInterface                $review shows staff a request
     * @param (\Closure(): int)|null                                                      $now
     */
    public function __construct(
        ?array $saved,
        private \Closure $save,
        private \Closure $member,
        private \Closure $linked,
        private \Closure $review,
        private ?\Closure $now = null,
        private string $customIdPrefix = CustomId::PREFIX,
    ) {
        $this->enabled = ($saved['enabled'] ?? null) === true;
        foreach (is_array($saved['accounts'] ?? null) ? $saved['accounts'] : [] as $id => $row) {
            if (self::validId((string) $id) && is_array($row) && in_array($row['state'] ?? null, ['in', 'allowed', 'refused'], true)) {
                $this->accounts[(string) $id] = ['state' => $row['state'], 'by' => (string) ($row['by'] ?? ''), 'at' => (int) ($row['at'] ?? 0)];
            }
        }
        foreach (is_array($saved['asked'] ?? null) ? $saved['asked'] : [] as $id => $at) {
            if (self::validId((string) $id) && is_int($at)) {
                $this->asked[(string) $id] = $at;
            }
        }
    }

    /** The service for a running bot. */
    public static function forBot(Civ13 $civ13): self
    {
        $exists = is_file($civ13->filecache_path.self::FILE);
        try {
            $saved = $exists ? $civ13->VarLoad(self::FILE) : null;
        } catch (\Throwable) {
            $saved = null; // never blocks booting: it stays off
        }
        // An unreadable file still holds staff's decisions, so nothing may replace it until it is repaired or removed.
        $unreadable = $exists && $saved === null;
        $http = fn () => $civ13->discord->getHttpClient();
        $post = fn (string $channel, MessageBuilder $card): PromiseInterface => $http()->post(Endpoint::bind(Endpoint::CHANNEL_MESSAGES, $channel), $card);

        return new self(
            $saved,
            fn (array $state): bool => ! $unreadable && $civ13->VarSave(self::FILE, $state),
            fn (string $id): PromiseInterface => $http()->get(Endpoint::bind(Endpoint::GUILD_MEMBER, $civ13->civ13_guild_id, $id))->then(
                function ($member) use ($civ13): array {
                    $member = json_decode(json_encode($member), true);
                    $joined = strtotime((string) ($member['joined_at'] ?? ''));
                    if ($joined === false) {
                        throw new \RuntimeException('Discord did not say when the member joined.');
                    }
                    $banished = array_filter([$civ13->role_ids['Banished'] ?? null, $civ13->role_ids['Permabanished'] ?? null]);

                    return ['joined' => $joined, 'banished' => (bool) array_intersect(array_map('strval', $banished), array_map('strval', $member['roles'] ?? []))];
                },
                fn (\Throwable $e) => $e instanceof NotFoundException ? null : throw $e
            ),
            fn (string $id): bool => (bool) (($civ13->verifier ?? null)?->get('discord', $id)),
            function (string $id, MessageBuilder $card) use ($civ13, $http, $post): PromiseInterface {
                if (! empty($civ13->channel_ids['staff_bot'])) {
                    return $post((string) $civ13->channel_ids['staff_bot'], $card);
                }
                if (empty($civ13->channel_ids['tickets'])) {
                    throw new \RuntimeException('No staff channel is configured.');
                }

                // A private thread: the tickets channel itself isn't only for staff.
                return $http()->post(Endpoint::bind(Endpoint::CHANNEL_THREADS, (string) $civ13->channel_ids['tickets']), [
                    'name' => 'Discord player '.substr($id, -4), 'type' => 12, 'invitable' => false, 'auto_archive_duration' => 10080,
                ])->then(fn ($thread): PromiseInterface => $post((string) $thread->id, $card));
            },
            null,
            CustomId::prefixForRoot($civ13->command_root ?? \Civ13\Command\Registry::ROOT),
        );
    }

    /**
     * Checks one request of the game. Returns the cleaned request, or null when it is malformed.
     *
     * @return array{discord:string,ask:bool,same_device:list<string>}|null
     */
    public static function parse(mixed $data): ?array
    {
        if (! is_array($data) || ! is_string($data['discord'] ?? null) || ! self::validId($data['discord'])) {
            return null;
        }
        $known = $data['same_device'] ?? [];
        if (! is_array($known)) {
            return null;
        }
        foreach ($known as $account) {
            if (! is_string($account) || preg_match('/^(?:[a-z0-9]{1,64}|d:[0-9]{17,20})$/D', $account) !== 1) {
                return null;
            }
        }

        return ['discord' => $data['discord'], 'ask' => ! empty($data['ask']), 'same_device' => array_values($known)];
    }

    /**
     * Whether a Discord user may play without a BYOND key: "yes", "review" when staff must
     * decide, "asked" once they were, or "no". Rejects when Discord can't be asked.
     *
     * @param  list<string>                                          $sameDevice other accounts that played from their device
     * @return PromiseInterface<array{state:string,message:string}>
     */
    public function answer(string $id, bool $ask = false, array $sameDevice = []): PromiseInterface
    {
        $say = static fn (string $state, string $message = ''): array => ['state' => $state, 'message' => $message];
        $closed = function () use ($id, $say): ?array {
            if (! $this->enabled) {
                return $say('no', 'Playing without a BYOND key is turned off right now.');
            }
            if (($this->linked)($id)) {
                return $say('no', 'Your Discord account is linked to a BYOND key now. The game learns this within a few minutes. Try again then.');
            }
            if (($this->accounts[$id]['state'] ?? null) === 'refused') {
                return $say('no', "Staff decided that this Discord account can't play without a BYOND key.");
            }

            return null;
        };
        if ($no = $closed()) {
            return resolve($no);
        }

        return ($this->member)($id)->then(function (?array $member) use ($id, $ask, $sameDevice, $say, $closed): array|PromiseInterface {
            if ($no = $closed()) { // staff may have decided while Discord was asked
                return $no;
            }
            if ($member === null) {
                return $say('no', 'Join the Civ13 Discord server first.');
            }
            if ($member['banished']) {
                return $say('no', 'You are banned from playing.');
            }
            $state = $this->accounts[$id]['state'] ?? null;
            if ($state === 'allowed') {
                return $say('yes');
            }
            $young = $this->age($id) < self::MIN_AGE_DAYS || $this->days($member['joined']) < self::MIN_MEMBER_DAYS;
            if (! $young && ($state === 'in' || ! $sameDevice)) {
                if ($state === null || isset($this->asked[$id])) {
                    $this->change(function () use ($id, $state): void {
                        unset($this->asked[$id]);
                        if ($state === null) {
                            $this->accounts[$id] = ['state' => 'in', 'by' => '', 'at' => $this->now()];
                        }
                    });
                }

                return $say('yes');
            }
            $asked = 'Staff have been asked to let you in. Try again later.';
            if ($this->now() - ($this->asked[$id] ?? 0) < self::ASK_AGAIN) {
                return $say('asked', $asked);
            }
            if (isset($this->asking[$id])) {
                return $say('asked', 'Staff are being asked to let you in. Try again later.');
            }
            if (! $ask) {
                return $say('review', $young
                    ? 'Without a BYOND key, your Discord account must be at least '.self::MIN_AGE_DAYS.' days old and in the Civ13 Discord server for '.self::MIN_MEMBER_DAYS.' days. Staff can let you in sooner.'
                    : 'Staff must let you in before you can play without a BYOND key.');
            }
            $this->asking[$id] = true;

            return resolve(null)->then(fn () => ($this->review)($id, $this->card($id, $member['joined'], $sameDevice)))->then(
                function () use ($id, $say, $asked): array {
                    unset($this->asking[$id]);
                    if (! in_array($this->accounts[$id]['state'] ?? null, ['allowed', 'refused'], true)) { // not decided already
                        $this->asked[$id] = $this->now();
                        try {
                            $this->persist();
                        } catch (\Throwable) {
                            // Staff have the card; only a restart of the bot forgets that they were asked.
                        }
                    }

                    return $say('asked', $asked);
                },
                function () use ($id, $say): array {
                    unset($this->asking[$id]);

                    return $say('review', "Staff couldn't be asked right now. Try again in a few minutes.");
                }
            );
        });
    }

    /**
     * Staff let a user in or keep them out.
     *
     * @throws \RuntimeException when it couldn't be saved; then nothing changed
     */
    public function decide(string $id, bool $allow, string $by): void
    {
        $this->change(function () use ($id, $allow, $by): void {
            unset($this->asked[$id]);
            $this->accounts[$id] = ['state' => $allow ? 'allowed' : 'refused', 'by' => $by, 'at' => $this->now()];
        });
    }

    /**
     * Turns playing without a BYOND key on or off, for every land.
     *
     * @throws \RuntimeException when it couldn't be saved; then nothing changed
     */
    public function turn(bool $on): void
    {
        $this->change(function () use ($on): void {
            $this->enabled = $on;
        });
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    /** @return list<string> Discord IDs waiting for staff, longest first. */
    public function waiting(): array
    {
        asort($this->asked);

        return array_map('strval', array_keys($this->asked));
    }

    /** @return array{state:string,by:string,at:int}|null */
    public function account(string $id): ?array
    {
        return $this->accounts[$id] ?? null;
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[1-9][0-9]{16,19}$/D', $id) === 1;
    }

    /** The buttons staff decide with. They run `/civstaff discord-play`, so its rank check applies. */
    public static function buttons(string $id, string $prefix = CustomId::PREFIX): ActionRow
    {
        return ActionRow::new()
            ->addComponent(Button::new(Button::STYLE_SUCCESS, CustomId::act(self::KEY, "a-$id", $prefix))->setLabel('Let them in'))
            ->addComponent(Button::new(Button::STYLE_DANGER, CustomId::act(self::KEY, "r-$id", $prefix))->setLabel('Refuse'));
    }

    private function card(string $id, int $joined, array $sameDevice): MessageBuilder
    {
        $age = $this->age($id);
        $days = $this->days($joined);
        $text = "### Asks to play without a BYOND key\n<@$id> (`$id`)\n"
            ."Discord account: $age day".($age === 1 ? '' : 's').' old'.($age < self::MIN_AGE_DAYS ? ' (under '.self::MIN_AGE_DAYS.')' : '')."\n"
            ."In this server: $days day".($days === 1 ? '' : 's').($days < self::MIN_MEMBER_DAYS ? ' (under '.self::MIN_MEMBER_DAYS.')' : '')."\n";
        if ($sameDevice) {
            $more = count($sameDevice) - self::MAX_NAMED;
            $names = array_map(static fn (string $account): string => str_starts_with($account, 'd:') ? '<@'.substr($account, 2).'>' : "`$account`", array_slice($sameDevice, 0, self::MAX_NAMED));
            $text .= 'Also played from this device: '.implode(', ', $names).($more > 0 ? " and $more more" : '')."\n";
        }

        return MessageBuilder::new()
            ->setAllowedMentions(['parse' => []])
            ->addComponent(Container::new()->addComponent(TextDisplay::new($text))->addComponent(self::buttons($id, $this->customIdPrefix)));
    }

    /** Whole days since the Discord account was made; its ID holds the time. */
    private function age(string $id): int
    {
        return $this->days(intdiv(((int) $id >> 22) + self::DISCORD_EPOCH, 1000));
    }

    private function days(int $since): int
    {
        return max(0, intdiv($this->now() - $since, self::DAY));
    }

    private function now(): int
    {
        return $this->now !== null ? ($this->now)() : time();
    }

    /** Makes a change and saves it, or puts everything back and throws. */
    private function change(\Closure $change): void
    {
        $before = [$this->enabled, $this->accounts, $this->asked];
        try {
            $change();
            $this->persist();
        } catch (\Throwable $e) {
            [$this->enabled, $this->accounts, $this->asked] = $before;
            throw $e;
        }
    }

    private function persist(): void
    {
        if (($this->save)(['enabled' => $this->enabled, 'accounts' => $this->accounts, 'asked' => $this->asked]) === false) {
            throw new \RuntimeException('Who may play from Discord could not be saved.');
        }
    }
}
