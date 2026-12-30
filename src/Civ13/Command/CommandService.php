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

namespace Civ13\Command;

use Discord\Parts\Channel\Message;
use Discord\Parts\Interactions\Interaction;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

/**
 * Wires the command registry into Discord: the `/civ` and `/civstaff` slash
 * commands, the `!civ`, `!civstaff` and `!menu` prefix commands, and the hub's
 * interaction router. Construction has no side effects; the attach methods do.
 */
final class CommandService
{
    public readonly Registry $registry;
    public readonly Gate $gate;
    public readonly Hub $hub;
    public readonly Router $router;
    public readonly PrefixParser $parser;
    private readonly ?LoggerInterface $logger;
    private readonly string $prefix;
    /** @var array<string, string> Game server key => name, for naming per-server older commands. */
    private readonly array $servers;
    private readonly \Closure $messages;
    /** @return list<string> Message-handler names the hub adds itself; never offered as older commands. */
    private function ownRoutes(): array
    {
        $routes = [$this->registry->playerRoot, $this->registry->playerRoot.' ', $this->registry->staffRoot.' '];
        if ($this->registry->playerRoot === Registry::ROOT) {
            $routes[] = 'menu';
        }
        $normalizedSymbol = ltrim(strtolower(trim($this->prefix)), '/!');
        if ($normalizedSymbol !== '' && $normalizedSymbol === $this->registry->playerRoot) {
            $routes[] = 'menu';
            foreach ($this->registry->all() as $action) {
                if ($action instanceof HubOnly) {
                    continue;
                }
                if ($this->registry->rootFor($action) === $this->registry->playerRoot) {
                    $head = $action->path()[0];
                    $routes[] = $head;
                    $routes[] = "$head ";
                }
            }
        }

        return array_values(array_unique($routes));
    }

    /**
     * @param callable(\Discord\Parts\User\Member, list<string>): bool $hasRank
     * @param list<Action>                                              $actions Extra actions beyond the built-in ones.
     * @param array{command_root?: string, staff_command_root?: string, status?: callable, lookup?: callable, prefix?: string, servers?: array<string, string>, messages?: callable, characters?: callable, web?: \Civ13\Character\WebProfiles, world?: callable, boards?: \Civ13\World\WorkBoards, ai?: \Civ13\World\AiJobs, pictures?: \Civ13\World\ViewPictures, notices?: \Civ13\World\Notices, mail?: \Civ13\World\Mail, help?: \Civ13\World\PlayerHelp, entry?: \Civ13\DiscordEntry, fortress?: \Civ13\World\FortressPlay} $services
     */
    public function __construct(callable $hasRank, array $services = [], array $actions = [], ?LoggerInterface $logger = null)
    {
        $this->logger = $logger;
        $this->prefix = (string) ($services['prefix'] ?? '!');
        $this->servers = array_map('strval', (array) ($services['servers'] ?? []));
        $this->messages = \Closure::fromCallable($services['messages'] ?? [self::class, 'hubMessage']);
        $commandRoot = is_string($services['command_root'] ?? null) && $services['command_root'] !== ''
            ? $services['command_root']
            : Registry::ROOT;
        $staffRoot = is_string($services['staff_command_root'] ?? null) && $services['staff_command_root'] !== ''
            ? $services['staff_command_root']
            : null;
        $this->registry = new Registry($commandRoot, $staffRoot);
        $this->gate = new Gate($hasRank);
        $this->hub = new Hub($this->registry, $this->gate);
        $this->router = new Router($this->registry, $this->hub, $this->gate, $logger);
        $this->parser = new PrefixParser($this->registry);
        $this->registry->add(
            new Actions\Menu($this->hub),
            new Actions\Help($this->registry, $this->gate, $services['prefix'] ?? '!'),
            new Actions\Ping(),
        );
        if (isset($services['status'])) {
            $this->registry->add(new Actions\ServerStatus($services['status'], isset($services['world']), isset($services['fortress'])));
        }
        if (isset($services['lookup'])) {
            $this->registry->add(new Actions\Whois($services['lookup']));
        }
        if (isset($services['characters'])) {
            $this->registry->add(new Actions\CharacterView($services['characters'], $services['web'] ?? null, isset($services['pictures']), isset($services['world'])));
        }
        if (isset($services['world'])) {
            $this->registry->add(
                new Actions\WorldOverview($services['world']),
                new Actions\WorldRegion($services['world'], $services['characters'] ?? null),
            );
        }
        if (isset($services['boards'])) {
            $this->registry->add(
                new Actions\WorkOrders($services['boards']),
                new Actions\WorkOrderPost($services['boards']),
                new Actions\WorkOrderCancel($services['boards']),
                new Actions\WorkRequests($services['boards']),
            );
        }
        if (isset($services['ai'])) {
            $this->registry->add(
                new Actions\AiView($services['ai']),
                new Actions\AiRun($services['ai'], $services['characters'] ?? null),
                new Actions\AiOrder($services['ai'], $services['characters'] ?? null),
            );
        }
        if (isset($services['pictures'])) {
            $this->registry->add(
                new Actions\CharacterLook($services['pictures'], $services['characters'] ?? null),
                new Actions\StaffLook($services['pictures']),
            );
        }
        if (isset($services['notices'])) {
            $this->registry->add(new Actions\NotifySettings($services['notices']));
        }
        if (isset($services['mail'])) {
            $this->registry->add(new Actions\MailView($services['mail']), new Actions\MailSend($services['mail']));
        }
        if (isset($services['help'])) {
            $this->registry->add(new Actions\Ask($services['help']), new Actions\Ask($services['help'], null, true), new Actions\Design($services['help']));
        }
        if (isset($services['entry'])) {
            $this->registry->add(new Actions\DiscordPlay($services['entry'], (bool) ($services['entry_relayed'] ?? false)));
        }
        if (isset($services['fortress'])) {
            $this->registry->add(
                new Actions\FortressListAction($services['fortress']),
                new Actions\FortressStatus($services['fortress']),
                new Actions\FortressOrders($services['fortress']),
                new Actions\FortressLook($services['fortress']),
            );
        }
        if (isset($services['staff_panel'])) {
            $this->registry->add(new Actions\StaffPanel($services['staff_panel']));
        }
        if (isset($services['staff_player'])) {
            $this->registry->add(new Actions\StaffPlayer($services['staff_player']));
        }
        if (isset($services['staff_logs'])) {
            $this->registry->add(new Actions\StaffLogs($services['staff_logs']));
        }
        if (isset($services['staff_lists'])) {
            $this->registry->add(new Actions\StaffLists($services['staff_lists']));
        }
        if (isset($services['staff_poll'])) {
            $this->registry->add(new Actions\StaffPoll($services['staff_poll']));
        }
        if (isset($services['verify'])) {
            $this->registry->add(new Actions\Verify($services['verify']));
        }
        if (isset($services['profile'])) {
            $this->registry->add(new Actions\PlayerProfile($services['profile']));
        }
        if (isset($services['leaderboard'])) {
            $this->registry->add(new Actions\Leaderboard($services['leaderboard']));
        }
        $this->registry->add(...$actions);
        if (isset($services['help'])) {
            // Help may suggest the public commands, never staff ones.
            $public = array_filter($this->registry->all(), fn (Action $action) => $this->registry->rootFor($action) === $this->registry->playerRoot && ! $action instanceof Actions\Menu);
            $services['help']->useCommands(array_values(array_map(fn (Action $action) => [
                'command' => '/'.$this->registry->playerRoot.' '.implode(' ', $action->path()),
                'description' => $action->description(),
            ], $public)));
        }
    }

    /**
     * Whether `$member` holds one of `$ranks`, read from the role IDs the
     * member was built with (for interactions, the IDs Discord sent), so a
     * role object missing from the cache neither grants nor denies access.
     *
     * @param array<string, string> $roleIds Rank name => role ID.
     * @param list<string>          $ranks
     */
    public static function memberHasRank(array $roleIds, \Discord\Parts\User\Member $member, array $ranks): bool
    {
        $held = array_map('strval', (array) ($member->getRawAttributes()['roles'] ?? []));
        foreach ($ranks as $rank) {
            if (isset($roleIds[$rank]) && in_array((string) $roleIds[$rank], $held, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The caller's characters from the region group's shared records, found
     * through their verified link (or a Discord-login account in the index).
     * Every file is read through FileReader, so the event loop keeps running.
     *
     * @return PromiseInterface<array{ckey: string, slots: array}> Rejects with InvalidArgumentException carrying a message for the user.
     */
    public static function charactersFor(\Civ13\Civ13 $civ13, string $discordId): PromiseInterface
    {
        return self::groupRoot($civ13)->then(function (?string $root) use ($civ13, $discordId) {
            if (! $root) {
                throw new \InvalidArgumentException("Character cards aren't available on this bot.");
            }
            try {
                $ckey = ($civ13->verifier ?? null)?->get('discord', $discordId)['ss13'] ?? null;
            } catch (\Throwable) {
                $ckey = null; // fall back to the shared index below
            }
            $ckey = is_string($ckey) ? \Civ13\Civ13::sanitizeInput($ckey) : '';
            $found = \Civ13\Character\CharacterRecords::validCkey($ckey) ? \React\Promise\resolve($ckey) : \Civ13\Character\CharacterRecords::accountCkey($root, $discordId);

            return $found->then(function (?string $ckey) use ($root) {
                if (! $ckey) {
                    throw new \InvalidArgumentException('Your Discord account isn\'t linked to a game account yet. Use Verify Discord in game, or `/civ verify`.');
                }

                return \Civ13\Character\CharacterRecords::slots($root, $ckey)->then(fn (array $slots) => ['ckey' => $ckey, 'slots' => $slots]);
            });
        });
    }

    /**
     * The region group's root folder from the first game server that has one, or null.
     *
     * @return PromiseInterface<?string>
     */
    /** @return array<string, string> Game server key => name, Civ13 and SS14. */
    public static function serverNames(\Civ13\Civ13 $civ13): array
    {
        $names = [];
        foreach ([...array_values($civ13->enabled_gameservers ?? []), ...array_values($civ13->civ14_enabled_gameservers ?? [])] as $server) {
            if (isset($server->key)) {
                $names[(string) $server->key] = (string) ($server->name ?? $server->key);
            }
        }

        return $names;
    }

    /** Ask for Help for a running bot, with the live host status as context. */
    public static function playerHelp(\Civ13\Civ13 $civ13): \Civ13\World\PlayerHelp
    {
        $help = new \Civ13\World\PlayerHelp($civ13->loop, fn (): array => self::groupFiles($civ13), getenv('PLAYER_HELP_SPOOL') ?: null);
        $help->useContext(fn (): PromiseInterface => self::groupRoot($civ13)
            ->then(fn (?string $root) => $root ? \Civ13\World\WorldStatus::read($root) : null)
            ->then(fn (?array $world) => \Civ13\World\PlayerHelp::liveContext($world, self::helpServers($civ13), time())));

        return $help;
    }

    /** @return list<array{name: string, players: int, play: ?string}> */
    private static function helpServers(\Civ13\Civ13 $civ13): array
    {
        $servers = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            $servers[] = ['name' => (string) $server->name, 'players' => count((array) ($server->players ?? [])), 'play' => $server->playLink?->url];
        }

        return $servers;
    }

    /**
     * Every shard group file this bot's servers name (heading a group or being
     * one region of it), for finding the host's Ask for Help worker.
     *
     * @return list<string>
     */
    public static function groupFiles(\Civ13\Civ13 $civ13): array
    {
        $files = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            foreach (['regionGroupFile', 'shardGroupFile'] as $method) {
                if (method_exists($server, $method) && ($file = (string) $server->{$method}()) !== '') {
                    $files[] = $file;
                }
            }
        }

        return array_values(array_unique($files));
    }

    public static function groupRoot(\Civ13\Civ13 $civ13): PromiseInterface
    {
        $files = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'regionGroupFile') && ($file = (string) $server->regionGroupFile()) !== '') {
                $files[] = $file;
            }
        }
        $next = function (int $i) use (&$next, $files): PromiseInterface {
            if (! isset($files[$i])) {
                return \React\Promise\resolve(null);
            }

            return \Civ13\Character\CharacterRecords::root($files[$i])->then(fn (?string $root) => $root ?? $next($i + 1));
        };

        return $next(0);
    }

    /** Whether any enabled server runs Pocket Stronghold 13 Fortress Mode. */
    public static function hasFortressServer(\Civ13\Civ13 $civ13): bool
    {
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'game') && $server->game() === 'ps13') {
                return true;
            }
            if (method_exists($server, 'alternateGroupFile') && ($file = (string) $server->alternateGroupFile()) !== '') {
                $group = \Civ13\GameGroupSwitch::read($file);
                if ($group !== null && \Civ13\GameGroupSwitch::game($group) === 'ps13') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The PS13 Fortress Mode group root folder, from the fortress server's
     * `ipc_group` / `shard_group` / `region_group`, or a sibling server's
     * `alternate_group`.
     *
     * @return PromiseInterface<?string>
     */
    public static function fortressGroupRoot(\Civ13\Civ13 $civ13): PromiseInterface
    {
        $files = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'game') && $server->game() === 'ps13') {
                foreach (['ipcGroupFile', 'shardGroupFile', 'regionGroupFile'] as $method) {
                    if (method_exists($server, $method) && ($file = (string) $server->{$method}()) !== '') {
                        $files[] = $file;
                    }
                }
            }
        }
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'alternateGroupFile') && ($file = (string) $server->alternateGroupFile()) !== '') {
                $files[] = $file;
            }
        }
        $files = array_values(array_unique($files));
        $next = function (int $i) use (&$next, $files): PromiseInterface {
            if (! isset($files[$i])) {
                return \React\Promise\resolve(null);
            }

            return \Civ13\Character\CharacterRecords::root($files[$i])->then(fn (?string $root) => $root ?? $next($i + 1));
        };

        return $next(0);
    }

    /** The Fortress Mode lobby directory for {@see \Civ13\FortressDirectory}, or null. */
    public static function fortressLobbyDir(\Civ13\Civ13 $civ13): ?string
    {
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (method_exists($server, 'game') && $server->game() === 'ps13' && is_string($server->basedir ?? null) && $server->basedir !== '') {
                return $server->basedir;
            }
        }

        return null;
    }

    /** Verified PS13 Discord Play service wired to the bot's fortress group root and verifier. */
    public static function fortressPlay(\Civ13\Civ13 $civ13): \Civ13\World\FortressPlay
    {
        $root = fn (): PromiseInterface => self::fortressGroupRoot($civ13);
        $bridge = \Civ13\World\AgentBridge::create($civ13->loop, $root);

        return \Civ13\World\FortressPlay::create(
            $civ13->loop,
            $bridge,
            $root,
            fn (): ?string => self::fortressLobbyDir($civ13),
            function (string $discordId) use ($civ13): ?string {
                try {
                    $ckey = ($civ13->verifier ?? null)?->get('discord', $discordId)['ss13'] ?? null;
                } catch (\Throwable) {
                    return null;
                }

                return is_string($ckey) ? $ckey : null;
            }
        );
    }

    /**
     * Every half hour, rebuilds the website copies of shown characters from the
     * latest records (one player at a time) and sends them on to the main bot.
     * Bots without character records skip it.
     */
    public static function refreshWebProfiles(\Civ13\Civ13 $civ13, \Civ13\Character\WebProfiles $web): void
    {
        if (! isset($civ13->loop)) {
            return;
        }
        $civ13->loop->addPeriodicTimer(\Civ13\Character\WebProfiles::REFRESH_SECONDS, function () use ($civ13, $web) {
            self::groupRoot($civ13)->then(function (?string $root) use ($web) {
                if (! $root) {
                    return null;
                }
                $chain = \React\Promise\resolve(null);
                foreach ($web->ckeys() as $ckey) {
                    $chain = $chain->then(fn () => \Civ13\Character\CharacterRecords::slots($root, $ckey)->then(fn (array $slots) => $web->publish($ckey, $slots)))
                        ->then(null, fn () => null); // one unreadable player never stops the rest
                }

                return $chain;
            })->then(null, fn (\Throwable $e) => $civ13->logger->warning('[WEB PROFILE] Refresh failed: '.$e->getMessage()));
        });
    }

    /** The service for a running bot. */
    public static function forBot(\Civ13\Civ13 $civ13): self
    {
        $bridge = \Civ13\World\AgentBridge::create($civ13->loop, fn (): PromiseInterface => self::groupRoot($civ13));
        $web = \Civ13\Character\WebProfiles::forBot($civ13);
        self::refreshWebProfiles($civ13, $web);

        return new self(
            fn ($member, array $ranks): bool => self::memberHasRank($civ13->role_ids, $member, $ranks),
            [
                'command_root' => $civ13->command_root ?? Registry::ROOT,
                'status' => fn () => $civ13->createServerstatusCard(),
                'lookup' => function (string $id) use ($civ13): ?array {
                    try {
                        return ($civ13->verifier ?? null)?->get('discord', $id) ?: null;
                    } catch (\Throwable) {
                        throw new \InvalidArgumentException("The verified list isn't available right now. Try again in a few minutes.");
                    }
                },
                'prefix' => $civ13->command_symbol,
                'servers' => self::serverNames($civ13),
                'characters' => fn (string $discordId): PromiseInterface => self::charactersFor($civ13, $discordId),
                'web' => $web,
                'world' => fn (): PromiseInterface => self::groupRoot($civ13)->then(fn (?string $root) => $root ? \Civ13\World\WorldStatus::read($root) : null),
                'boards' => new \Civ13\World\WorkBoards($bridge, fn (string $id): PromiseInterface => self::charactersFor($civ13, $id)),
                'ai' => new \Civ13\World\AiJobs($bridge),
                'pictures' => \Civ13\World\ViewPictures::create($civ13->loop, $bridge, fn (): PromiseInterface => self::groupRoot($civ13)),
                'mail' => new \Civ13\World\Mail($bridge),
                'notices' => \Civ13\World\Notices::forBot($civ13),
                'help' => self::playerHelp($civ13),
                'entry' => $civ13->discordEntry(),
                'entry_relayed' => isset($civ13->verifier->readOnly) && $civ13->verifier->readOnly,
                'staff_panel' => self::staffPanelOps($civ13),
                'staff_player' => self::staffPlayerOps($civ13),
                'staff_logs' => self::staffLogsOps($civ13),
                'staff_lists' => self::staffListsOps($civ13),
                'staff_poll' => static fn (): \Discord\Discord => $civ13->discord,
                'verify' => self::verifyOps($civ13),
                'profile' => self::profileOps($civ13),
                'leaderboard' => self::leaderboardOps($civ13),
            ] + (self::hasFortressServer($civ13) ? ['fortress' => self::fortressPlay($civ13)] : []) + [
                'messages' => fn (Invocation $invocation, string $content) => Legacy\HubMessage::make([
                    'content' => $content,
                    'author' => $invocation->member?->user,
                    'member' => $invocation->member,
                    'user_id' => $invocation->userId,
                    'guild_id' => $invocation->guildId,
                    'channel_id' => $invocation->channelId,
                    'guild' => $invocation->guildId ? $civ13->discord->guilds->get('id', $invocation->guildId) : null,
                    'channel' => $invocation->channelId ? $civ13->discord->getChannel($invocation->channelId) : null,
                ]),
            ],
            [],
            $civ13->logger
        );
    }

    /**
     * Listens for the slash commands and hub interactions.
     *
     * @param object $discord A Discord client with `listenCommand()` and `on()`.
     */
    public function attachDiscord(object $discord): void
    {
        foreach ($this->registry->all() as $action) {
            $discord->listenCommand(
                [$this->registry->rootFor($action), ...$action->path()],
                fn (Interaction $interaction) => $this->router->handleSlash($interaction, $action)->then(null, fn (\Throwable $e) => $this->logDelivery($interaction, $e)),
                $action instanceof Completes ? function (Interaction $interaction, $option = null) use ($action) {
                    $this->suggest($interaction, $action, $option);

                    return null; // answered asynchronously by suggest()
                } : null
            );
        }
        $discord->on(\Discord\WebSockets\Event::INTERACTION_CREATE, fn (Interaction $interaction) => $this->router->handle($interaction)?->then(null, fn (\Throwable $e) => $this->logDelivery($interaction, $e)));
    }

    /**
     * Answers an autocomplete request with the action's suggestions for the
     * focused field. Suggestions only ever come from the caller's own data;
     * any failure answers with no suggestions so Discord never waits.
     *
     * @return PromiseInterface<mixed>
     */
    public function suggest(Interaction $interaction, Completes $action, ?object $option = null): PromiseInterface
    {
        $field = (string) ($option->name ?? '');
        $typed = (string) ($option->value ?? '');
        $raw = $interaction->getRawAttributes();
        $userId = (string) (self::field($raw['member'] ?? null, 'user')['id'] ?? self::field($raw['user'] ?? null, null)['id'] ?? $interaction->user->id ?? '');
        try {
            $found = $userId !== '' && $field !== '' ? \React\Promise\resolve($action->complete($field, $typed, $userId)) : \React\Promise\resolve([]);
        } catch (\Throwable $e) {
            $found = \React\Promise\reject($e);
        }

        return $found
            ->then(fn ($choices) => CharacterSlots::clean(is_array($choices) ? $choices : []), function (\Throwable $e) use ($field) {
                $this->logger?->debug("Autocomplete for `$field` gave no suggestions: {$e->getMessage()}");

                return [];
            })
            ->then(fn (array $choices) => $interaction->autoCompleteResult($choices))
            ->then(null, fn (\Throwable $e) => $this->logDelivery($interaction, $e));
    }

    /** One raw interaction field as an array (`$key` picks a nested field). */
    private static function field(mixed $raw, ?string $key): array
    {
        $raw = is_object($raw) ? json_decode(json_encode($raw), true) : $raw;
        if (! is_array($raw)) {
            return [];
        }
        if ($key === null) {
            return $raw;
        }

        return is_array($raw[$key] ?? null) ? $raw[$key] : [];
    }

    /** A reply that Discord refused; logged so nothing rejects unhandled. */
    private function logDelivery(Interaction $interaction, \Throwable $e): void
    {
        $this->logger?->warning('Command reply not delivered for `'.($interaction->data->custom_id ?? $interaction->data->name ?? '?')."`: {$e->getMessage()}");
    }

    /**
     * Adds `!civ ...`, `!civstaff ...` and `!menu` to a message handler.
     *
     * @param object $handler A {@see \Civ13\MessageHandler} (anything with its `offsetSet()`).
     */
    public function attachPrefix(object $handler): void
    {
        $playerRoot = $this->registry->playerRoot;
        $staffRoot = $this->registry->staffRoot;
        $handler->offsetSet($playerRoot, fn (Message $message, string $command, array $message_filtered): PromiseInterface => $this->prefix($message, $playerRoot, ''), [], 'exact', 'Open the command menu');
        if ($playerRoot === Registry::ROOT) {
            $handler->offsetSet('menu', fn (Message $message, string $command, array $message_filtered): PromiseInterface => $this->prefix($message, $playerRoot, ''), [], 'exact', 'Open the command menu');
        }
        foreach ([$playerRoot, $staffRoot] as $root) {
            $handler->offsetSet("$root ", fn (Message $message, string $command, array $message_filtered): PromiseInterface => $this->prefix($message, $root, substr((string) $message_filtered['message_content'], strlen($root) + 1)), [], 'str_starts_with', "/$root commands; try `$root help`");
        }
        // When `command_symbol` already names the root itself (for example `/cloud` or `/cloud_staff`),
        // `filterMessage()` strips that symbol, so `/cloud server status` arrives as `server status`.
        $normalizedSymbol = ltrim(strtolower(trim($this->prefix)), '/!');
        if ($normalizedSymbol !== '' && $normalizedSymbol === $playerRoot) {
            $handler->offsetSet('menu', fn (Message $message, string $command, array $message_filtered): PromiseInterface => $this->prefix($message, $playerRoot, ''), [], 'exact', 'Open the command menu');
            foreach ($this->registry->all() as $action) {
                if ($action instanceof HubOnly) {
                    continue;
                }
                $actionRoot = $this->registry->rootFor($action);
                $head = $action->path()[0];
                if ($actionRoot === $playerRoot && $head !== 'menu') {
                    $handler->offsetSet($head, fn (Message $message, string $command, array $message_filtered): PromiseInterface => $this->prefix($message, $playerRoot, (string) $message_filtered['message_content']), [], 'exact', $action->description());
                    $handler->offsetSet("$head ", fn (Message $message, string $command, array $message_filtered): PromiseInterface => $this->prefix($message, $playerRoot, (string) $message_filtered['message_content']), [], 'str_starts_with', $action->description());
                }
            }
        }
    }

    /**
     * Offers every older `!` command in the menu, under its own rank list. The
     * commands themselves are not changed; aliases share one entry.
     *
     * @param  object $handler A {@see \Civ13\MessageHandler} (anything with `toArray()`).
     * @return int    How many commands were added.
     */
    public function attachLegacy(object $handler): int
    {
        $table = $handler->toArray();
        $seen = [];
        $added = 0;
        $ownRoutes = $this->ownRoutes();
        foreach ($table['handlers'] ?? [] as $endpoint => $callback) {
            $endpoint = (string) $endpoint;
            if (in_array($endpoint, $ownRoutes, true) || in_array($endpoint, Legacy\Catalog::HIDDEN, true) || ! is_callable($callback) || isset($seen[$id = spl_object_id((object) $callback)])) {
                continue;
            }
            $seen[$id] = true;
            $action = new Legacy\MessageCommandAction(
                $endpoint,
                $callback,
                array_values((array) ($table['required_permissions'][$endpoint] ?? [])),
                (string) ($table['descriptions'][$endpoint] ?? ''),
                $this->prefix,
                $this->messages,
                $this->servers,
            );
            if ($this->registry->get(Registry::key($action))) {
                continue; // two names that slug the same; the first one wins
            }
            try {
                $this->registry->add($action);
                $added++;
            } catch (\Throwable $e) {
                $this->logger?->warning("Menu skipped `{$this->prefix}$endpoint`: {$e->getMessage()}");
            }
        }

        return $added;
    }

    /** A stand-in message for a menu click, from what the click itself carries. */
    public static function hubMessage(Invocation $invocation, string $content): Legacy\HubMessage
    {
        // Only what the click carries; the running bot also fills in author, guild and channel.
        return Legacy\HubMessage::make([
            'content' => $content,
            'member' => $invocation->member,
            'user_id' => $invocation->userId,
            'guild_id' => $invocation->guildId,
            'channel_id' => $invocation->channelId,
        ]);
    }

    /** Runs a prefix command and replies to its message. */
    public function prefix(Message $message, string $root, string $text): PromiseInterface
    {
        $playerRoot = $this->registry->playerRoot;
        $staffRoot = $this->registry->staffRoot;
        $base = new Invocation(Invocation::SOURCE_PREFIX, (string) ($message->author->id ?? ''), $message->member ?? null, [], $message->guild_id ?? null, $message->channel_id ?? null);
        if (trim($text) === '') {
            return $message->reply($this->hub->home($base->member)->toMessage());
        }
        if (! $parsed = $this->parser->parse($root, $text)) {
            return $message->reply(Reply::error("There's no `$root ".strtok(trim($text), ' ')."` command. Try `{$playerRoot} help` or `menu`.")->toMessage());
        }

        $action = $parsed['action'];
        if ($action->ephemeral() && $this->registry->rootFor($action) === $staffRoot) {
            // Staff results are private; a channel reply would show them to everyone.
            return $message->reply(Reply::text("Staff results are private. Use `/{$staffRoot} ".implode(' ', $action->path())."` or the menu (`/{$playerRoot} menu`).")->toMessage());
        }

        return $this->router->runPrefix($action, $base, $parsed['raw'])
            ->then(function (Reply $reply) use ($message) {
                $sent = $message->reply($reply->toMessage());
                foreach ($reply->more() as $part) {
                    $sent = $sent->then(fn () => $message->channel->sendMessage($part->toMessage()));
                }

                return $sent;
            });
    }

    /**
     * Saves `/civ` and `/civstaff` only when their schema changed, so restarts
     * don't spend Discord's daily command-create budget.
     *
     * @param  object                     $commands The global command repository (with `get()`).
     * @param  callable(array): mixed     $save     Saves one schema (with its `id` when it already exists).
     * @return PromiseInterface<list<string>> Roots whose save completed; rejects when a save fails.
     */
    public function reconcile(object $commands, callable $save, ?callable $unchanged = null): PromiseInterface
    {
        $saves = [];
        foreach ($this->registry->roots() as $root) {
            $schema = $this->registry->schema($root);
            if (! $schema['options']) {
                continue;
            }
            $existing = $commands->get('name', $root);
            $current = $existing ? json_decode(json_encode($existing), true) : null;
            if ($current && self::normalize($current) === self::normalize($schema)) {
                if ($unchanged !== null) {
                    $unchanged($root);
                }
                continue;
            }
            if ($existing) {
                $schema['id'] = $existing->id;
            }
            $saves[] = \React\Promise\resolve($save($schema))->then(fn () => $root);
        }

        return \React\Promise\all($saves);
    }

    /** The parts of a command schema that matter for "did it change". */
    public static function normalize(array $node): array
    {
        $out = [
            'type' => (int) ($node['type'] ?? 1),
            'name' => (string) ($node['name'] ?? ''),
            'description' => (string) ($node['description'] ?? ''),
        ];
        if (! empty($node['required'])) {
            $out['required'] = true;
        }
        if (! empty($node['autocomplete'])) {
            $out['autocomplete'] = true;
        }
        if (isset($node['max_length'])) {
            $out['max_length'] = (int) $node['max_length'];
        }
        if (isset($node['contexts'])) {
            $contexts = array_map('intval', (array) $node['contexts']);
            sort($contexts);
            $out['contexts'] = $contexts;
        }
        if (isset($node['default_member_permissions'])) {
            $out['default_member_permissions'] = (string) $node['default_member_permissions'];
        }
        if (! empty($node['choices'])) {
            $out['choices'] = array_map(fn ($c) => [(string) $c['name'], (string) $c['value']], array_values((array) $node['choices']));
        }
        if (! empty($node['options'])) {
            $out['options'] = array_map(fn ($o) => self::normalize((array) $o), array_values((array) $node['options']));
        }

        return $out;
    }

    /** Builds the injected operations array for `/civstaff panel` from a live {@see \Civ13\Civ13} instance. */
    public static function staffPanelOps(\Civ13\Civ13 $civ13): array
    {
        return [
            'servers' => static function () use ($civ13): array {
                $out = [];
                foreach ($civ13->enabled_gameservers as $server) {
                    $status = $server->refreshLocalServerStatus();
                    $out[] = [
                        'key' => (string) $server->key,
                        'name' => (string) $server->name,
                        'status' => \Civ13\GameServer::statusLabel($status),
                        'host' => (string) ($server->host ?? 'Unavailable'),
                        'players' => (int) $server->localServerPlayerCount(),
                        'gaia' => $server->hasGaiaHost(),
                    ];
                }

                return $out;
            },
            'maps' => static function () use ($civ13): array {
                $path = (isset($civ13->gitdir) ? $civ13->gitdir : '').\Civ13\Civ13::maps;
                if (! is_file($path) || ! ($raw = @file_get_contents($path))) {
                    return [];
                }

                return \Civ13\Panels::parseMaps($raw);
            },
            'panic_bunker' => static fn (): bool => (bool) ($civ13->panic_bunker ?? false),
            'can_control' => static fn (?\Discord\Parts\User\Member $member): bool => $member !== null && self::memberHasRank($civ13->role_ids ?? [], $member, ['Owner', 'Chief Technical Officer', 'Ambassador', 'Admin']),
            'lifecycle' => static function (string $key, string $method) use ($civ13): PromiseInterface {
                $server = $civ13->enabled_gameservers[$key] ?? null;
                if ($server === null || ! in_array($method, ['Host', 'Restart', 'Kill'], true)) {
                    return \React\Promise\reject(new \RuntimeException("Server `$key` is not available."));
                }

                return \React\Promise\resolve(null)->then(static fn () => $server->{$method}(null, true));
            },
            'map_swap' => static function (string $key, string $map, string $actor) use ($civ13): PromiseInterface {
                $server = $civ13->enabled_gameservers[$key] ?? null;
                if ($server === null) {
                    return \React\Promise\reject(new \RuntimeException("Server `$key` is not available."));
                }

                return \React\Promise\resolve(null)->then(static fn () => $server->MapSwap($map, $actor));
            },
            'toggle_bunker' => static function () use ($civ13): bool {
                return $civ13->panic_bunker = ! ($civ13->panic_bunker ?? false);
            },
            'refresh_admins' => static fn (): PromiseInterface => \React\Promise\resolve(null)->then(static fn () => $civ13->adminlistUpdate()),
            'sync_bans' => static function () use ($civ13): PromiseInterface {
                $promises = [];
                foreach ($civ13->enabled_gameservers as $server) {
                    $promises[] = $server->banlog_update();
                }

                return \React\Promise\all($promises);
            },
            'fix_roles' => static function () use ($civ13): PromiseInterface {
                if (method_exists($civ13, 'fixroles')) {
                    return \React\Promise\resolve($civ13->fixroles());
                }

                return \React\Promise\resolve(null);
            },
        ];
    }

    /** Builds the injected operations array for `/civstaff player` from a live {@see \Civ13\Civ13} instance. */
    public static function staffPlayerOps(\Civ13\Civ13 $civ13): array
    {
        return [
            'inspect' => static function (string $query) use ($civ13): ?array {
                $clean = \Civ13\Civ13::sanitizeInput($query);
                if ($clean === '') {
                    return null;
                }

                $verificationUnavailable = false;
                if (ctype_digit($clean)) {
                    $item = null;
                    try {
                        $item = ($civ13->verifier ?? null)?->get('discord', $clean) ?: null;
                    } catch (\Civ13\Exceptions\VerifierException) {
                        $verificationUnavailable = true;
                    } catch (\Throwable) {
                        $item = null;
                    }
                    if (! is_array($item) || empty($item['ss13'])) {
                        return null;
                    }
                    $ckey = \Civ13\Civ13::sanitizeInput((string) $item['ss13']);
                } else {
                    $ckey = $clean;
                }

                if ($ckey === '') {
                    return null;
                }

                $info = $civ13->ckeyinfo($ckey);
                $directVerified = null;
                if (! $verificationUnavailable) {
                    try {
                        $directVerified = ($civ13->verifier ?? null)?->get('ss13', $ckey) ?: null;
                    } catch (\Civ13\Exceptions\VerifierException) {
                        $verificationUnavailable = true;
                    } catch (\Throwable) {
                        $directVerified = null;
                    }
                }

                $bans = [];
                $lowerCkey = strtolower($ckey);
                foreach ($civ13->enabled_gameservers ?? [] as $gameserver) {
                    $basedir = (string) ($gameserver->basedir ?? '');
                    if ($basedir === '' || ! is_file($banPath = $basedir.\Civ13\Civ13::bans) || ! ($fh = @fopen($banPath, 'r'))) {
                        continue;
                    }
                    while (($line = fgets($fh, 4096)) !== false) {
                        $parts = explode(';', trim(str_replace('|||', '', $line)));
                        if (count($parts) >= 9 && strtolower($parts[8]) === $lowerCkey) {
                            $bans[] = [
                                'server' => (string) ($gameserver->name ?: $gameserver->key),
                                'type' => (string) ($parts[0] ?? ''),
                                'admin' => (string) ($parts[4] ?? ''),
                                'date' => (string) ($parts[5] ?? ''),
                                'duration' => (string) ($parts[7] ?? ''),
                                'reason' => (string) ($parts[3] ?? ''),
                            ];
                        }
                    }
                    fclose($fh);
                }

                $rounds = [];
                foreach ($civ13->enabled_gameservers ?? [] as $gameserver) {
                    $count = count($gameserver->getRounds([$ckey]));
                    if ($count > 0) {
                        $rounds[(string) ($gameserver->name ?: $gameserver->key)] = $count;
                    }
                }

                $ckeys = array_values(array_unique(array_map('strval', (array) ($info['ckeys'] ?? []))));
                $discords = array_values(array_unique(array_map('strval', (array) ($info['discords'] ?? []))));
                if (is_array($directVerified) && ! empty($directVerified['discord']) && ! in_array((string) $directVerified['discord'], $discords, true)) {
                    $discords[] = (string) $directVerified['discord'];
                }

                $permitted = isset($civ13->permitted[$ckey]);
                $paroled = isset($civ13->paroled[$ckey]);
                $banned = (bool) ($info['banned'] ?? false) || $bans !== [];
                $hasAge = isset($civ13->ages[$ckey]);

                if ($ckeys === [] && $discords === [] && ! $banned && ! $permitted && ! $paroled && $rounds === [] && ! $hasAge) {
                    return null;
                }
                if ($ckeys === []) {
                    $ckeys = [$ckey];
                }

                $ages = [];
                foreach ($ckeys as $c) {
                    if (isset($civ13->ages[$c]) && is_string($civ13->ages[$c])) {
                        $ages[$c] = $civ13->ages[$c];
                    }
                }

                $ips = array_values(array_unique(array_map('strval', (array) ($info['ips'] ?? []))));
                $cids = array_values(array_unique(array_map('strval', (array) ($info['cids'] ?? []))));
                $regions = [];
                foreach ($ips as $ip) {
                    $cc = $civ13->ip_data[$ip]['countryCode'] ?? ($civ13->getIpData($ip)['countryCode'] ?? null);
                    if (is_string($cc) && $cc !== '') {
                        $regions[] = $cc;
                    }
                }
                $regions = array_values(array_unique($regions));

                $avatarUrl = null;
                try {
                    $user = ($civ13->verifier ?? null)?->getVerifiedUser($ckey);
                    if ($user !== null && is_string($user->avatar ?? null) && $user->avatar !== '') {
                        $avatarUrl = $user->avatar;
                    }
                } catch (\Throwable) {
                    $avatarUrl = null;
                }

                return [
                    'ckey' => $ckey,
                    'ckeys' => $ckeys,
                    'discords' => $discords,
                    'ips' => $ips,
                    'cids' => $cids,
                    'regions' => $regions,
                    'verified' => $discords !== [] || (bool) ($info['verified'] ?? false),
                    'verification_unavailable' => $verificationUnavailable || (bool) ($info['verification_unavailable'] ?? false),
                    'banned' => $banned,
                    'altbanned' => (bool) ($info['altbanned'] ?? false),
                    'permitted' => $permitted,
                    'paroled' => $paroled,
                    'age' => $ages[$ckey] ?? null,
                    'ages' => $ages,
                    'avatar_url' => $avatarUrl,
                    'bans' => $bans,
                    'rounds' => $rounds,
                ];
            },
            'centcom' => static function (string $ckey): array {
                $raw = \Byond\Byond::bansearch_centcom($ckey, false);
                if (! is_string($raw) || $raw === '') {
                    return ['status' => 'error', 'entries' => [], 'raw' => null];
                }
                $decoded = json_decode($raw, true);
                if (! is_array($decoded)) {
                    return ['status' => 'error', 'entries' => [], 'raw' => $raw];
                }
                if ($decoded === []) {
                    return ['status' => 'empty', 'entries' => [], 'raw' => $raw];
                }
                $entries = [];
                foreach ($decoded as $row) {
                    if (! is_array($row)) {
                        continue;
                    }
                    $entries[] = [
                        'server' => (string) ($row['server'] ?? $row['sourceName'] ?? $row['serverName'] ?? 'Unknown'),
                        'reason' => (string) ($row['reason'] ?? ''),
                        'bannedOn' => (string) ($row['bannedOn'] ?? $row['date'] ?? ''),
                        'expires' => (string) ($row['expires'] ?? $row['expiration'] ?? ''),
                        'active' => (bool) ($row['active'] ?? false),
                    ];
                }

                return ['status' => $entries === [] ? 'empty' : 'ok', 'entries' => $entries, 'raw' => $raw];
            },
            'toggle_parole' => static function (string $ckey, string $staffId, bool $enable) use ($civ13): string {
                $civ13->paroleCkey($ckey, $staffId, $enable);
                $admin = $staffId;
                try {
                    $staffItem = ($civ13->verifier ?? null)?->getVerifiedItem($staffId);
                    if (is_array($staffItem) && ! empty($staffItem['ss13'])) {
                        $admin = (string) $staffItem['ss13'];
                    }
                    if ($civ13->canWriteDiscordRoles() && ($member = ($civ13->verifier ?? null)?->getVerifiedMember($ckey))) {
                        $roleId = $civ13->role_ids['Paroled'] ?? null;
                        if ($roleId) {
                            if ($enable && ! $member->roles->has($roleId)) {
                                $civ13->addDiscordRole($member, $roleId, "`{$admin}` paroled `{$ckey}`");
                            } elseif (! $enable && $member->roles->has($roleId)) {
                                $civ13->removeDiscordRole($member, $roleId, "`{$admin}` released `{$ckey}`");
                            }
                        }
                    }
                    $logChannelId = $civ13->channel_ids['parole_logs'] ?? null;
                    if ($logChannelId && ($channel = $civ13->discord->getChannel($logChannelId))) {
                        $verb = $enable ? 'placed on parole' : 'released from parole';
                        $channel->sendMessage("`{$ckey}` has been {$verb} by `{$admin}` (<@{$staffId}>).");
                    }
                } catch (\Throwable) {
                    // File persistence in paroleCkey() already completed.
                }

                return $enable
                    ? "`{$ckey}` has been placed on parole."
                    : "`{$ckey}` has been released from parole.";
            },
            'toggle_permit' => static function (string $ckey, bool $enable) use ($civ13): string {
                $civ13->permitCkey($ckey, $enable);

                return $enable
                    ? "`{$ckey}` is now permitted to bypass BYOND account restrictions."
                    : "Permit revoked for `{$ckey}`.";
            },
            'unban' => static fn (string $ckey, string $staffName): PromiseInterface => $civ13->unban($ckey, $staffName),
        ];
    }

    /** Builds the injected operations array for `/civstaff logs` from a live {@see \Civ13\Civ13} instance. */
    public static function staffLogsOps(\Civ13\Civ13 $civ13): array
    {
        $resolvePath = static function (string $serverKey, array $segments) use ($civ13): ?string {
            $server = $civ13->enabled_gameservers[$serverKey] ?? null;
            if ($server === null || ! isset($server->basedir)) {
                return null;
            }
            $baseReal = realpath($server->basedir.\Civ13\Civ13::log_basedir);
            if ($baseReal === false || ! is_dir($baseReal)) {
                return null;
            }
            $path = $baseReal;
            foreach ($segments as $seg) {
                if (! is_string($seg) || ! Actions\StaffLogs::validSegment($seg)) {
                    return null;
                }
                $path .= DIRECTORY_SEPARATOR.$seg;
            }
            $targetReal = realpath($path);
            if ($targetReal === false) {
                return null;
            }
            if ($targetReal !== $baseReal && ! str_starts_with($targetReal, $baseReal.DIRECTORY_SEPARATOR)) {
                return null;
            }

            return $targetReal;
        };

        return [
            'servers' => static function () use ($civ13): array {
                $out = [];
                foreach ($civ13->enabled_gameservers ?? [] as $server) {
                    $out[] = [
                        'key' => (string) $server->key,
                        'name' => (string) ($server->name ?: $server->key),
                    ];
                }

                return $out;
            },
            'list' => static function (string $serverKey, array $segments) use ($resolvePath): array {
                $dir = $resolvePath($serverKey, $segments);
                if ($dir === null || ! is_dir($dir)) {
                    return ['dirs' => [], 'files' => []];
                }
                $entries = array_values(array_diff(@scandir($dir) ?: [], ['.', '..']));
                $dirs = [];
                $files = [];
                foreach ($entries as $entry) {
                    if (! Actions\StaffLogs::validSegment($entry)) {
                        continue;
                    }
                    $full = $dir.DIRECTORY_SEPARATOR.$entry;
                    if (is_dir($full)) {
                        $dirs[] = $entry;
                    } elseif (is_file($full)) {
                        $files[] = $entry;
                    }
                }
                rsort($dirs, SORT_NATURAL | SORT_FLAG_CASE);
                rsort($files, SORT_NATURAL | SORT_FLAG_CASE);

                return ['dirs' => $dirs, 'files' => $files];
            },
            'read_file' => static function (string $serverKey, array $segments) use ($resolvePath): ?array {
                if ($segments === []) {
                    return null;
                }
                $file = $resolvePath($serverKey, $segments);
                if ($file === null || ! is_file($file) || ! is_readable($file)) {
                    return null;
                }
                $maxBytes = 8 * 1024 * 1024;
                $size = @filesize($file);
                $fh = @fopen($file, 'rb');
                if ($fh === false) {
                    return null;
                }
                try {
                    if (is_int($size) && $size > $maxBytes) {
                        fseek($fh, -$maxBytes, SEEK_END);
                    }
                    $bytes = (string) stream_get_contents($fh, $maxBytes);
                } finally {
                    fclose($fh);
                }

                return [
                    'name' => basename($file),
                    'bytes' => $bytes,
                ];
            },
        ];
    }

    /** Builds the injected operations array for `/civstaff lists` from a live {@see \Civ13\Civ13} instance. */
    public static function staffListsOps(\Civ13\Civ13 $civ13): array
    {
        return [
            'servers' => static function () use ($civ13): array {
                $out = [];
                foreach ($civ13->enabled_gameservers ?? [] as $server) {
                    $admins = $server->listadmins();
                    $bans = $server->listbans();
                    $out[] = [
                        'key' => (string) $server->key,
                        'name' => (string) ($server->name ?: $server->key),
                        'admins' => is_string($admins) && $admins !== '' ? $admins : null,
                        'bans' => is_string($bans) && $bans !== '' ? $bans : null,
                    ];
                }

                return $out;
            },
            'verified_count' => static function () use ($civ13): int {
                try {
                    return isset($civ13->verifier, $civ13->verifier->verified)
                        ? $civ13->verifier->verified->count()
                        : 0;
                } catch (\Throwable) {
                    return 0;
                }
            },
        ];
    }

    /** Builds the injected operations array for `/civ verify` from a live {@see \Civ13\Civ13} instance. */
    public static function verifyOps(\Civ13\Civ13 $civ13): array
    {
        return [
            'status' => static function (string $userId, ?\Discord\Parts\User\Member $member) use ($civ13): array {
                $civ13Ckey = null;
                if (isset($civ13->verifier)) {
                    try {
                        $entry = $civ13->verifier->get('discord', $userId);
                        if (is_array($entry) && is_string($entry['ss13'] ?? null) && trim($entry['ss13']) !== '') {
                            $civ13Ckey = trim($entry['ss13']);
                        }
                    } catch (\Throwable) {
                        $civ13Ckey = null;
                    }
                }

                $verifiedRoleId = $civ13->role_ids['Verified'] ?? null;
                $civ13Role = $member !== null && is_string($verifiedRoleId) && $verifiedRoleId !== '' && (
                    self::memberHasRank($civ13->role_ids ?? [], $member, ['Verified'])
                    || (isset($member->roles) && is_object($member->roles) && method_exists($member->roles, 'has') && $member->roles->has($verifiedRoleId))
                );

                $ss14RoleId = $civ13->role_ids['SS14 Verified'] ?? null;
                $ss14Available = isset($civ13->ss14verifier) && is_string($ss14RoleId) && $ss14RoleId !== '';
                $ss14Linked = false;
                $ss14Steps = ['discord' => false, 'ss14' => false, 'medal' => false];
                $dwaUrl = '';
                $ss14Url = '';

                if ($ss14Available) {
                    $civ14Cmd = new \Civ13\MessageCommand\Commands\Civ14Verify($civ13);
                    $dwaUrl = $civ14Cmd->dwaOAuthUrl();
                    $ss14Url = $civ14Cmd->ss14OAuthUrl();

                    $hasSs14Role = $member !== null && (
                        self::memberHasRank($civ13->role_ids ?? [], $member, ['SS14 Verified'])
                        || (isset($member->roles) && is_object($member->roles) && method_exists($member->roles, 'has') && $member->roles->has($ss14RoleId))
                    );
                    $inEndpoint = false;
                    try {
                        $inEndpoint = $civ13->ss14verifier->getEndpoint()->getIndex($userId) !== false;
                    } catch (\Throwable) {
                        $inEndpoint = false;
                    }
                    $ss14Linked = $hasSs14Role || ($member === null && $inEndpoint);
                    if (! $ss14Linked) {
                        $ss14Steps = $inEndpoint
                            ? ['discord' => true, 'ss14' => true, 'medal' => true]
                            : $civ14Cmd->stepsFor($userId);
                    }
                }

                $softbanned = isset($civ13->softbanned[$userId])
                    || ($civ13Ckey !== null && isset($civ13->softbanned[$civ13Ckey]));

                return [
                    'civ13_ckey' => $civ13Ckey,
                    'civ13_role' => $civ13Role,
                    'ss14_linked' => $ss14Linked,
                    'ss14_available' => $ss14Available,
                    'read_only' => (bool) ($civ13->verifier->readOnly ?? false),
                    'softbanned' => $softbanned,
                    'dwa_url' => $dwaUrl,
                    'ss14_url' => $ss14Url,
                    'ss14_steps' => $ss14Steps,
                ];
            },
            'issue_code' => static function (string $userId) use ($civ13): string {
                if (! isset($civ13->verifier, $civ13->verifier->inGame)) {
                    throw new \RuntimeException('In-game verification is not available right now.');
                }

                return \Civ13\InGameVerification::codeMessage($civ13->verifier->inGame->issue($userId));
            },
            'restore_civ13_role' => static function (?\Discord\Parts\User\Member $member, string $ckey) use ($civ13): PromiseInterface {
                $roleId = $civ13->role_ids['Verified'] ?? null;
                if ($member === null || ! is_string($roleId) || $roleId === '') {
                    return \React\Promise\reject(new \RuntimeException('Verified role is unavailable.'));
                }

                return $civ13->replaceDiscordRoles($member, [$roleId], "civ verify {$ckey}");
            },
            'process_byond' => static function (string $ckey, string $userId, ?\Discord\Parts\User\Member $member) use ($civ13): string {
                if (! isset($civ13->verifier)) {
                    return 'Verification is not available right now.';
                }
                $sanitized = \Civ13\Civ13::sanitizeInput($ckey);
                if ($sanitized === '') {
                    return 'Invalid ckey.';
                }
                if (isset($civ13->softbanned[$userId]) || isset($civ13->softbanned[$sanitized])) {
                    return 'This account is currently under investigation.';
                }

                return (string) $civ13->verifier->process($sanitized, $userId, $member);
            },
            'process_ss14' => static function (?\Discord\Parts\User\Member $member) use ($civ13): PromiseInterface {
                if ($member === null) {
                    return \React\Promise\resolve('Run `/civ verify` inside the Civ13 Discord server to complete SS14 verification.');
                }
                $roleId = $civ13->role_ids['SS14 Verified'] ?? null;
                $roleLabel = is_string($roleId) && $roleId !== '' ? '<@&'.$roleId.'>' : '**SS14 Verified**';
                if (isset($civ13->ss14verifier) && is_string($roleId) && $roleId !== '') {
                    try {
                        if ($civ13->ss14verifier->getEndpoint()->getIndex($member->id) !== false) {
                            return $civ13->addRoles($member, $roleId)
                                ->then(static fn (): string => 'You have been granted the '.$roleLabel.' role.');
                        }
                    } catch (\Throwable) {
                        // Fall through to full async verification.
                    }
                }

                return (new \Civ13\MessageCommand\Commands\Civ14Verify($civ13))->processAsync($member, $roleLabel);
            },
        ];
    }

    /** Builds the injected operations array for `/civ profile` from a live {@see \Civ13\Civ13} instance. */
    public static function profileOps(\Civ13\Civ13 $civ13): array
    {
        return [
            'resolve' => static function (string $callerId, ?string $query) use ($civ13): ?array {
                $ckey = null;
                $discordId = null;

                if ($query === null || trim($query) === '') {
                    try {
                        $entry = ($civ13->verifier ?? null)?->get('discord', $callerId);
                        if (is_array($entry) && is_string($entry['ss13'] ?? null) && trim($entry['ss13']) !== '') {
                            $ckey = \Civ13\Civ13::sanitizeInput($entry['ss13']);
                            $discordId = $callerId;
                        }
                    } catch (\Throwable) {
                        return null;
                    }
                } else {
                    $raw = trim($query);
                    if (preg_match('/^(?:<@!?)?([0-9]{17,20})>?$/D', $raw, $m) === 1) {
                        $discordId = $m[1];
                        try {
                            $entry = ($civ13->verifier ?? null)?->get('discord', $discordId);
                            if (is_array($entry) && is_string($entry['ss13'] ?? null) && trim($entry['ss13']) !== '') {
                                $ckey = \Civ13\Civ13::sanitizeInput($entry['ss13']);
                            }
                        } catch (\Throwable) {
                            return null;
                        }
                    } else {
                        $ckey = \Civ13\Civ13::sanitizeInput($raw);
                        if ($ckey === '') {
                            return null;
                        }
                        try {
                            $entry = ($civ13->verifier ?? null)?->get('ss13', $ckey);
                            if (is_array($entry) && is_string($entry['discord'] ?? null) && preg_match('/^[0-9]{17,20}$/D', $entry['discord']) === 1) {
                                $discordId = $entry['discord'];
                            }
                        } catch (\Throwable) {
                            $discordId = null;
                        }
                    }
                }

                if ($ckey === null || $ckey === '') {
                    return null;
                }

                // Read cached BYOND account age only so profile lookups never make blocking HTTP requests.
                $age = isset($civ13->ages[$ckey]) && is_string($civ13->ages[$ckey]) && trim($civ13->ages[$ckey]) !== ''
                    ? trim($civ13->ages[$ckey])
                    : null;

                $faction = null;
                $avatarUrl = null;
                if ($discordId !== null && isset($civ13->discord, $civ13->discord->guilds) && ($civ13->civ13_guild_id ?? '') !== '') {
                    $guild = $civ13->discord->guilds->get('id', $civ13->civ13_guild_id);
                    $member = ($guild !== null && is_object($guild->members ?? null) && method_exists($guild->members, 'get'))
                        ? $guild->members->get('id', $discordId)
                        : null;
                    if ($member !== null) {
                        $candidateAvatar = $member->user->avatar ?? $member->avatar ?? null;
                        if (is_string($candidateAvatar) && preg_match('#^https?://#i', $candidateAvatar) === 1) {
                            $avatarUrl = $candidateAvatar;
                        }
                        foreach (\Civ13\Civ13::faction_teams as $teamName) {
                            $teamRoleId = $civ13->role_ids[$teamName] ?? null;
                            if (is_string($teamRoleId) && $teamRoleId !== '' && (
                                self::memberHasRank($civ13->role_ids ?? [], $member, [$teamName])
                                || (isset($member->roles) && is_object($member->roles) && method_exists($member->roles, 'has') && $member->roles->has($teamRoleId))
                            )) {
                                $faction = $teamName;
                                break;
                            }
                        }
                    }
                }

                return [
                    'ckey' => $ckey,
                    'discord_id' => $discordId,
                    'age' => $age,
                    'faction' => $faction,
                    'avatar_url' => $avatarUrl,
                ];
            },
            'servers' => static fn (): array => self::civ13Servers($civ13),
            'stats' => static function (string $ckey, string $serverKey) use ($civ13): array {
                $server = $civ13->enabled_gameservers[$serverKey] ?? null;
                $basedir = ($server !== null && isset($server->basedir) && is_string($server->basedir) && $server->basedir !== '')
                    ? $server->basedir
                    : null;

                $rankScore = null;
                $rankPos = null;
                $rankTotal = 0;
                $medals = [];
                $roundsPlayed = 0;

                if ($basedir !== null) {
                    $entries = self::readRankingEntries($basedir.\Civ13\Civ13::ranking_path);
                    $rankTotal = count($entries);
                    foreach ($entries as $i => $entry) {
                        if ($entry['ckey'] === $ckey) {
                            $rankScore = $entry['score'];
                            $rankPos = $i + 1;
                            break;
                        }
                    }
                    $medals = self::readMedals($basedir.\Civ13\Civ13::awards, $ckey);
                }

                if ($server !== null && method_exists($server, 'getRounds')) {
                    try {
                        $roundsPlayed = count($server->getRounds([$ckey]));
                    } catch (\Throwable) {
                        $roundsPlayed = 0;
                    }
                }

                // Karma snapshots are strictly staff-only (KarmaSnapshot); never expose them on public profiles.
                return [
                    'rank_score' => $rankScore,
                    'rank_position' => $rankPos,
                    'rank_total' => $rankTotal,
                    'medals' => $medals,
                    'rounds_played' => $roundsPlayed,
                    'activity_hours' => null,
                    'karma' => null,
                ];
            },
        ];
    }

    /** Builds the injected operations array for `/civ leaderboard` from a live {@see \Civ13\Civ13} instance. */
    public static function leaderboardOps(\Civ13\Civ13 $civ13): array
    {
        return [
            'servers' => static fn (): array => self::civ13Servers($civ13),
            'entries' => static function (string $serverKey) use ($civ13): array {
                $server = $civ13->enabled_gameservers[$serverKey] ?? null;
                if ($server === null || ! isset($server->basedir) || ! is_string($server->basedir) || $server->basedir === '') {
                    return [];
                }

                return self::readRankingEntries($server->basedir.\Civ13\Civ13::ranking_path);
            },
            'caller_ckey' => static function (string $userId) use ($civ13): ?string {
                try {
                    $entry = ($civ13->verifier ?? null)?->get('discord', $userId);
                    if (is_array($entry) && is_string($entry['ss13'] ?? null) && trim($entry['ss13']) !== '') {
                        return \Civ13\Civ13::sanitizeInput($entry['ss13']) ?: null;
                    }
                } catch (\Throwable) {
                    return null;
                }

                return null;
            },
        ];
    }

    /** @return list<array{key: string, name: string}> */
    private static function civ13Servers(\Civ13\Civ13 $civ13): array
    {
        $out = [];
        foreach ($civ13->enabled_gameservers ?? [] as $server) {
            if (isset($server->key) && is_string($server->key) && $server->key !== '') {
                $out[] = [
                    'key' => $server->key,
                    'name' => (string) ($server->name ?? $server->key),
                ];
            }
        }

        return $out;
    }

    /**
     * Reads a Civ13 `ranking.txt` file (read-only) and returns entries sorted descending by score.
     *
     * @return list<array{ckey: string, score: float}>
     */
    public static function readRankingEntries(string $path): array
    {
        if (! is_file($path) || ! ($fh = @fopen($path, 'r'))) {
            return [];
        }
        $byCkey = [];
        while (($line = fgets($fh, 4096)) !== false) {
            $fields = explode(';', trim($line));
            if (count($fields) !== 2 || ! is_numeric($fields[0]) || preg_match('/^[a-z0-9]{1,64}$/D', $fields[1]) !== 1) {
                continue;
            }
            $score = (float) $fields[0];
            $ckey = $fields[1];
            if (! isset($byCkey[$ckey]) || $score > $byCkey[$ckey]) {
                $byCkey[$ckey] = $score;
            }
        }
        fclose($fh);

        $entries = [];
        foreach ($byCkey as $ckey => $score) {
            $entries[] = ['ckey' => $ckey, 'score' => $score];
        }
        usort($entries, static fn (array $a, array $b): int => ($b['score'] <=> $a['score']) ?: strcmp($a['ckey'], $b['ckey']));

        return $entries;
    }

    /**
     * Reads a Civ13 `SQL/awards.txt` file (read-only) and extracts medals awarded to `$ckey`.
     *
     * @return list<array{name: string, detail?: string, date?: string}>
     */
    public static function readMedals(string $path, string $ckey): array
    {
        if (! is_file($path) || ! ($fh = @fopen($path, 'r'))) {
            return [];
        }
        $medals = [];
        while (($line = fgets($fh, 4096)) !== false) {
            $fields = explode(';', trim($line));
            if (! isset($fields[5]) || $fields[0] !== $ckey) {
                continue;
            }
            $name = trim($fields[2]);
            if ($name === '') {
                continue;
            }
            $item = ['name' => $name];
            $detailParts = array_values(array_filter(
                [trim($fields[1]), trim($fields[4])],
                static fn (string $v): bool => $v !== ''
            ));
            if ($detailParts !== []) {
                $item['detail'] = implode(' — ', $detailParts);
            }
            $date = trim($fields[5]);
            if ($date !== '') {
                $item['date'] = $date;
            }
            $medals[] = $item;
        }
        fclose($fh);

        return $medals;
    }
}
