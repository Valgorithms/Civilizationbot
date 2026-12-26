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
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civ leaderboard [server]`: paginated Components V2 top-50 server rankings
 * with podium badges, caller highlighting, and "Find my rank" jump.
 */
final class Leaderboard extends BaseAction
{
    public const KEY = 'leaderboard';
    public const ACCENT = 0xf1c40f;
    public const PER_PAGE = 10;
    public const MAX_ENTRIES = 50;

    /** @var \Closure(): list<array{key: string, name: string}> */
    private \Closure $servers;
    /** @var \Closure(string): list<array{ckey: string, score: float}> */
    private \Closure $entries;
    /** @var \Closure(string): ?string */
    private \Closure $callerCkey;

    /**
     * @param array{
     *   servers: callable(): list<array{key: string, name: string}>,
     *   entries: callable(string): list<array{ckey: string, score: float}>,
     *   caller_ckey: callable(string): ?string,
     * } $ops
     */
    public function __construct(array $ops)
    {
        $this->servers = \Closure::fromCallable($ops['servers']);
        $this->entries = \Closure::fromCallable($ops['entries']);
        $this->callerCkey = \Closure::fromCallable($ops['caller_ckey']);
    }

    public function path(): array
    {
        return ['leaderboard'];
    }

    public function tier(): Tier
    {
        return Tier::Everyone;
    }

    public function category(): string
    {
        return 'Server';
    }

    public function label(): string
    {
        return 'Leaderboard';
    }

    public function description(): string
    {
        return 'View top-ranked players and medal points on a server';
    }

    public function ephemeral(): bool
    {
        return false;
    }

    public function params(): array
    {
        return [
            Param::string('server', 'Server key (leave blank for default server)', false, 32),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        $servers = array_values(($this->servers)());
        if ($servers === []) {
            return resolve(Reply::v2([
                Container::new()->setAccentColor(self::ACCENT)
                    ->addComponent(TextDisplay::new("## 🏆 Leaderboard\nNo game servers are enabled on this bot.")),
            ]));
        }

        $srvIdx = 0;
        $page = 0;
        $jumpToCaller = false;
        $value = (string) ($invocation->arg('value') ?? '');

        if ($value !== '') {
            if (preg_match('/^(?:p|r)_(\d+)_(\d+)$/D', $value, $m) === 1) {
                $srvIdx = (int) $m[1];
                $page = (int) $m[2];
            } elseif (preg_match('/^s_(\d+)$/D', $value, $m) === 1) {
                $srvIdx = (int) $m[1];
                $page = 0;
            } elseif (preg_match('/^me_(\d+)$/D', $value, $m) === 1) {
                $srvIdx = (int) $m[1];
                $jumpToCaller = true;
            }
        }

        $serverArg = $invocation->arg('server');
        if (is_string($serverArg) && trim($serverArg) !== '') {
            $matched = $this->findServerIndex($servers, trim($serverArg));
            if ($matched === null) {
                $keys = implode(', ', array_map(static fn (array $s): string => '`'.self::safeCode($s['key']).'`', $servers));

                return resolve(Reply::error('Unknown server `'.self::safeCode($serverArg)."`. Available servers: {$keys}."));
            }
            $srvIdx = $matched;
        }

        $srvIdx = max(0, min($srvIdx, count($servers) - 1));
        $srv = $servers[$srvIdx];

        $entries = $this->normalizeEntries(($this->entries)($srv['key']));
        $callerRaw = ($this->callerCkey)($invocation->userId);
        $callerCkey = is_string($callerRaw) && trim($callerRaw) !== '' ? strtolower(trim($callerRaw)) : null;

        $callerPos = null;
        $callerScore = null;
        if ($callerCkey !== null) {
            foreach ($entries as $idx => $row) {
                if (strtolower($row['ckey']) === $callerCkey) {
                    $callerPos = $idx + 1;
                    $callerScore = $row['score'];
                    break;
                }
            }
        }

        $topEntries = array_slice($entries, 0, self::MAX_ENTRIES);
        $pages = max(1, (int) ceil(count($topEntries) / self::PER_PAGE));
        $notice = null;

        if ($jumpToCaller) {
            if ($callerCkey === null) {
                $notice = 'Link your BYOND account with `/civ verify` to locate your rank.';
            } elseif ($callerPos === null) {
                $notice = 'No rank recorded for `'.self::safeCode($callerCkey).'` on **'.self::plain($srv['name']).'** yet.';
            } elseif ($callerPos > self::MAX_ENTRIES) {
                $page = $pages - 1;
                $notice = "You are ranked **#{$callerPos}** (`".self::formatNumber((float) $callerScore).' pts`) — outside the Top '.self::MAX_ENTRIES.'.';
            } else {
                $page = intdiv($callerPos - 1, self::PER_PAGE);
            }
        }

        $page = max(0, min($page, $pages - 1));

        return resolve($this->render(
            $servers,
            $srvIdx,
            $topEntries,
            count($entries),
            $page,
            $pages,
            $callerCkey,
            $callerPos,
            $callerScore,
            $notice,
            $invocation->source
        ));
    }

    /**
     * @param list<array{key: string, name: string}>   $servers
     * @param list<array{ckey: string, score: float}>  $topEntries
     */
    private function render(
        array $servers,
        int $srvIdx,
        array $topEntries,
        int $totalEntries,
        int $page,
        int $pages,
        ?string $callerCkey,
        ?int $callerPos,
        ?float $callerScore,
        ?string $notice,
        string $source,
    ): Reply {
        $controls = $source !== Invocation::SOURCE_SHARE;
        $srv = $servers[$srvIdx];
        $shownCount = count($topEntries);

        $subtitle = $shownCount === 0
            ? 'No rankings recorded yet'
            : "Top {$shownCount}".($totalEntries > $shownCount ? " of {$totalEntries}" : '').' players · Page '.($page + 1)." of {$pages}";
        $headerText = '## 🏆 Leaderboard · '.self::plain($srv['name'])."\n{$subtitle}";

        $container = Container::new()->setAccentColor(self::ACCENT);
        if ($controls) {
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($headerText))
                    ->setAccessory(
                        Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "r_{$srvIdx}_{$page}"))
                            ->setLabel('Refresh')
                    )
            );
        } else {
            $container->addComponent(TextDisplay::new($headerText));
        }

        $container->addComponent(Separator::new());

        if ($shownCount === 0) {
            $container->addComponent(TextDisplay::new('No players have earned medal points on **'.self::plain($srv['name']).'** yet.'));
        } else {
            $offset = $page * self::PER_PAGE;
            $slice = array_slice($topEntries, $offset, self::PER_PAGE);
            $rows = [];
            foreach ($slice as $i => $entry) {
                $rank = $offset + $i + 1;
                $badge = match ($rank) {
                    1 => '🥇',
                    2 => '🥈',
                    3 => '🥉',
                    default => "#{$rank}.",
                };
                $isCaller = $controls && $callerCkey !== null && strtolower($entry['ckey']) === $callerCkey;
                $ckeyLabel = '`'.self::safeCode($entry['ckey']).'`';
                $scoreLabel = self::formatNumber($entry['score']).' pts';
                $rows[] = $isCaller
                    ? "▸ {$badge} **{$ckeyLabel}** — **{$scoreLabel}**"
                    : "{$badge} {$ckeyLabel} — {$scoreLabel}";
            }
            $container->addComponent(TextDisplay::new(implode("\n", $rows)));
        }

        if ($controls && $notice !== null) {
            $container->addComponent(Separator::new())
                ->addComponent(TextDisplay::new('-# '.$notice));
        } elseif ($controls && $callerPos !== null && $callerScore !== null) {
            $container->addComponent(Separator::new())
                ->addComponent(TextDisplay::new("-# Your rank: #{$callerPos} · ".self::formatNumber($callerScore).' pts'));
        }

        $components = [$container];

        if ($controls) {
            if (count($servers) > 1) {
                $select = StringSelect::new(CustomId::pick(self::KEY, 'srv'))->setPlaceholder('Switch server');
                foreach (array_slice($servers, 0, Registry::MAX_OPTIONS) as $i => $item) {
                    $opt = SelectMenuOption::new(Reply::clip($item['name'], 90), "s_{$i}")
                        ->setDescription(Reply::clip($item['key'], 90));
                    if ($i === $srvIdx) {
                        $opt->setDefault(true);
                    }
                    $select->addOption($opt);
                }
                $components[] = ActionRow::new()->addComponent($select);
            }

            $row = ActionRow::new();
            if ($pages > 1) {
                $prev = max(0, $page - 1);
                $next = min($pages - 1, $page + 1);
                $row->addComponent(
                    Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "p_{$srvIdx}_{$prev}"))
                        ->setLabel('Previous')
                        ->setDisabled($page === 0)
                );
                $row->addComponent(
                    Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "p_{$srvIdx}_{$next}"))
                        ->setLabel('Next')
                        ->setDisabled($page >= $pages - 1)
                );
            }
            if ($shownCount > 0) {
                $row->addComponent(
                    Button::new(Button::STYLE_PRIMARY, CustomId::act(self::KEY, "me_{$srvIdx}"))
                        ->setLabel('Find my rank')
                );
            }
            $row->addComponent(
                Button::new(Button::STYLE_SECONDARY, CustomId::run(PlayerProfile::KEY))
                    ->setLabel('My profile')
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

    /**
     * @param  list<array{ckey: string, score: float|int}> $raw
     * @return list<array{ckey: string, score: float}>
     */
    private function normalizeEntries(array $raw): array
    {
        $entries = [];
        foreach ($raw as $row) {
            if (! is_array($row) || ! is_string($row['ckey'] ?? null) || ! is_numeric($row['score'] ?? null)) {
                continue;
            }
            $ckey = trim($row['ckey']);
            if ($ckey === '') {
                continue;
            }
            $entries[] = ['ckey' => $ckey, 'score' => (float) $row['score']];
        }
        usort($entries, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp($a['ckey'], $b['ckey']));

        return $entries;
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
