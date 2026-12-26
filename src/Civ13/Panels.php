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

use Discord\Builders\Components\ActionRow;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\Label;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\StringSelect;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\Components\TextInput;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use Discord\Parts\Interactions\Command\Command;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\Permissions\RolePermission;
use Discord\Parts\User\Member;
use Discord\Repository\Interaction\GlobalCommandRepository;
use Monolog\Logger;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * `/staffpanel` and `/playerpanel` — Components V2 dashboards that put the
 * commonly-used bot actions one click away instead of behind a dozen slash
 * commands. Both replies are ephemeral; every button re-checks permission on
 * click, so a panel left open in scrollback can't be used by someone who
 * shouldn't.
 *
 * Staff: host / restart / kill each game server, panic bunker, ban & admin list
 * refreshes, log cleanup, `git pull` / `composer update`.
 * Player: verification status + a "Verify" modal, role resync, personal rank and
 * ban lookup, live server status, campaign faction join.
 *
 * @since 1.0.0
 */
final class Panels
{
    public Civ13 $civ13;

    public Discord $discord;

    public Logger $logger;

    private bool $setup = false;

    public function __construct(Civ13 &$civ13)
    {
        $this->civ13 = &$civ13;
        $this->discord = &$civ13->discord;
        $this->logger = &$civ13->logger;

        $fn = function (): void {
            $this->registerCommands();
            $this->registerListeners();
        };
        $this->civ13->ready ? $fn() : $this->discord->once('init', $fn);
    }

    // --- command registration ------------------------------------------

    /** Saves one panel command, with registration debug lines. */
    private function registered(GlobalCommandRepository $commands, Command $command): PromiseInterface
    {
        return \Civ13\Command\RegistrationLog::track($this->logger, 'global', ['name' => $command->name, 'type' => $command->type, 'id' => $command->id], fn () => $commands->save($command))
            ->then(null, fn (\Throwable $e) => null);
    }

    private function registerCommands(): void
    {
        if ($this->setup) {
            return;
        }
        $this->setup = true;

        $this->discord->application->commands->freshen()->then(function (GlobalCommandRepository $commands): void {
            if ($this->civ13->verifier->readOnly && !$commands->get('name', 'refreshverification')) {
                $this->registered($commands, new Command($this->discord, [
                    'name' => 'refreshverification', 'description' => 'Refresh Desktop verification from the primary hosted bot.',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                ]));
            }
            // Deprecated: replaced by stateless `/civstaff panel` and `/civ menu`.
            foreach (['staffpanel', 'playerpanel'] as $legacy) {
                if ($command = $commands->get('name', $legacy)) {
                    $commands->delete($command);
                }
            }
        }, fn (\Throwable $e) => $this->logger->error('[panels] command registration: '.$e->getMessage()));
    }

    private function registerListeners(): void
    {
        if ($this->civ13->verifier->readOnly) {
            $this->discord->listenCommand('refreshverification', function (Interaction $i): PromiseInterface {
                if ($i->guild_id !== $this->civ13->civ13_guild_id || !$this->isStaff($i->member)) { return $this->deny($i); }
                return $i->acknowledgeWithResponse(true)->then(function () use ($i): PromiseInterface {
                    // Recheck staff at execution, after the asynchronous acknowledgement.
                    if (!$this->isStaff($i->member)) { return $i->updateOriginalResponse($this->plain('You no longer have permission.')); }
                    return $this->civ13->verifier->refreshHosted()->then(function (array $status) use ($i): PromiseInterface {
                    $message = ($status['available'] ? 'Hosted verification refreshed.' : 'Could not refresh the verification list right now; access checks are paused until it reconnects.')
                        .' Last successful refresh: '.($status['last_success_utc'] ?? 'never')
                        .'; records: '.($status['records'] ?? 'unavailable')
                        .($status['coalesced'] ? '; shared recent/in-progress refresh (10-second limit).' : '');
                    return $i->updateOriginalResponse($this->plain($message));
                    });
                });
            });
        }
        $this->discord->listenCommand('staffpanel', function (Interaction $i): PromiseInterface {
            if (! $this->isStaff($i->member)) {
                return $i->respondWithMessage($this->plain('You need a staff role or `Moderate Members` to open this.'), true);
            }

            return $i->respondWithMessage($this->staffPanel(), true);
        });

        $this->discord->listenCommand('playerpanel', fn (Interaction $i): PromiseInterface => $i->respondWithMessage($this->playerPanel($i->member), true));
    }

    // --- staff panel -------------------------------------------------

    private function staffPanel(): MessageBuilder
    {
        $servers = $this->civ13->enabled_gameservers;
        $components = [
            TextDisplay::new("## 🛠️ Staff Panel\nPanic bunker: **".($this->civ13->panic_bunker ? 'ON' : 'off').'** · '
                .count($servers).' game server(s) · '.count($this->civ13->verifier->getVerified()).' verified'),
            Separator::new(),
        ];

        foreach ($servers as $key => $server) {
            $components[] = TextDisplay::new("**{$server->name}** · `{$key}` · <byond://{$server->ip}:{$server->port}>");
            $components[] = ActionRow::new()->addComponents([
                $this->staffButton(Button::success(), '▶️ Host', "sp_host_{$key}", fn (Interaction $i) => $this->serverAction($i, $key, 'Host')),
                $this->staffButton(Button::primary(), '⟳ Restart', "sp_restart_{$key}", fn (Interaction $i) => $this->serverAction($i, $key, 'Restart')),
                $this->staffButton(Button::danger(), '⏹️ Kill', "sp_kill_{$key}", fn (Interaction $i) => $this->serverAction($i, $key, 'Kill')),
                $this->staffButton(Button::secondary(), '🗺️ Map', "sp_map_{$key}", fn (Interaction $i) => $this->promptMapSwap($i, $key)),
                $this->staffButton(Button::secondary(), '📊 Status', "sp_status_{$key}", fn (Interaction $i) => $this->isStaff($i->member)
                    ? $i->respondWithMessage($this->civ13->createServerstatusCard(), true)
                    : $this->deny($i)),
            ]);
        }

        $components[] = Separator::new();
        $components[] = ActionRow::new()->addComponents([
            $this->staffButton(Button::danger(), '🚨 Panic Bunker', 'sp_panic', function (Interaction $i) {
                $this->civ13->panic_bunker = ! $this->civ13->panic_bunker;

                return $i->updateMessage($this->staffPanel());
            }),
            $this->staffButton(Button::secondary(), '📋 Update Bans', 'sp_bans', fn (Interaction $i) => $this->bg($i, function () {
                foreach ($this->civ13->enabled_gameservers as $s) {
                    $s->updateBanCache();
                }
            }, 'Ban cache refresh queued.')),
            $this->staffButton(Button::secondary(), '👮 Update Admins', 'sp_admins', fn (Interaction $i) => $this->updateAdmins($i)),
            $this->staffButton(Button::secondary(), '🧹 Cleanup Logs', 'sp_logs', fn (Interaction $i) => $this->bg($i, function () {
                foreach ($this->civ13->enabled_gameservers as $s) {
                    $s->cleanupLogs();
                }
            }, 'Log cleanup queued.')),
            $this->staffButton(Button::primary(), '↻ Refresh', 'sp_refresh', fn (Interaction $i) => $i->updateMessage($this->staffPanel())),
        ]);
        if (OSFunctions::legacyShellAvailable()) {
            $components[] = ActionRow::new()->addComponents([
                $this->staffButton(Button::secondary(), '⬇️ Git Pull', 'sp_pull', fn (Interaction $i) => $this->bg($i, fn () => OSFunctions::execInBackground('git pull'), 'Pulling latest code…')),
                $this->staffButton(Button::secondary(), '📦 Composer Update', 'sp_composer', fn (Interaction $i) => $this->bg($i, fn () => OSFunctions::execInBackground('composer update'), 'Updating dependencies…')),
            ]);
        }
        $components[] = Separator::new();
        $components[] = TextDisplay::new('-# Destructive actions run immediately. Every button re-checks your permission.');

        return $this->container($components);
    }

    /** Keep the private response open until the selected control settles. */
    private function serverAction(Interaction $i, string $key, string $method): PromiseInterface
    {
        // Starting, stopping and restarting a server affects every player, so these need a role.
        if (! $this->hasServerRole($i->member)) {
            return $this->deny($i);
        }
        $server = $this->civ13->enabled_gameservers[$key] ?? null;
        if ($server === null) {
            return $i->respondWithMessage($this->plain("No enabled server `{$key}`."), true);
        }

        return $i->acknowledgeWithResponse(true)->then(function () use ($i, $server, $key, $method): PromiseInterface {
            return resolve(null)->then(fn () => $server->{$method}(null, true))->then(
                function ($result) use ($i, $server, $key, $method): PromiseInterface {
                    $this->logger->info("[panels] {$method} {$key} by {$i->user->id}");
                    if (is_array($result) && ($result['outcome'] ?? null) === 'accepted') {
                        $status = 'Started — working in the background. Use `'.$key.'hoststatus` to check progress.';
                    } elseif (is_array($result) && ($result['accepted'] ?? false) === true) {
                        $status = 'Scheduled. Check server status in a moment to confirm.';
                    } elseif (is_array($result) && ($result['outcome'] ?? null) === 'complete') {
                        $status = ($result['ready'] ?? false) === true ? 'Done — server is ready.' : 'Done.';
                    } else {
                        $status = 'Request sent. Check server status in a moment to confirm.';
                    }
                    return $i->updateOriginalResponse($this->plain("`{$method}` for **{$server->name}** (`{$key}`): {$status}"));
                },
                function (\Throwable $error) use ($i, $server, $method): PromiseInterface {
                    $this->logger->warning('[panels] '.$method.' failed: '.$error->getMessage());
                    if ($server->hasGaiaHost() && str_starts_with($error->getMessage(), 'Refused: ')) {
                        return $i->updateOriginalResponse($this->plain("`{$method}` not started: ".mb_substr($error->getMessage(), 0, 300)));
                    }
                    return $i->updateOriginalResponse($this->plain("`{$method}` failed or timed out — outcome is unknown. Check server status and reconcile any pending supervisor operation before retrying."));
                }
            );
        });
    }

    private function promptMapSwap(Interaction $i, string $key): PromiseInterface
    {
        if (! $this->isStaff($i->member)) {
            return $this->deny($i);
        }
        $maps = $this->readMaps();
        if ($maps === []) {
            return $i->respondWithMessage($this->plain('No map list is available on disk.'), true);
        }

        $select = StringSelect::new('sp_mappick_'.$key)
            ->setPlaceholder('Swap '.$key.' to…')
            ->setMaxValues(1)
            ->setListener(function (Interaction $si) use ($key): PromiseInterface {
                if (! $this->isStaff($si->member)) {
                    return $this->deny($si);
                }
                $server = $this->civ13->enabled_gameservers[$key] ?? null;
                $map = $si->data->values[0] ?? '';
                if ($server === null || $map === '') {
                    return $si->respondWithMessage($this->plain('Could not swap map.'), true);
                }
                return $si->acknowledgeWithResponse(true)->then(function () use ($si, $server, $map): PromiseInterface {
                    return resolve(null)->then(fn () => $server->MapSwap($map, (string) ($si->user->username ?? $si->user->id)))->then(
                        fn () => $si->updateOriginalResponse($this->plain(
                            "Map swap to `{$map}` scheduled on **{$server->name}**."
                        )),
                        function (\Throwable $error) use ($si): PromiseInterface {
                            $this->logger->warning('[panels] map swap failed: '.$error->getMessage());
                            return $si->updateOriginalResponse($this->plain('Map swap failed or timed out. Check server status before trying again.'));
                        }
                    );
                });
            }, $this->discord);

        foreach (array_slice($maps, 0, 25) as $map) {
            $select->addOption(\Discord\Builders\Components\Option::new($map, $map));
        }

        return $i->respondWithMessage($this->container([
            TextDisplay::new("Pick a map for **{$key}**:"),
            ActionRow::new()->addComponents([$select]),
        ]), true);
    }

    // --- player panel ----------------------------------------------

    private function playerPanel(Member $member): MessageBuilder
    {
        $item = $this->civ13->verifier->get('discord', $member->id);
        $ckey = $item['ss13'] ?? null;
        $status = $ckey !== null
            ? "You are verified as **{$ckey}**."
            : 'You are **not verified**. Use **Verify** to link your BYOND account.';
        $accent = $ckey !== null ? 0x2ecc71 : 0x5865f2;

        $verifyButton = Button::success('pp_verify')->setLabel('🔗 Verify')->setDisabled($ckey !== null)
            ->setListener(fn (Interaction $i) => $this->verifyModal($i), $this->discord);

        $row1 = ActionRow::new()->addComponents([
            Button::secondary('pp_roles')->setLabel('♻️ Refresh Roles')
                ->setListener(fn (Interaction $i) => $this->refreshRoles($i), $this->discord),
            Button::secondary('pp_rank')->setLabel('🎖️ My Rank')
                ->setListener(fn (Interaction $i) => $this->myRank($i), $this->discord),
            Button::secondary('pp_bans')->setLabel('🚫 My Bans')
                ->setListener(fn (Interaction $i) => $this->myBans($i), $this->discord),
            Button::secondary('pp_status')->setLabel('📊 Server Status')
                ->setListener(fn (Interaction $i) => $i->respondWithMessage($this->civ13->createServerstatusCard(), true), $this->discord),
        ]);
        $row2 = ActionRow::new()->addComponents([
            Button::primary('pp_campaign')->setLabel('⚔️ Join Campaign')
                ->setListener(fn (Interaction $i) => $this->joinCampaign($i), $this->discord),
            Button::secondary('pp_help')->setLabel('❓ Help')
                ->setListener(fn (Interaction $i) => $i->respondWithMessage($this->plain($this->civ13->messageServiceManager->generateHelp($i->member->roles)), true), $this->discord),
        ]);

        return $this->container([
            Section::new()
                ->addComponent(TextDisplay::new("## 🎮 Player Panel\n{$status}"))
                ->setAccessory($verifyButton),
            Separator::new(),
            $row1,
            $row2,
        ], $accent);
    }

    private function verifyModal(Interaction $i): PromiseInterface
    {
        if ($this->civ13->verifier->get('discord', $i->member->id)) {
            return $i->respondWithMessage($this->plain('You are already verified.'), true);
        }

        return $i->showModal('Verify your BYOND account', 'pp_verify_modal', [
            Label::new(
                'BYOND username (ckey)',
                TextInput::new(null, TextInput::STYLE_SHORT, 'ckey')
                    ->setMinLength(2)
                    ->setMaxLength(32)
                    ->setPlaceholder('e.g. johndoe')
                    ->setRequired(true),
                'Enter your exact BYOND key (letters and numbers, no spaces).'
            ),
        ], function (Interaction $si): PromiseInterface {
            $ckey = Civ13::sanitizeInput((string) $this->modalValue($si, 'ckey'));
            if ($ckey === '') {
                return $si->respondWithMessage($this->plain('That does not look like a ckey.'), true);
            }
            if (isset($this->civ13->softbanned[$si->member->id]) || isset($this->civ13->softbanned[$ckey])) {
                return $si->respondWithMessage($this->plain('This account is under investigation.'), true);
            }

            return $si->respondWithMessage($this->plain($this->civ13->verifier->process($ckey, $si->member->id, $si->member)), true);
        });
    }

    private function refreshRoles(Interaction $i): PromiseInterface
    {
        if (! $this->civ13->canWriteDiscordRoles()) {
            return $i->respondWithMessage($this->plain(Civ13::DISCORD_ROLE_AUTHORITY_MESSAGE), true);
        }

        $item = $this->civ13->verifier->get('discord', $i->member->id);
        if (! $item) {
            return $i->respondWithMessage($this->plain('You are not verified, so there are no roles to sync.'), true);
        }
        $i->member->roles->has($this->civ13->role_ids['Verified'])
            ? resolve(null)
            : $this->civ13->addRoles($i->member, $this->civ13->role_ids['Verified']);

        return $i->respondWithMessage($this->plain("Re-synced your roles from ckey **{$item['ss13']}**."), true);
    }

    private function myRank(Interaction $i): PromiseInterface
    {
        $ckey = $this->civ13->verifier->get('discord', $i->member->id)['ss13'] ?? null;
        if ($ckey === null) {
            return $i->respondWithMessage($this->plain('You are not verified.'), true);
        }
        $server = $this->firstServer();
        if ($server === null) {
            return $i->respondWithMessage($this->plain('No game server is enabled.'), true);
        }

        return $i->respondWithMessage($this->plain($server->getRank($ckey) ?: "No rank recorded for `{$ckey}`."), true);
    }

    private function myBans(Interaction $i): PromiseInterface
    {
        $ckey = $this->civ13->verifier->get('discord', $i->member->id)['ss13'] ?? null;
        if ($ckey === null) {
            return $i->respondWithMessage($this->plain('You are not verified.'), true);
        }

        $hits = [];
        foreach ($this->civ13->enabled_gameservers as $key => $server) {
            if ($server->bancheck($ckey, true)) {
                $hits[] = $key;
            }
        }

        return $i->respondWithMessage($this->plain(
            $hits === []
                ? "No active bans found for **{$ckey}**."
                : "**{$ckey}** is banned on: `".implode('`, `', $hits).'`. Appeal in the ban-appeals channel.',
        ), true);
    }

    private function joinCampaign(Interaction $i): PromiseInterface
    {
        if (! $this->civ13->canWriteDiscordRoles()) {
            return $i->respondWithMessage($this->plain(Civ13::DISCORD_ROLE_AUTHORITY_MESSAGE), true);
        }

        if (! $this->civ13->verifier->getVerifiedItem($i->member->id)) {
            return $i->respondWithMessage($this->plain('You must verify first.'), true);
        }
        foreach ($i->member->roles as $role) {
            if (in_array($role->id, $this->civ13->faction_ids, true)) {
                return $i->respondWithMessage($this->plain('You are already in a faction.'), true);
            }
        }
        $counts = [];
        foreach ($this->civ13->faction_ids as $roleId) {
            $counts[$roleId] = $i->guild->members->filter(fn ($m) => $m->roles->has($roleId))->count();
        }
        if ($counts === []) {
            return $i->respondWithMessage($this->plain('No campaign factions are configured.'), true);
        }
        $lowest = array_keys($counts, min($counts), true);
        $chosen = $lowest[array_rand($lowest)];
        $this->civ13->addDiscordRole($i->member, $chosen);

        return $i->respondWithMessage($this->plain("You have joined <@&{$chosen}>."), true);
    }

    // --- helpers -------------------------------------------------

    private function hasServerRole(?Member $member): bool
    {
        if ($member === null) {
            return false;
        }
        foreach (['Admin', 'Chief Technical Officer', 'Ambassador'] as $roleName) {
            if (isset($this->civ13->role_ids[$roleName]) && $member->roles->has($this->civ13->role_ids[$roleName])) {
                return true;
            }
        }
        return false;
    }

    private function isStaff(?Member $member): bool
    {
        if ($member === null) {
            return false;
        }
        if ($this->hasServerRole($member)) {
            return true;
        }
        $perms = $member->getPermissions();

        return (bool) ($perms?->moderate_members || $perms?->administrator || $perms?->ban_members);
    }

    private function staffButton(Button $button, string $label, string $customId, callable $handler): Button
    {
        return $button->setCustomId($customId)->setLabel($label)->setListener(function (Interaction $i) use ($handler): PromiseInterface {
            return $this->isStaff($i->member) ? $handler($i) : $this->deny($i);
        }, $this->discord);
    }

    /** Keep the private interaction open until all selected replacements settle. */
    private function updateAdmins(Interaction $i): PromiseInterface
    {
        return $i->acknowledgeWithResponse(true)->then(function () use ($i): PromiseInterface {
            return resolve(null)->then(fn () => $this->civ13->adminlistUpdate())->then(
                fn () => $i->updateOriginalResponse($this->plain('Admin lists updated.')),
                function (\Throwable $error) use ($i): PromiseInterface {
                    $this->logger->warning('[panels] admin list refresh failed: '.$error->getMessage());
                    return $i->updateOriginalResponse($this->plain('Admin list update failed — some servers may still have updated.'));
                }
            );
        });
    }

    /** Fire a side-effect on the loop and answer immediately. */
    private function bg(Interaction $i, callable $work, string $message): PromiseInterface
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->warning('[panels] background action failed: '.$e->getMessage());

            return $i->respondWithMessage($this->plain("That didn't run: {$e->getMessage()}"), true);
        }

        return $i->respondWithMessage($this->plain($message), true);
    }

    private function deny(Interaction $i): PromiseInterface
    {
        return $i->respondWithMessage($this->plain('You no longer have permission for that.'), true);
    }

    private function firstServer(): ?GameServer
    {
        foreach ($this->civ13->enabled_gameservers as $server) {
            return $server;
        }

        return null;
    }

    /** @return list<string> */
    public static function parseMaps(string $raw): array
    {
        $maps = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '//')) {
                continue;
            }
            $tokens = preg_split('/\s+/', str_replace('"', '', $trimmed)) ?: [];
            if (str_starts_with($trimmed, '#define')) {
                if (isset($tokens[2]) && ($map = trim($tokens[2])) !== '' && ! str_starts_with($map, '//')) {
                    $maps[$map] = true;
                }
                continue;
            }
            if (count($tokens) === 1 && ($map = trim($tokens[0])) !== '') {
                $maps[$map] = true;
            }
        }

        return array_keys($maps);
    }

    /** @return list<string> */
    private function readMaps(): array
    {
        $path = (isset($this->civ13->gitdir) ? $this->civ13->gitdir : '').Civ13::maps;
        if (! is_file($path) || ! $raw = @file_get_contents($path)) {
            return [];
        }

        return self::parseMaps($raw);
    }

    private function modalValue(Interaction $i, string $customId): ?string
    {
        foreach ($i->data->components ?? [] as $row) {
            $children = ($row->component ?? null) ? [$row->component] : ($row->components ?? []);
            foreach ($children as $component) {
                if (($component->custom_id ?? null) === $customId) {
                    return isset($component->value) ? (string) $component->value : null;
                }
            }
        }

        return null;
    }

    /** @param list<mixed> $components */
    private function container(array $components, ?int $accent = null): MessageBuilder
    {
        $container = Container::new();
        if ($accent !== null) {
            $container->setAccentColor($accent);
        }

        return Civ13::createBuilder(true)
            ->setIsComponentsV2Flag(true)
            ->addComponent($container->addComponents($components));
    }

    private function plain(string $text): MessageBuilder
    {
        return Civ13::createBuilder(true)->setContent($text);
    }
}
