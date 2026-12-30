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
use Discord\Builders\Components\Thumbnail;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civstaff player`: tabbed Components V2 moderation dossier with two-step
 * confirmation for parole, permit, and unban actions.
 */
final class StaffPlayer extends BaseAction
{
    public const KEY = 'player';
    public const ACCENT_CLEAN = 0x2ecc71;
    public const ACCENT_WARN = 0xf39c12;
    public const ACCENT_BANNED = 0xd83c3e;
    private const CENTCOM_INLINE_LIMIT = 3000;

    /** @var \Closure(string): ?array */
    private \Closure $inspect;
    /** @var \Closure(string): array */
    private \Closure $centcom;
    /** @var \Closure(string, string, bool): string */
    private \Closure $toggleParole;
    /** @var \Closure(string, bool): string */
    private \Closure $togglePermit;
    /** @var \Closure(string, string): PromiseInterface */
    private \Closure $unban;

    /**
     * @param array{
     *   inspect: callable(string): ?array,
     *   centcom: callable(string): array,
     *   toggle_parole: callable(string, string, bool): string,
     *   toggle_permit: callable(string, bool): string,
     *   unban: callable(string, string): PromiseInterface,
     * } $ops
     */
    public function __construct(array $ops)
    {
        $this->inspect = \Closure::fromCallable($ops['inspect']);
        $this->centcom = \Closure::fromCallable($ops['centcom']);
        $this->toggleParole = \Closure::fromCallable($ops['toggle_parole']);
        $this->togglePermit = \Closure::fromCallable($ops['toggle_permit']);
        $this->unban = \Closure::fromCallable($ops['unban']);
    }

    public function path(): array
    {
        return ['player'];
    }

    public function category(): string
    {
        return 'Staff';
    }

    public function label(): string
    {
        return 'Player dossier';
    }

    public function description(): string
    {
        return 'Inspect ckeys, bans, CentCom, rounds, and moderate a player';
    }

    public function tier(): Tier
    {
        return Tier::Admin;
    }

    public function params(): array
    {
        return [
            Param::string('query', 'BYOND ckey or Discord ID', true, 64),
        ];
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('The player dossier is private. Use `/civstaff player`.'));
        }

        $value = (string) ($invocation->arg('value') ?? '');

        // Tab switch: o|b|c|r|i _ <ckey>
        if (preg_match('/^([obcri])_([a-z0-9_-]{1,22})$/D', $value, $m)) {
            return resolve($this->renderQuery($m[2], $m[1]));
        }

        // Two-step confirmation prompts (zero side effects): cp|cm|cu _ <ckey>
        if (preg_match('/^c([pmu])_([a-z0-9_-]{1,21})$/D', $value, $m)) {
            return resolve($this->confirmModeration($m[2], $m[1]));
        }

        // Execute confirmed moderation action: xp|xm|xu _ <ckey>
        if (preg_match('/^x([pmu])_([a-z0-9_-]{1,21})$/D', $value, $m)) {
            return $this->executeModeration($m[2], $m[1], $invocation);
        }

        $query = trim((string) ($invocation->arg('query') ?? ''));
        if ($query === '') {
            return resolve(Reply::error('Specify a BYOND ckey or Discord ID to inspect.'));
        }

        return resolve($this->renderQuery($query, 'o'));
    }

    private function renderQuery(string $query, string $tab, ?string $notice = null): Reply
    {
        $info = ($this->inspect)($query);
        if ($info === null) {
            return Reply::error("No player records found for `{$query}`.");
        }

        return $this->dossierCard($info, $tab, $notice);
    }

    /** @param array<string, mixed> $info */
    private function dossierCard(array $info, string $tab, ?string $notice = null): Reply
    {
        $ckey = strtolower((string) ($info['ckey'] ?? ''));
        $banned = (bool) ($info['banned'] ?? false);
        $altbanned = (bool) ($info['altbanned'] ?? false);
        $paroled = (bool) ($info['paroled'] ?? false);
        $permitted = (bool) ($info['permitted'] ?? false);
        $verified = (bool) ($info['verified'] ?? false);
        $verifUnavailable = (bool) ($info['verification_unavailable'] ?? false);
        $bans = is_array($info['bans'] ?? null) ? $info['bans'] : [];
        $rounds = is_array($info['rounds'] ?? null) ? $info['rounds'] : [];
        $avatarUrl = is_string($info['avatar_url'] ?? null) ? trim($info['avatar_url']) : '';

        $accent = $banned
            ? self::ACCENT_BANNED
            : (($altbanned || $paroled) ? self::ACCENT_WARN : self::ACCENT_CLEAN);

        $badges = [];
        $badges[] = $verifUnavailable ? '⚠️ Verification unavailable' : ($verified ? '✅ Verified' : '❌ Unverified');
        if ($banned) {
            $badges[] = '🚫 Banned';
        } elseif ($altbanned) {
            $badges[] = '⚠️ Alt-banned';
        } else {
            $badges[] = '🟢 Clean';
        }
        if ($paroled) {
            $badges[] = '🟡 Paroled';
        }
        if ($permitted) {
            $badges[] = '🛂 Permitted';
        }

        $header = "## 👤 Player Dossier · `{$ckey}`\n".implode(' · ', $badges);
        $canTab = $ckey !== '' && CustomId::validValue("{$tab}_{$ckey}");
        $canMod = $ckey !== '' && CustomId::validValue("cp_{$ckey}");

        $container = Container::new()->setAccentColor($accent);
        if ($avatarUrl !== '' && preg_match('#^https?://#i', $avatarUrl)) {
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($header))
                    ->setAccessory(Thumbnail::new($avatarUrl)->setDescription("Discord avatar for {$ckey}"))
            );
        } elseif ($canTab) {
            $container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($header))
                    ->setAccessory(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "{$tab}_{$ckey}"))->setLabel('Refresh'))
            );
        } else {
            $container->addComponent(TextDisplay::new($header));
        }

        if ($notice !== null) {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($notice));
        }

        $container->addComponent(Separator::new());
        $fileAttachment = null;

        switch ($tab) {
            case 'b':
                $container->addComponent(TextDisplay::new($this->formatBansTab($bans)));
                break;
            case 'c':
                [$centcomText, $fileAttachment] = $this->formatCentcomTab($ckey);
                $container->addComponent(TextDisplay::new($centcomText));
                if ($fileAttachment !== null) {
                    $container->addComponent(File::new($fileAttachment['name']));
                }
                break;
            case 'r':
                $container->addComponent(TextDisplay::new($this->formatRoundsTab($ckey, $rounds)));
                break;
            case 'i':
                $container->addComponent(TextDisplay::new($this->formatIdsTab($info)));
                break;
            default:
                $container->addComponent(TextDisplay::new($this->formatOverviewTab($info)));
                break;
        }

        $components = [$container];

        if ($canTab) {
            $banCount = count($bans);
            $tabDefs = [
                'o' => 'Overview',
                'b' => $banCount > 0 ? "Bans ({$banCount})" : 'Bans',
                'c' => 'CentCom',
                'r' => 'Rounds',
                'i' => 'IDs',
            ];
            $tabRow = ActionRow::new();
            foreach ($tabDefs as $code => $label) {
                $tabRow->addComponent(
                    Button::new($tab === $code ? Button::STYLE_PRIMARY : Button::STYLE_SECONDARY, CustomId::act(self::KEY, "{$code}_{$ckey}"))
                        ->setLabel($label)
                );
            }
            $components[] = $tabRow;
        }

        if ($canMod) {
            $modRow = ActionRow::new()
                ->addComponent(
                    Button::new($paroled ? Button::STYLE_SECONDARY : Button::STYLE_PRIMARY, CustomId::act(self::KEY, "cp_{$ckey}"))
                        ->setLabel($paroled ? 'Release parole' : 'Parole')
                )
                ->addComponent(
                    Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "cm_{$ckey}"))
                        ->setLabel($permitted ? 'Revoke permit' : 'Permit')
                )
                ->addComponent(
                    Button::new(Button::STYLE_DANGER, CustomId::act(self::KEY, "cu_{$ckey}"))
                        ->setLabel('Unban')
                );
            $components[] = $modRow;
        } elseif (! $canTab) {
            $container->addComponent(TextDisplay::new('-# Ckey exceeds stateless button ID limits; re-run `/civstaff player` or use user context menus for actions.'));
        }

        $reply = Reply::v2($components);
        if ($fileAttachment !== null) {
            $reply = $reply->withFile($fileAttachment['name'], $fileAttachment['bytes']);
        }

        return $reply;
    }

    /** @param array<string, mixed> $info */
    private function formatOverviewTab(array $info): string
    {
        $ckey = (string) ($info['ckey'] ?? '');
        $ckeys = array_values(array_map('strval', (array) ($info['ckeys'] ?? [$ckey])));
        $ages = is_array($info['ages'] ?? null) ? $info['ages'] : [];
        if (isset($info['age']) && is_string($info['age']) && $info['age'] !== '' && ! isset($ages[$ckey])) {
            $ages[$ckey] = $info['age'];
        }
        $ckeyList = array_map(
            static fn (string $c): string => isset($ages[$c]) && $ages[$c] !== '' ? "`{$c}` ({$ages[$c]})" : "`{$c}`",
            $ckeys
        );

        $discords = array_values(array_filter(array_map('strval', (array) ($info['discords'] ?? []))));
        $discordText = $discords !== []
            ? implode(', ', array_map(static fn (string $id): string => "<@{$id}>", $discords))
            : 'None linked';

        $regions = array_values(array_filter(array_map('strval', (array) ($info['regions'] ?? []))));
        $regionsText = $regions !== [] ? implode(', ', $regions) : 'Unknown';

        $rounds = is_array($info['rounds'] ?? null) ? $info['rounds'] : [];
        $totalRounds = (int) array_sum(array_map('intval', $rounds));
        $banCount = is_array($info['bans'] ?? null) ? count($info['bans']) : 0;

        $verifiedText = ! empty($info['verification_unavailable'])
            ? 'Unknown (hosted verification unavailable)'
            : (! empty($info['verified']) ? 'Yes' : 'No');

        $lines = [
            '### 📋 Overview',
            '**Linked ckeys ('.count($ckeys).'):** '.Reply::clip(implode(', ', $ckeyList) ?: "`{$ckey}`", 900),
            '**Discord:** '.Reply::clip($discordText, 400),
            '**Status:** Verified: '.$verifiedText
                .' · Banned: '.(! empty($info['banned']) ? 'Yes' : 'No')
                .' · Alt-Banned: '.(! empty($info['altbanned']) ? 'Yes' : 'No')
                .' · Permitted: '.(! empty($info['permitted']) ? 'Yes' : 'No')
                .' · Paroled: '.(! empty($info['paroled']) ? 'Yes' : 'No'),
            '**Regions:** '.Reply::clip($regionsText, 200),
            '**Activity:** '.$totalRounds.' '.($totalRounds === 1 ? 'round' : 'rounds').' across '.count($rounds).' '.(count($rounds) === 1 ? 'server' : 'servers').' · '.$banCount.' active '.($banCount === 1 ? 'ban' : 'bans'),
        ];

        return implode("\n", $lines);
    }

    /** @param list<array{server: string, type: string, admin: string, date: string, duration: string, reason: string}> $bans */
    private function formatBansTab(array $bans): string
    {
        if ($bans === []) {
            return "### 🔨 Civ13 Bans\nNo active bans found across enabled Civ13 servers.";
        }

        $lines = ['### 🔨 Civ13 Bans ('.count($bans).')'];
        $budget = 2800;
        $shown = 0;
        foreach ($bans as $ban) {
            $server = trim((string) ($ban['server'] ?? 'Unknown'));
            $type = trim((string) ($ban['type'] ?? 'Ban'));
            $admin = trim((string) ($ban['admin'] ?? 'Unknown'));
            $date = trim((string) ($ban['date'] ?? ''));
            $duration = trim((string) ($ban['duration'] ?? ''));
            $reason = Reply::clip(trim((string) ($ban['reason'] ?? 'No reason recorded')), 220);
            $entry = "- **{$server}** · `{$type}` ({$duration}) by `{$admin}`".($date !== '' ? " on `{$date}`" : '')."\n  {$reason}";
            if ($budget - mb_strlen($entry) < 0) {
                break;
            }
            $lines[] = $entry;
            $budget -= mb_strlen($entry) + 1;
            $shown++;
        }
        if ($shown < count($bans)) {
            $lines[] = '-# …and '.(count($bans) - $shown).' more ban entries.';
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{0: string, 1: ?array{name: string, bytes: string}}
     */
    private function formatCentcomTab(string $ckey): array
    {
        $result = ($this->centcom)($ckey);
        $status = (string) ($result['status'] ?? 'error');
        $entries = is_array($result['entries'] ?? null) ? $result['entries'] : [];
        $raw = is_string($result['raw'] ?? null) ? $result['raw'] : null;

        if ($status === 'error') {
            return ["### 🌐 CentCom Bans\n⚠️ Unable to query CentCom (`centcom.melonmesa.com`) for `{$ckey}`.", null];
        }
        if ($status === 'empty' || $entries === []) {
            return ["### 🌐 CentCom Bans\n✅ No CentCom bans found for `{$ckey}`.", null];
        }

        $lines = ['### 🌐 CentCom Bans ('.count($entries).')'];
        $formattedAll = '';
        $shown = 0;
        foreach ($entries as $entry) {
            $server = trim((string) ($entry['server'] ?? 'Unknown'));
            $active = ! empty($entry['active']);
            $badge = $active ? '🔴 Active' : '⚪ Expired';
            $bannedOn = trim((string) ($entry['bannedOn'] ?? ''));
            $expires = trim((string) ($entry['expires'] ?? ''));
            $reason = Reply::clip(trim((string) ($entry['reason'] ?? 'No reason provided')), 220);
            $meta = array_filter([
                $bannedOn !== '' ? "Banned: `{$bannedOn}`" : null,
                $expires !== '' ? "Expires: `{$expires}`" : null,
            ]);
            $line = "- {$badge} · **{$server}**".($meta !== [] ? ' · '.implode(' · ', $meta) : '')."\n  {$reason}";
            $formattedAll .= $line."\n";
            if (mb_strlen(implode("\n", $lines)) + mb_strlen($line) + 1 <= self::CENTCOM_INLINE_LIMIT) {
                $lines[] = $line;
                $shown++;
            }
        }

        $attachment = null;
        $needsAttachment = mb_strlen($formattedAll) > self::CENTCOM_INLINE_LIMIT
            || ($raw !== null && mb_strlen($raw) > self::CENTCOM_INLINE_LIMIT);
        if ($shown < count($entries)) {
            $lines[] = '-# …and '.(count($entries) - $shown).' more CentCom entries.';
        }
        if ($needsAttachment) {
            $payload = $raw ?? (json_encode($entries, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '[]');
            $attachment = [
                'name' => ListAdmins::safeFilename($ckey, '_centcom.json'),
                'bytes' => $payload,
            ];
            $lines[] = '-# Full CentCom record attached as `'.$attachment['name'].'`.';
        }

        return [implode("\n", $lines), $attachment];
    }

    /** @param array<string, int> $rounds */
    private function formatRoundsTab(string $ckey, array $rounds): string
    {
        if ($rounds === []) {
            return "### 🕹️ Rounds\nNo recorded rounds found for `{$ckey}`.";
        }
        $lines = ['### 🕹️ Rounds'];
        $total = 0;
        foreach ($rounds as $server => $count) {
            $c = max(0, (int) $count);
            $total += $c;
            $lines[] = "- **{$server}**: {$c} ".($c === 1 ? 'round' : 'rounds');
        }
        $lines[] = "\n**Total:** {$total} ".($total === 1 ? 'round' : 'rounds');

        return Reply::clip(implode("\n", $lines), 2800);
    }

    /** @param array<string, mixed> $info */
    private function formatIdsTab(array $info): string
    {
        $ips = array_values(array_filter(array_map('strval', (array) ($info['ips'] ?? []))));
        $cids = array_values(array_filter(array_map('strval', (array) ($info['cids'] ?? []))));
        $regions = array_values(array_filter(array_map('strval', (array) ($info['regions'] ?? []))));

        $ipText = $ips !== [] ? implode(', ', array_map(static fn (string $ip): string => "`{$ip}`", $ips)) : 'None recorded';
        $cidText = $cids !== [] ? implode(', ', array_map(static fn (string $cid): string => "`{$cid}`", $cids)) : 'None recorded';
        $regText = $regions !== [] ? implode(', ', $regions) : 'Unknown';

        return implode("\n", [
            '### 🔍 Identifiers',
            '-# Ephemeral staff view — do not share IPs or CIDs in public channels.',
            '**Known IPs ('.count($ips).'):** '.Reply::clip($ipText, 1200),
            '**Known CIDs ('.count($cids).'):** '.Reply::clip($cidText, 1200),
            '**Regions:** '.Reply::clip($regText, 300),
        ]);
    }

    private function confirmModeration(string $ckey, string $op): Reply
    {
        $info = ($this->inspect)($ckey);
        if ($info === null) {
            return Reply::error("No player records found for `{$ckey}`.");
        }

        $paroled = (bool) ($info['paroled'] ?? false);
        $permitted = (bool) ($info['permitted'] ?? false);

        [$title, $detail, $confirmLabel, $style] = match ($op) {
            'p' => $paroled
                ? ["Confirm Release from Parole — `{$ckey}`", "Release `{$ckey}` from parole and remove the Paroled role if linked.", 'Release parole', Button::STYLE_PRIMARY]
                : ["Confirm Parole — `{$ckey}`", "Place `{$ckey}` on parole and apply the Paroled role if linked.", 'Place on parole', Button::STYLE_DANGER],
            'm' => $permitted
                ? ["Confirm Revoke Permit — `{$ckey}`", "Remove `{$ckey}` from the permitted bypass list.", 'Revoke permit', Button::STYLE_DANGER]
                : ["Confirm Permit — `{$ckey}`", "Allow `{$ckey}` to bypass BYOND account age and banned-alt restrictions.", 'Grant permit', Button::STYLE_PRIMARY],
            'u' => ["Confirm Unban — `{$ckey}`", "Queue an unban for `{$ckey}` across enabled Civ13 game servers.", 'Confirm Unban', Button::STYLE_DANGER],
            default => ["Confirm Action — `{$ckey}`", 'Confirm this moderation action.', 'Confirm', Button::STYLE_DANGER],
        };

        $container = Container::new()->setAccentColor(self::ACCENT_BANNED)
            ->addComponent(TextDisplay::new("## ⚠️ {$title}\n{$detail}"));

        $row = ActionRow::new()
            ->addComponent(Button::new($style, CustomId::act(self::KEY, "x{$op}_{$ckey}"))->setLabel($confirmLabel))
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "o_{$ckey}"))->setLabel('Cancel'));

        return Reply::v2([$container, $row]);
    }

    private function executeModeration(string $ckey, string $op, Invocation $invocation): PromiseInterface
    {
        $info = ($this->inspect)($ckey);
        if ($info === null) {
            return resolve(Reply::error("No player records found for `{$ckey}`."));
        }

        if ($op === 'p') {
            $enable = ! (bool) ($info['paroled'] ?? false);
            $msg = ($this->toggleParole)($ckey, $invocation->userId, $enable);

            return resolve($this->renderQuery($ckey, 'o', '✅ '.$msg));
        }

        if ($op === 'm') {
            $enable = ! (bool) ($info['permitted'] ?? false);
            $msg = ($this->togglePermit)($ckey, $enable);

            return resolve($this->renderQuery($ckey, 'o', '✅ '.$msg));
        }

        $staffName = (string) ($invocation->member?->user?->username ?? $invocation->userId);
        $prefix = CustomId::activePrefix();

        return resolve(null)->then(fn () => ($this->unban)($ckey, $staffName))->then(
            fn () => CustomId::withPrefix($prefix, fn () => $this->renderQuery($ckey, 'o', "✅ Unban queued for `{$ckey}` across enabled servers.")),
            fn (\Throwable $e) => CustomId::withPrefix($prefix, fn () => $this->renderQuery($ckey, 'o', '⚠️ Unban failed: '.Reply::clip($e->getMessage(), 250)))
        );
    }
}
