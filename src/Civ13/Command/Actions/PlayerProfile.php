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

namespace Civ13\Command\Actions;

use Civ13\Command\BaseAction;
use Civ13\Command\CustomId;
use Civ13\Command\Invocation;
use Civ13\Command\Param;
use Civ13\Command\Registry;
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\SelectMenuOption;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\Thumbnail;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ profile [player] [server]`: Components V2 player profile showing
 * identity, server rank, earned medals (with pagination), activity, and karma
 * when supplied by the configured provider.
 */
final class PlayerProfile extends BaseAction
{
    public const KEY = 'profile';
    public const ACCENT = 0x3498db;
    public const MEDALS_PER_PAGE = 10;
    private const MAX_TARGETS = 200;

    /** @var \Closure(string, ?string): ?array */
    private \Closure $resolve;
    /** @var \Closure(): list<array{key: string, name: string}> */
    private \Closure $servers;
    /** @var \Closure(string, string): array */
    private \Closure $stats;
    /** @var array<string, string> Short custom_id ref => full ckey for targets too long to embed directly. */
    private array $targets = [];

    /**
     * @param array{
     *   resolve: callable(string, ?string): ?array,
     *   servers: callable(): list<array{key: string, name: string}>,
     *   stats: callable(string, string): array,
     * } $ops
     */
    public function __construct(array $ops)
    {
        $this->resolve = \Closure::fromCallable($ops['resolve']);
        $this->servers = \Closure::fromCallable($ops['servers']);
        $this->stats = \Closure::fromCallable($ops['stats']);
    }

    public function path(): array
    {
        return ['profile'];
    }

    public function tier(): Tier
    {
        return Tier::Everyone;
    }

    public function category(): string
    {
        return 'Account';
    }

    public function label(): string
    {
        return 'Player profile';
    }

    public function description(): string
    {
        return 'View rank, medals, activity, and stats for a player';
    }

    public function ephemeral(): bool
    {
        return false;
    }

    public function params(): array
    {
        return [
            Param::string('player', 'BYOND ckey or Discord ID (leave blank for yourself)', false, 64),
            Param::string('server', 'Server key for rank & medals (leave blank for default)', false, 32),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $servers = array_values(($this->servers)());
        $tab = 'overview';
        $srvIdx = 0;
        $page = 0;
        $query = $invocation->arg('player');
        $query = is_string($query) && trim($query) !== '' ? trim($query) : null;
        $serverArg = $invocation->arg('server');
        $serverArg = is_string($serverArg) && trim($serverArg) !== '' ? trim($serverArg) : null;
        $value = (string) ($invocation->arg('value') ?? '');

        if ($value !== '') {
            if (preg_match('/^(?:o|r)_(\d+)(?:_([a-z0-9_-]+))?$/D', $value, $m) === 1) {
                $tab = 'overview';
                $srvIdx = (int) $m[1];
                if (isset($m[2]) && $m[2] !== '') {
                    $query = $this->decodeTarget($m[2]);
                }
            } elseif (preg_match('/^(?:m|rm)_(\d+)_(\d+)(?:_([a-z0-9_-]+))?$/D', $value, $m) === 1) {
                $tab = 'medals';
                $srvIdx = (int) $m[1];
                $page = (int) $m[2];
                if (isset($m[3]) && $m[3] !== '') {
                    $query = $this->decodeTarget($m[3]);
                }
            }
        }

        if ($serverArg !== null && $servers !== []) {
            $matched = $this->findServerIndex($servers, $serverArg);
            if ($matched === null) {
                $keys = implode(', ', array_map(static fn (array $s): string => '`'.self::safeCode($s['key']).'`', $servers));

                return resolve(Reply::error('Unknown server `'.self::safeCode($serverArg)."`. Available servers: {$keys}."));
            }
            $srvIdx = $matched;
        }

        $profile = ($this->resolve)($invocation->userId, $query);
        if (! is_array($profile) || ! is_string($profile['ckey'] ?? null) || trim($profile['ckey']) === '') {
            return resolve(Reply::error(
                $query === null
                    ? 'Your Discord account is not linked to a BYOND key yet. Run `/civ verify` to link your account, or specify `player:` to inspect another player.'
                    : 'No player profile found for `'.self::safeCode($query).'`.'
            ));
        }

        $ckey = trim($profile['ckey']);
        $discordId = is_string($profile['discord_id'] ?? null) && preg_match('/^[0-9]{17,20}$/D', $profile['discord_id']) === 1
            ? $profile['discord_id']
            : null;
        $isSelf = $query === null || ($discordId !== null && $discordId === $invocation->userId);

        if ($servers !== []) {
            $srvIdx = max(0, min($srvIdx, count($servers) - 1));
            $serverKey = $servers[$srvIdx]['key'];
            $serverName = $servers[$srvIdx]['name'];
        } else {
            $srvIdx = 0;
            $serverKey = '';
            $serverName = 'No server configured';
        }

        $stats = $serverKey !== '' ? ($this->stats)($ckey, $serverKey) : [];

        return resolve($this->render(
            $profile,
            $ckey,
            $discordId,
            $isSelf,
            $servers,
            $srvIdx,
            $serverName,
            $stats,
            $tab,
            $page,
            $invocation->source
        ));
    }

    /**
     * @param array<string, mixed>                          $profile
     * @param list<array{key: string, name: string}>        $servers
     * @param array<string, mixed>                          $stats
     */
    private function render(
        array $profile,
        string $ckey,
        ?string $discordId,
        bool $isSelf,
        array $servers,
        int $srvIdx,
        string $serverName,
        array $stats,
        string $tab,
        int $page,
        string $source,
    ): Reply {
        $controls = $source !== Invocation::SOURCE_SHARE;
        $medals = is_array($stats['medals'] ?? null) ? array_values($stats['medals']) : [];
        $medalCount = count($medals);
        $pages = max(1, (int) ceil($medalCount / self::MEDALS_PER_PAGE));
        $page = max(0, min($page, $pages - 1));

        $title = '## '.self::plain($ckey);
        if ($discordId !== null) {
            $title .= " · <@{$discordId}>";
        }

        $meta = ['**'.self::plain($serverName).'**'];
        if (is_string($profile['age'] ?? null) && trim($profile['age']) !== '') {
            $meta[] = 'BYOND since '.self::plain(trim($profile['age']));
        }
        if (is_string($profile['faction'] ?? null) && trim($profile['faction']) !== '') {
            $meta[] = 'Faction: '.self::plain(trim($profile['faction']));
        }
        $headerText = $title."\n".implode(' · ', $meta);

        $avatarUrl = is_string($profile['avatar_url'] ?? null) ? trim($profile['avatar_url']) : '';
        $hasAvatar = $avatarUrl !== '' && preg_match('#^https?://#i', $avatarUrl) === 1;

        $container = Container::new()->setAccentColor(self::ACCENT);
        if ($hasAvatar) {
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($headerText))
                    ->setAccessory(
                        Thumbnail::new($avatarUrl)
                            ->setDescription(Reply::clip($ckey.' avatar', 200))
                    )
            );
        } elseif ($controls) {
            $refreshToken = $tab === 'medals'
                ? $this->encodeToken("rm_{$srvIdx}_{$page}", $ckey, $isSelf)
                : $this->encodeToken("r_{$srvIdx}", $ckey, $isSelf);
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($headerText))
                    ->setAccessory(
                        Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, $refreshToken))
                            ->setLabel('Refresh')
                    )
            );
        } else {
            $container->addComponent(TextDisplay::new($headerText));
        }

        $container->addComponent(Separator::new());

        if ($tab === 'medals') {
            $heading = '### 🎖️ Medals · '.self::plain($serverName);
            if ($pages > 1) {
                $heading .= ' · Page '.($page + 1)." of {$pages}";
            }
            if ($medalCount === 0) {
                $body = "{$heading}\nNo medals earned on **".self::plain($serverName).'** yet.';
            } else {
                $offset = $page * self::MEDALS_PER_PAGE;
                $slice = array_slice($medals, $offset, self::MEDALS_PER_PAGE);
                $rows = [];
                foreach ($slice as $i => $medal) {
                    if (! is_array($medal)) {
                        continue;
                    }
                    $num = $offset + $i + 1;
                    $name = self::plain((string) ($medal['name'] ?? 'Medal'));
                    $line = "{$num}. **{$name}**";
                    $detail = is_string($medal['detail'] ?? null) ? trim($medal['detail']) : '';
                    if ($detail !== '') {
                        $line .= ' — '.self::plain($detail);
                    }
                    $date = is_string($medal['date'] ?? null) ? trim($medal['date']) : '';
                    if ($date !== '') {
                        $line .= ' ('.self::plain($date).')';
                    }
                    $rows[] = $line;
                }
                $body = "{$heading}\n".implode("\n", $rows);
            }
            $container->addComponent(TextDisplay::new(Reply::clip($body, Reply::TEXT_LIMIT - 600)));
        } else {
            $rankScore = isset($stats['rank_score']) && is_numeric($stats['rank_score']) ? (float) $stats['rank_score'] : null;
            $rankPos = isset($stats['rank_position']) && is_int($stats['rank_position']) && $stats['rank_position'] > 0 ? $stats['rank_position'] : null;
            $rankTotal = isset($stats['rank_total']) && is_int($stats['rank_total']) ? max(0, $stats['rank_total']) : 0;

            if ($rankScore !== null) {
                $rankLine = '🏆 **Rank:** ';
                if ($rankPos !== null) {
                    $rankLine .= "**#{$rankPos}**".($rankTotal > 0 ? " / {$rankTotal}" : '').' · ';
                }
                $rankLine .= '`'.self::formatNumber($rankScore).'` pts';
            } else {
                $rankLine = '🏆 **Rank:** Unranked'.($rankTotal > 0 ? " ({$rankTotal} ranked players)" : '');
            }

            $medalLine = "🎖️ **Medals:** {$medalCount}";
            if ($medalCount > 0) {
                $uniqueNames = [];
                foreach ($medals as $medal) {
                    if (is_array($medal) && is_string($medal['name'] ?? null) && trim($medal['name']) !== '') {
                        $name = self::plain(trim($medal['name']));
                        $uniqueNames[$name] = true;
                    }
                }
                $namesList = array_keys($uniqueNames);
                if ($namesList !== []) {
                    $preview = array_slice($namesList, 0, 3);
                    $extra = count($namesList) - count($preview);
                    $medalLine .= ' — '.implode(', ', $preview).($extra > 0 ? " (+{$extra} more)" : '');
                }
            }

            $rounds = isset($stats['rounds_played']) && is_int($stats['rounds_played']) ? max(0, $stats['rounds_played']) : 0;
            $activityLine = "🎮 **Rounds played:** {$rounds}";
            if (isset($stats['activity_hours']) && is_numeric($stats['activity_hours'])) {
                $activityLine .= ' · **Activity:** '.self::formatNumber((float) $stats['activity_hours']).' h';
            }

            $lines = [$rankLine, $medalLine, $activityLine];
            if (is_array($stats['karma'] ?? null) && isset($stats['karma']['good'], $stats['karma']['bad'])) {
                $good = (int) $stats['karma']['good'];
                $bad = (int) $stats['karma']['bad'];
                $lines[] = "⚖️ **Karma:** +{$good} good · -{$bad} bad";
            }

            $container->addComponent(TextDisplay::new(Reply::clip(implode("\n", $lines), Reply::TEXT_LIMIT - 600)));
        }

        $components = [$container];

        if ($controls) {
            if (count($servers) > 1) {
                $select = StringSelect::new(CustomId::pick(self::KEY, 'srv'))->setPlaceholder('Switch server');
                foreach (array_slice($servers, 0, Registry::MAX_OPTIONS) as $i => $srv) {
                    $optionValue = $tab === 'medals'
                        ? $this->encodePick("m_{$i}_0", $ckey, $isSelf)
                        : $this->encodePick("o_{$i}", $ckey, $isSelf);
                    $opt = SelectMenuOption::new(Reply::clip($srv['name'], 90), $optionValue)
                        ->setDescription(Reply::clip($srv['key'], 90));
                    if ($i === $srvIdx) {
                        $opt->setDefault(true);
                    }
                    $select->addOption($opt);
                }
                $components[] = ActionRow::new()->addComponent($select);
            }

            $row = ActionRow::new();
            if ($tab === 'medals') {
                $row->addComponent(
                    Button::new(Button::STYLE_PRIMARY, CustomId::act(self::KEY, $this->encodeToken("o_{$srvIdx}", $ckey, $isSelf)))
                        ->setLabel('Overview')
                );
                if ($pages > 1) {
                    $prev = max(0, $page - 1);
                    $next = min($pages - 1, $page + 1);
                    $row->addComponent(
                        Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, $this->encodeToken("m_{$srvIdx}_{$prev}", $ckey, $isSelf)))
                            ->setLabel('Previous')
                            ->setDisabled($page === 0)
                    );
                    $row->addComponent(
                        Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, $this->encodeToken("m_{$srvIdx}_{$next}", $ckey, $isSelf)))
                            ->setLabel('Next')
                            ->setDisabled($page >= $pages - 1)
                    );
                }
            } else {
                $row->addComponent(
                    Button::new(Button::STYLE_PRIMARY, CustomId::act(self::KEY, $this->encodeToken("m_{$srvIdx}_0", $ckey, $isSelf)))
                        ->setLabel("Medals ({$medalCount})")
                );
            }

            $row->addComponent(
                Button::new(Button::STYLE_SECONDARY, CustomId::run(Leaderboard::KEY))
                    ->setLabel('Leaderboard')
            );
            if ($source !== Invocation::SOURCE_PREFIX) {
                $row->addComponent(
                    Button::new(Button::STYLE_SECONDARY, CustomId::repost(self::KEY))
                        ->setLabel('Share')
                );
            }
            $components[] = $row;
        }

        return Reply::v2($components);
    }

    /** Encodes a button state token within {@see CustomId::validValue()} (1–24 chars). */
    private function encodeToken(string $prefix, string $ckey, bool $isSelf): string
    {
        if ($isSelf) {
            return $prefix;
        }
        $clean = strtolower(preg_replace('/[^a-z0-9_-]/i', '', $ckey) ?? '');
        if ($clean !== '' && CustomId::validValue("{$prefix}_{$clean}")) {
            return "{$prefix}_{$clean}";
        }
        $ref = $this->rememberTarget($ckey);

        return CustomId::validValue("{$prefix}_{$ref}") ? "{$prefix}_{$ref}" : $prefix;
    }

    /** Encodes a StringSelect option value within {@see CustomId::validPick()} (1–64 chars). */
    private function encodePick(string $prefix, string $ckey, bool $isSelf): string
    {
        if ($isSelf) {
            return $prefix;
        }
        $clean = strtolower(preg_replace('/[^a-z0-9_-]/i', '', $ckey) ?? '');
        if ($clean !== '' && CustomId::validPick("{$prefix}_{$clean}")) {
            return "{$prefix}_{$clean}";
        }
        $ref = $this->rememberTarget($ckey);

        return CustomId::validPick("{$prefix}_{$ref}") ? "{$prefix}_{$ref}" : $prefix;
    }

    private function rememberTarget(string $ckey): string
    {
        $ref = 't'.substr(sha1($ckey), 0, 7);
        unset($this->targets[$ref]);
        $this->targets[$ref] = $ckey;
        while (count($this->targets) > self::MAX_TARGETS) {
            array_shift($this->targets);
        }

        return $ref;
    }

    private function decodeTarget(string $token): string
    {
        return $this->targets[$token] ?? $token;
    }

    /** @param list<array{key: string, name: string}> $servers */
    private function findServerIndex(array $servers, string $wanted): ?int
    {
        $wantedLower = strtolower($wanted);
        foreach ($servers as $i => $srv) {
            if (strtolower($srv['key']) === $wantedLower || strtolower($srv['name']) === $wantedLower) {
                return $i;
            }
        }

        return null;
    }

    private static function formatNumber(float $value): string
    {
        $formatted = number_format($value, 2, '.', '');
        $trimmed = rtrim(rtrim($formatted, '0'), '.');

        return $trimmed === '' || $trimmed === '-0' ? '0' : $trimmed;
    }

    private static function safeCode(string $value): string
    {
        return str_replace(['`', "\r", "\n"], '', trim($value));
    }

    private static function plain(string $text): string
    {
        $text = str_replace(['@', '<', '>'], ["@\u{200B}", '‹', '›'], trim($text));
        $text = (string) preg_replace('/([\\\\*_~`|\[\]()])/', '\\\\$1', $text);

        return (string) preg_replace('/^(?=#|-)/m', '\\\\', $text);
    }
}
