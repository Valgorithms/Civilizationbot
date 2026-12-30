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
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/civstaff panel`: stateless Components V2 staff operations dashboard.
 *
 * Replaces the restart-fragile `/staffpanel` listeners with CustomId routing and
 * adds explicit two-step confirmation cards before destructive server lifecycle,
 * map swap, or panic-bunker mutations.
 */
final class StaffPanel extends BaseAction
{
    public const KEY = 'panel';
    public const ACCENT = 0x5865f2;
    public const ACCENT_DANGER = 0xd83c3e;
    public const ACCENT_OK = 0x2ecc71;
    private const MAPS_PER_PAGE = 25;

    /** @var \Closure(): list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}> */
    private \Closure $servers;
    /** @var \Closure(): list<string> */
    private \Closure $maps;
    /** @var \Closure(): bool */
    private \Closure $panicBunker;
    /** @var \Closure(?Member): bool */
    private \Closure $canControl;
    /** @var \Closure(string, string): PromiseInterface */
    private \Closure $lifecycle;
    /** @var \Closure(string, string, string): PromiseInterface */
    private \Closure $mapSwap;
    /** @var \Closure(): bool */
    private \Closure $toggleBunker;
    /** @var \Closure(): PromiseInterface */
    private \Closure $refreshAdmins;
    /** @var \Closure(): PromiseInterface */
    private \Closure $syncBans;
    /** @var \Closure(): PromiseInterface */
    private \Closure $fixRoles;

    /**
     * @param array{
     *   servers: callable(): list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}>,
     *   maps: callable(): list<string>,
     *   panic_bunker: callable(): bool,
     *   can_control: callable(?Member): bool,
     *   lifecycle: callable(string, string): PromiseInterface,
     *   map_swap: callable(string, string, string): PromiseInterface,
     *   toggle_bunker: callable(): bool,
     *   refresh_admins: callable(): PromiseInterface,
     *   sync_bans: callable(): PromiseInterface,
     *   fix_roles: callable(): PromiseInterface,
     * } $ops
     */
    public function __construct(array $ops)
    {
        $this->servers = \Closure::fromCallable($ops['servers']);
        $this->maps = \Closure::fromCallable($ops['maps']);
        $this->panicBunker = \Closure::fromCallable($ops['panic_bunker']);
        $this->canControl = \Closure::fromCallable($ops['can_control']);
        $this->lifecycle = \Closure::fromCallable($ops['lifecycle']);
        $this->mapSwap = \Closure::fromCallable($ops['map_swap']);
        $this->toggleBunker = \Closure::fromCallable($ops['toggle_bunker']);
        $this->refreshAdmins = \Closure::fromCallable($ops['refresh_admins']);
        $this->syncBans = \Closure::fromCallable($ops['sync_bans']);
        $this->fixRoles = \Closure::fromCallable($ops['fix_roles']);
    }

    public function path(): array
    {
        return ['panel'];
    }

    public function category(): string
    {
        return 'Staff';
    }

    public function label(): string
    {
        return 'Staff panel';
    }

    public function description(): string
    {
        return 'Control game servers, swap maps, toggle panic bunker, and refresh lists';
    }

    public function tier(): Tier
    {
        return Tier::Admin;
    }

    public function run(Invocation $invocation): PromiseInterface
    {
        if (! in_array($invocation->source, [Invocation::SOURCE_SLASH, Invocation::SOURCE_HUB], true)) {
            return resolve(Reply::error('The staff panel is private. Use `/civstaff panel`.'));
        }

        $value = (string) ($invocation->arg('value') ?? '');
        $servers = ($this->servers)();

        // Server selection or dashboard refresh: s_<idx>
        if ($value === '' || preg_match('/^s_(\d+)$/D', $value, $m)) {
            $idx = isset($m[1]) ? (int) $m[1] : 0;

            return resolve($this->dashboard($servers, $idx, $invocation->member));
        }

        // Map picker view: m_<srvIdx>_<page>
        if (preg_match('/^m_(\d+)_(\d+)$/D', $value, $m)) {
            return resolve($this->mapPicker($servers, (int) $m[1], (int) $m[2], $invocation->member));
        }

        // Map selection -> confirmation card: mp_<srvIdx>_<mapIdx>
        if (preg_match('/^mp_(\d+)_(\d+)$/D', $value, $m)) {
            return resolve($this->confirmMapSwap($servers, (int) $m[1], (int) $m[2], $invocation->member));
        }

        // Execute confirmed map swap: xm_<srvIdx>_<mapIdx>
        if (preg_match('/^xm_(\d+)_(\d+)$/D', $value, $m)) {
            return $this->executeMapSwap($servers, (int) $m[1], (int) $m[2], $invocation);
        }

        // Destructive / lifecycle confirmation prompt (no side effects): c_<op>_<srvIdx>
        if (preg_match('/^c_(host|restart|kill|bunker)_(\d+)$/D', $value, $m)) {
            return resolve($this->confirmAction($servers, $m[1], (int) $m[2], $invocation->member));
        }

        // Execute confirmed lifecycle / bunker action: x_<op>_<srvIdx>
        if (preg_match('/^x_(host|restart|kill|bunker)_(\d+)$/D', $value, $m)) {
            return $this->executeAction($servers, $m[1], (int) $m[2], $invocation->member);
        }

        // Safe operational refreshes: o_<op>_<srvIdx>
        if (preg_match('/^o_(admins|bans|roles)_(\d+)$/D', $value, $m)) {
            return $this->executeMaintenance($servers, $m[1], (int) $m[2], $invocation->member);
        }

        return resolve($this->dashboard($servers, 0, $invocation->member));
    }

    /** @param list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}> $servers */
    private function dashboard(array $servers, int $idx, ?Member $member, ?string $notice = null, ?int $accent = null): Reply
    {
        $canControl = ($this->canControl)($member);
        $bunker = ($this->panicBunker)();

        if ($servers === []) {
            $container = Container::new()->setAccentColor($accent ?? self::ACCENT)
                ->addComponent(TextDisplay::new("## Staff Control\nNo game servers are enabled on this bot."));
            if ($notice !== null) {
                $container->addComponent(Separator::new())->addComponent(TextDisplay::new($notice));
            }
            $container->addComponent(Separator::new())
                ->addComponent(TextDisplay::new('**Panic Bunker:** '.($bunker ? '🛡️ Enabled' : 'Off')));

            $row = ActionRow::new()
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'o_admins_0'))->setLabel('Update admins'))
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'o_bans_0'))->setLabel('Sync bans'))
                ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'o_roles_0'))->setLabel('Fix roles'));
            if ($canControl) {
                $row->addComponent(Button::new($bunker ? Button::STYLE_DANGER : Button::STYLE_SECONDARY, CustomId::act(self::KEY, 'c_bunker_0'))->setLabel($bunker ? 'Disable bunker' : 'Enable bunker'));
            }

            return Reply::v2([$container, $row]);
        }

        $idx = max(0, min($idx, count($servers) - 1));
        $srv = $servers[$idx];
        $dot = match ($srv['status']) {
            'Online' => '🟢',
            'Offline' => '⚫',
            default => '⚪',
        };
        $playersLabel = $srv['players'].' '.($srv['players'] === 1 ? 'player' : 'players');
        $header = "## Staff Control · {$srv['name']}\n{$dot} **{$srv['status']}** · {$playersLabel} · Host: {$srv['host']}";

        $container = Container::new()->setAccentColor($accent ?? self::ACCENT)
            ->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new($header))
                    ->setAccessory(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "s_{$idx}"))->setLabel('Refresh'))
            );

        if ($notice !== null) {
            $container->addComponent(Separator::new())->addComponent(TextDisplay::new($notice));
        }

        $container->addComponent(Separator::new())
            ->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new("**Maps & Maintenance**\nSwap the active map or refresh synced Discord/server lists."))
                    ->setAccessory(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_{$idx}_0"))->setLabel('Swap map')->setDisabled(! $canControl))
            );

        $bunkerText = $bunker ? '🛡️ **Enabled** (unverified players blocked)' : 'Off';
        $container->addComponent(Separator::new())
            ->addComponent(TextDisplay::new("**Server Lifecycle & Protection**\nPanic Bunker: {$bunkerText}\n-# Lifecycle and protection changes ask for confirmation before running."));

        $components = [$container];

        if (count($servers) > 1) {
            $select = StringSelect::new(CustomId::pick(self::KEY, 'srv'))->setPlaceholder('Switch server');
            foreach (array_slice($servers, 0, Registry::MAX_OPTIONS) as $i => $item) {
                $opt = SelectMenuOption::new(Reply::clip($item['name'], 90), "s_{$i}")
                    ->setDescription("{$item['status']} · {$item['players']} online");
                if ($i === $idx) {
                    $opt->setDefault(true);
                }
                $select->addOption($opt);
            }
            $components[] = ActionRow::new()->addComponent($select);
        }

        if ($canControl) {
            $components[] = ActionRow::new()
                ->addComponent(Button::new(Button::STYLE_SUCCESS, CustomId::act(self::KEY, "c_host_{$idx}"))->setLabel('Start'))
                ->addComponent(Button::new(Button::STYLE_PRIMARY, CustomId::act(self::KEY, "c_restart_{$idx}"))->setLabel('Restart'))
                ->addComponent(Button::new(Button::STYLE_DANGER, CustomId::act(self::KEY, "c_kill_{$idx}"))->setLabel('Stop / Kill'))
                ->addComponent(Button::new($bunker ? Button::STYLE_DANGER : Button::STYLE_SECONDARY, CustomId::act(self::KEY, "c_bunker_{$idx}"))->setLabel($bunker ? 'Disable bunker' : 'Enable bunker'));
        }

        $components[] = ActionRow::new()
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "o_admins_{$idx}"))->setLabel('Update admins'))
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "o_bans_{$idx}"))->setLabel('Sync bans'))
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "o_roles_{$idx}"))->setLabel('Fix roles'))
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::run(ServerStatus::KEY))->setLabel('Server status'));

        return Reply::v2($components);
    }

    /** @param list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}> $servers */
    private function confirmAction(array $servers, string $op, int $idx, ?Member $member): Reply
    {
        if (! ($this->canControl)($member)) {
            return Reply::error('You need an Admin, Ambassador, or Chief Technical Officer role for server lifecycle actions.');
        }

        $srv = $servers[$idx] ?? null;
        if ($op !== 'bunker' && $srv === null) {
            return Reply::error('That server is no longer available.');
        }

        $bunker = ($this->panicBunker)();
        [$title, $detail, $confirmLabel] = match ($op) {
            'host' => ["Confirm Start — {$srv['name']}", "This will start **{$srv['name']}** on the host.", 'Confirm Start'],
            'restart' => ["Confirm Restart — {$srv['name']}", "This will save and restart **{$srv['name']}**. Connected players may be briefly disconnected.", 'Confirm Restart'],
            'kill' => ["Confirm Stop / Kill — {$srv['name']}", "This will stop **{$srv['name']}** immediately and disconnect active players.", 'Confirm Stop'],
            'bunker' => [
                $bunker ? 'Confirm Disable Panic Bunker' : 'Confirm Enable Panic Bunker',
                $bunker
                    ? 'Disabling the panic bunker allows unverified BYOND accounts to join again.'
                    : 'Enabling the panic bunker will block unverified BYOND accounts from joining while admins are online.',
                $bunker ? 'Disable Bunker' : 'Enable Bunker',
            ],
        };

        $container = Container::new()->setAccentColor(self::ACCENT_DANGER)
            ->addComponent(TextDisplay::new("## ⚠️ {$title}\n{$detail}"));

        $row = ActionRow::new()
            ->addComponent(Button::new(Button::STYLE_DANGER, CustomId::act(self::KEY, "x_{$op}_{$idx}"))->setLabel($confirmLabel))
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "s_{$idx}"))->setLabel('Cancel'));

        return Reply::v2([$container, $row]);
    }

    /** @param list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}> $servers */
    private function executeAction(array $servers, string $op, int $idx, ?Member $member): PromiseInterface
    {
        if (! ($this->canControl)($member)) {
            return resolve(Reply::error('You no longer have permission for server lifecycle actions.'));
        }

        if ($op === 'bunker') {
            $nowOn = ($this->toggleBunker)();
            $msg = $nowOn ? '🛡️ Panic bunker is now **enabled**.' : '✅ Panic bunker is now **disabled**.';

            return resolve($this->dashboard(($this->servers)(), $idx, $member, $msg, self::ACCENT_OK));
        }

        $srv = $servers[$idx] ?? null;
        if ($srv === null) {
            return resolve(Reply::error('That server is no longer available.'));
        }

        $method = match ($op) {
            'host' => 'Host',
            'restart' => 'Restart',
            'kill' => 'Kill',
        };
        $prefix = CustomId::activePrefix();

        return resolve(null)->then(fn () => ($this->lifecycle)($srv['key'], $method))->then(
            function ($result) use ($srv, $method, $idx, $member, $prefix): Reply {
                if (is_array($result) && ($result['outcome'] ?? null) === 'accepted') {
                    $status = "Started — working in the background. Use `{$srv['key']}hoststatus` to check progress.";
                } elseif (is_array($result) && ($result['accepted'] ?? false) === true) {
                    $status = 'Scheduled. Check server status in a moment to confirm.';
                } elseif (is_array($result) && ($result['outcome'] ?? null) === 'complete') {
                    $status = ($result['ready'] ?? false) === true ? 'Done — server is ready.' : 'Done.';
                } else {
                    $status = 'Request sent. Check server status in a moment to confirm.';
                }

                return CustomId::withPrefix($prefix, fn () => $this->dashboard(($this->servers)(), $idx, $member, "✅ `{$method}` for **{$srv['name']}**: {$status}", self::ACCENT_OK));
            },
            function (\Throwable $error) use ($srv, $method, $idx, $member, $prefix): Reply {
                if ($srv['gaia'] && str_starts_with($error->getMessage(), 'Refused: ')) {
                    $msg = "⚠️ `{$method}` not started: ".mb_substr($error->getMessage(), 0, 300);
                } else {
                    $msg = "⚠️ `{$method}` failed or timed out — outcome is unknown. Check server status and reconcile any pending supervisor operation before retrying.";
                }

                return CustomId::withPrefix($prefix, fn () => $this->dashboard(($this->servers)(), $idx, $member, $msg, self::ACCENT_DANGER));
            }
        );
    }

    /** @param list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}> $servers */
    private function mapPicker(array $servers, int $idx, int $page, ?Member $member): Reply
    {
        if (! ($this->canControl)($member)) {
            return Reply::error('You need an Admin, Ambassador, or Chief Technical Officer role to swap maps.');
        }
        $srv = $servers[$idx] ?? null;
        if ($srv === null) {
            return Reply::error('That server is no longer available.');
        }
        $maps = ($this->maps)();
        if ($maps === []) {
            return $this->dashboard($servers, $idx, $member, '⚠️ No map list is available on disk.', self::ACCENT_DANGER);
        }

        $pages = max(1, (int) ceil(count($maps) / self::MAPS_PER_PAGE));
        $page = max(0, min($page, $pages - 1));
        $offset = $page * self::MAPS_PER_PAGE;
        $slice = array_slice($maps, $offset, self::MAPS_PER_PAGE, true);

        $container = Container::new()->setAccentColor(self::ACCENT)
            ->addComponent(TextDisplay::new("## 🗺️ Swap Map · {$srv['name']}\nChoose a map below (page ".($page + 1)." of {$pages}). You'll be asked to confirm before swapping."));

        $select = StringSelect::new(CustomId::pick(self::KEY, 'map'))->setPlaceholder('Pick a map…');
        foreach ($slice as $mapIdx => $mapName) {
            $select->addOption(SelectMenuOption::new(Reply::clip($mapName, 90), "mp_{$idx}_{$mapIdx}"));
        }

        $nav = ActionRow::new()->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "s_{$idx}"))->setLabel('Back'));
        if ($pages > 1) {
            $nav->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_{$idx}_".max(0, $page - 1)))->setLabel('Previous')->setDisabled($page === 0));
            $nav->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_{$idx}_".min($pages - 1, $page + 1)))->setLabel('Next')->setDisabled($page >= $pages - 1));
        }

        return Reply::v2([$container, ActionRow::new()->addComponent($select), $nav]);
    }

    /** @param list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}> $servers */
    private function confirmMapSwap(array $servers, int $idx, int $mapIdx, ?Member $member): Reply
    {
        if (! ($this->canControl)($member)) {
            return Reply::error('You need an Admin, Ambassador, or Chief Technical Officer role to swap maps.');
        }
        $srv = $servers[$idx] ?? null;
        $maps = ($this->maps)();
        $mapName = $maps[$mapIdx] ?? null;
        if ($srv === null || $mapName === null) {
            return Reply::error('That server or map choice is no longer available.');
        }

        $container = Container::new()->setAccentColor(self::ACCENT_DANGER)
            ->addComponent(TextDisplay::new("## ⚠️ Confirm Map Swap — {$srv['name']}\nSwap **{$srv['name']}** to **`{$mapName}`**? This triggers a map rotation on the server."));
        $row = ActionRow::new()
            ->addComponent(Button::new(Button::STYLE_DANGER, CustomId::act(self::KEY, "xm_{$idx}_{$mapIdx}"))->setLabel('Confirm Map Swap'))
            ->addComponent(Button::new(Button::STYLE_SECONDARY, CustomId::act(self::KEY, "m_{$idx}_0"))->setLabel('Back'));

        return Reply::v2([$container, $row]);
    }

    /** @param list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}> $servers */
    private function executeMapSwap(array $servers, int $idx, int $mapIdx, Invocation $invocation): PromiseInterface
    {
        if (! ($this->canControl)($invocation->member)) {
            return resolve(Reply::error('You no longer have permission to swap maps.'));
        }
        $srv = $servers[$idx] ?? null;
        $maps = ($this->maps)();
        $mapName = $maps[$mapIdx] ?? null;
        if ($srv === null || $mapName === null) {
            return resolve(Reply::error('That server or map choice is no longer available.'));
        }

        $actor = (string) ($invocation->member?->user?->username ?? $invocation->userId);
        $prefix = CustomId::activePrefix();

        return resolve(null)->then(fn () => ($this->mapSwap)($srv['key'], $mapName, $actor))->then(
            fn () => CustomId::withPrefix($prefix, fn () => $this->dashboard(($this->servers)(), $idx, $invocation->member, "✅ Map swap to **`{$mapName}`** scheduled for **{$srv['name']}**.", self::ACCENT_OK)),
            fn (\Throwable $e) => CustomId::withPrefix($prefix, fn () => $this->dashboard(($this->servers)(), $idx, $invocation->member, "⚠️ Map swap failed: ".mb_substr($e->getMessage(), 0, 250), self::ACCENT_DANGER))
        );
    }

    /** @param list<array{key: string, name: string, status: string, host: string, players: int, gaia: bool}> $servers */
    private function executeMaintenance(array $servers, string $op, int $idx, ?Member $member): PromiseInterface
    {
        $work = match ($op) {
            'admins' => [$this->refreshAdmins, 'Admin lists updated.', 'Admin list update failed — some servers may still have updated.'],
            'bans' => [$this->syncBans, 'Ban sync triggered across enabled servers.', 'Ban sync failed.'],
            'roles' => [$this->fixRoles, 'Role resync queued.', 'Role resync failed.'],
        };
        $prefix = CustomId::activePrefix();

        return resolve(null)->then(fn () => ($work[0])())->then(
            fn () => CustomId::withPrefix($prefix, fn () => $this->dashboard(($this->servers)(), $idx, $member, '✅ '.$work[1], self::ACCENT_OK)),
            fn (\Throwable $e) => CustomId::withPrefix($prefix, fn () => $this->dashboard(($this->servers)(), $idx, $member, '⚠️ '.$work[2], self::ACCENT_DANGER))
        );
    }
}
