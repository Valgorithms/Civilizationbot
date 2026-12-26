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
use Civ13\Command\Reply;
use Civ13\Command\Tier;
use Civ13\MessageCommand\Commands\ListAdmins;
use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\File;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civstaff lists`: paginated Components V2 summary of admin, ban, and verified
 * counts with single-server file downloads (avoiding Discord's 10-attachment cap).
 */
final class StaffLists extends BaseAction
{
    public const KEY = 'lists';
    public const ACCENT = 0xf1c40f;
    public const PER_PAGE = 5;

    /** @var \Closure(): list<array{key: string, name: string, admins: ?string, bans: ?string}> */
    private \Closure $servers;
    /** @var \Closure(): int */
    private \Closure $verifiedCount;

    /**
     * @param array{
     *   servers: callable(): list<array{key: string, name: string, admins: ?string, bans: ?string}>,
     *   verified_count: callable(): int,
     * } $ops
     */
    public function __construct(array $ops)
    {
        $this->servers = \Closure::fromCallable($ops['servers']);
        $this->verifiedCount = \Closure::fromCallable($ops['verified_count']);
    }

    public function path(): array
    {
        return ['lists'];
    }

    public function category(): string
    {
        return 'Staff';
    }

    public function label(): string
    {
        return 'Server lists';
    }

    public function description(): string
    {
        return 'Inspect admin counts, ban counts, and download per-server files';
    }

    public function tier(): Tier
    {
        return Tier::Admin;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('Server lists are private. Use `/civstaff lists`.'));
        }

        $value = (string) ($invocation->arg('value') ?? '');
        $servers = ($this->servers)();

        // Single-server file download: da_<srvIdx>_<page> (admins) or db_<srvIdx>_<page> (bans)
        if (preg_match('/^d([ab])_(\d+)_(\d+)$/D', $value, $m)) {
            return resolve($this->downloadFile($servers, $m[1], (int) $m[2], (int) $m[3]));
        }

        // Paginated summary view: m_<a|b>_<page>
        if (preg_match('/^m_([ab])_(\d+)$/D', $value, $m)) {
            return resolve($this->summaryPage($servers, $m[1], (int) $m[2]));
        }

        return resolve($this->summaryPage($servers, 'a', 0));
    }

    /** @param list<array{key: string, name: string, admins: ?string, bans: ?string}> $servers */
    private function summaryPage(array $servers, string $mode, int $page): Reply
    {
        $verified = max(0, (int) ($this->verifiedCount)());
        $modeLabel = $mode === 'b' ? 'Bans' : 'Admins';

        if ($servers === []) {
            $container = Container::new()->setAccentColor(self::ACCENT)
                ->addComponent(TextDisplay::new("## 📋 Server Lists\nVerified players: **{$verified}**\n\nNo game servers are configured on this bot."));

            return Reply::v2([$container]);
        }

        $pages = max(1, (int) ceil(count($servers) / self::PER_PAGE));
        $page = max(0, min($page, $pages - 1));
        $offset = $page * self::PER_PAGE;
        $slice = array_slice($servers, $offset, self::PER_PAGE, true);

        $header = "## 📋 Server Lists · {$modeLabel}\nVerified players: **{$verified}** · Servers: **".count($servers).'**'
            .($pages > 1 ? ' · Page '.($page + 1)." of {$pages}" : '');

        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new($header))
            ->addComponent(Separator::new());

        foreach ($slice as $srvIdx => $srv) {
            $name = $srv['name'] !== '' ? $srv['name'] : $srv['key'];
            $adminCount = $srv['admins'] !== null ? self::countAdmins($srv['admins']) : null;
            $banCount = $srv['bans'] !== null ? self::countBans($srv['bans']) : null;

            $adminLabel = $adminCount !== null ? (string) $adminCount : 'N/A';
            $banLabel = $banCount !== null ? (string) $banCount : 'N/A';
            $available = $mode === 'b' ? $srv['bans'] !== null : $srv['admins'] !== null;

            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new("**{$name}**\nAdmins: **{$adminLabel}** · Bans: **{$banLabel}**"))
                    ->setAccessory(
                        Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "d{$mode}_{$srvIdx}_{$page}"))
                            ->setLabel($modeLabel)
                            ->setDisabled(! $available)
                    )
            );
        }

        $controls = ActionRow::new()
            ->addComponent(Button::new($mode === 'a' ? Button::STYLE_PRIMARY : Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_a_{$page}"))->setLabel('Admins'))
            ->addComponent(Button::new($mode === 'b' ? Button::STYLE_PRIMARY : Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_b_{$page}"))->setLabel('Bans'));
        if ($pages > 1) {
            $controls
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_{$mode}_".max(0, $page - 1)))->setLabel('Previous')->setDisabled($page === 0))
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_{$mode}_".min($pages - 1, $page + 1)))->setLabel('Next')->setDisabled($page >= $pages - 1));
        }

        return Reply::v2([$container, $controls]);
    }

    /** @param list<array{key: string, name: string, admins: ?string, bans: ?string}> $servers */
    private function downloadFile(array $servers, string $kind, int $srvIdx, int $page): Reply
    {
        $srv = $servers[$srvIdx] ?? null;
        if ($srv === null) {
            return Reply::error('That server is no longer available.');
        }

        $isBans = $kind === 'b';
        $content = $isBans ? $srv['bans'] : $srv['admins'];
        $name = $srv['name'] !== '' ? $srv['name'] : $srv['key'];
        if ($content === null) {
            return Reply::error('No '.($isBans ? 'ban' : 'admin')." list is available for **{$name}**.");
        }

        $suffix = $isBans ? '_bans.txt' : '_admins.txt';
        $safeFilename = ListAdmins::safeFilename($srv['key'] !== '' ? $srv['key'] : $name, $suffix);
        $count = $isBans ? self::countBans($content) : self::countAdmins($content);
        $noun = $isBans ? ($count === 1 ? 'ban' : 'bans') : ($count === 1 ? 'admin' : 'admins');

        $otherKind = $isBans ? 'a' : 'b';
        $otherLabel = $isBans ? 'Admins' : 'Bans';
        $otherAvailable = $isBans ? $srv['admins'] !== null : $srv['bans'] !== null;

        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new("## 📄 {$name} · ".($isBans ? 'Bans' : 'Admins')."\n**{$count}** {$noun} · File: `{$safeFilename}`"))
                    ->setAccessory(
                        Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "d{$otherKind}_{$srvIdx}_{$page}"))
                            ->setLabel($otherLabel)
                            ->setDisabled(! $otherAvailable)
                    )
            )
            ->addComponent(File::new($safeFilename));

        $nav = ActionRow::new()
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_{$kind}_{$page}"))->setLabel('Back to lists'));

        return Reply::v2([$container, $nav])->withFile($safeFilename, $content);
    }

    private static function countAdmins(string $raw): int
    {
        return count(array_filter(
            preg_split('/\r\n|\r|\n/', trim($raw)) ?: [],
            static fn (string $line): bool => ($trimmed = trim($line)) !== '' && ! str_starts_with($trimmed, '#')
        ));
    }

    private static function countBans(string $raw): int
    {
        return count(array_filter(
            preg_split('/\r\n|\r|\n/', trim($raw)) ?: [],
            static fn (string $line): bool => trim($line) !== ''
        ));
    }
}
