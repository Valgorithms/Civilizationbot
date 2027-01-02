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

use function React\Promise\all;
use function React\Promise\reject;
use function React\Promise\resolve;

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
    /** @var array<string, array{count: int, schema: array, normalized: array}> */
    private array $reconcileCache = [];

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
        foreach ([
            'staff_panel' => Actions\StaffPanel::class,
            'staff_player' => Actions\StaffPlayer::class,
            'staff_logs' => Actions\StaffLogs::class,
            'staff_lists' => Actions\StaffLists::class,
            'staff_poll' => Actions\StaffPoll::class,
            'verify' => Actions\Verify::class,
            'profile' => Actions\PlayerProfile::class,
            'leaderboard' => Actions\Leaderboard::class,
        ] as $serviceKey => $actionClass) {
            if (isset($services[$serviceKey])) {
                $this->registry->add(new $actionClass($services[$serviceKey]));
            }
        }
        $this->registry->add(...$actions);
        if (isset($services['help'])) {
            $public = array_filter($this->registry->all(), fn (Action $action): bool => $this->registry->rootFor($action) === $this->registry->playerRoot && ! $action instanceof Actions\Menu);
            $services['help']->useCommands(array_values(array_map(fn (Action $action): array => [
                'command' => '/' . $this->registry->playerRoot . ' ' . implode(' ', $action->path()),
                'description' => $action->description(),
            ], $public)));
        }
    }

    /** @return list<string> Message-handler names the hub adds itself; never offered as older commands. */
    private function ownRoutes(): array
    {
        $routes = [$this->registry->playerRoot, $this->registry->playerRoot . ' ', $this->registry->staffRoot . ' '];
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

    public static function charactersFor(\Civ13\Civ13 $civ13, string $discordId): PromiseInterface { return StaffOpsFactory::charactersFor($civ13, $discordId); }
    public static function serverNames(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::serverNames($civ13); }
    public static function playerHelp(\Civ13\Civ13 $civ13): \Civ13\World\PlayerHelp { return StaffOpsFactory::playerHelp($civ13); }
    public static function groupFiles(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::groupFiles($civ13); }
    public static function groupRoot(\Civ13\Civ13 $civ13): PromiseInterface { return StaffOpsFactory::groupRoot($civ13); }
    public static function hasFortressServer(\Civ13\Civ13 $civ13): bool { return StaffOpsFactory::hasFortressServer($civ13); }
    public static function fortressGroupRoot(\Civ13\Civ13 $civ13): PromiseInterface { return StaffOpsFactory::fortressGroupRoot($civ13); }
    public static function fortressLobbyDir(\Civ13\Civ13 $civ13): ?string { return StaffOpsFactory::fortressLobbyDir($civ13); }
    public static function fortressPlay(\Civ13\Civ13 $civ13): \Civ13\World\FortressPlay { return StaffOpsFactory::fortressPlay($civ13); }
    public static function staffPanelOps(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::staffPanelOps($civ13); }
    public static function staffPlayerOps(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::staffPlayerOps($civ13); }
    public static function staffLogsOps(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::staffLogsOps($civ13); }
    public static function staffListsOps(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::staffListsOps($civ13); }
    public static function verifyOps(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::verifyOps($civ13); }
    public static function profileOps(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::profileOps($civ13); }
    public static function leaderboardOps(\Civ13\Civ13 $civ13): array { return StaffOpsFactory::leaderboardOps($civ13); }
    public static function readRankingEntries(string $path): array { return StaffOpsFactory::readRankingEntries($path); }
    public static function readMedals(string $path, string $ckey): array { return StaffOpsFactory::readMedals($path, $ckey); }

    public static function refreshWebProfiles(\Civ13\Civ13 $civ13, \Civ13\Character\WebProfiles $web): void
    {
        if (! isset($civ13->loop)) {
            return;
        }
        $civ13->loop->addPeriodicTimer(\Civ13\Character\WebProfiles::REFRESH_SECONDS, static function () use ($civ13, $web): void {
            self::groupRoot($civ13)->then(static function (?string $root) use ($web) {
                if (! $root) {
                    return null;
                }
                $chain = resolve(null);
                foreach ($web->ckeys() as $ckey) {
                    $chain = $chain->then(static fn () => \Civ13\Character\CharacterRecords::slots($root, $ckey)->then(static fn (array $slots) => $web->publish($ckey, $slots)))
                        ->then(null, static fn () => null);
                }

                return $chain;
            })->then(null, static fn (\Throwable $e) => $civ13->logger->warning('[WEB PROFILE] Refresh failed: ' . $e->getMessage()));
        });
    }

    public static function forBot(\Civ13\Civ13 $civ13): self
    {
        $bridge = \Civ13\World\AgentBridge::create($civ13->loop, static fn (): PromiseInterface => self::groupRoot($civ13));
        $web = \Civ13\Character\WebProfiles::forBot($civ13);
        self::refreshWebProfiles($civ13, $web);

        return new self(
            static fn ($member, array $ranks): bool => self::memberHasRank($civ13->role_ids, $member, $ranks),
            [
                'command_root' => $civ13->command_root ?? Registry::ROOT,
                'status' => static fn () => $civ13->createServerstatusCard(),
                'lookup' => static function (string $id) use ($civ13): ?array {
                    try {
                        return ($civ13->verifier ?? null)?->get('discord', $id) ?: null;
                    } catch (\Throwable) {
                        throw new \InvalidArgumentException("The verified list isn't available right now. Try again in a few minutes.");
                    }
                },
                'prefix' => $civ13->command_symbol,
                'servers' => self::serverNames($civ13),
                'characters' => static fn (string $discordId): PromiseInterface => self::charactersFor($civ13, $discordId),
                'web' => $web,
                'world' => static fn (): PromiseInterface => self::groupRoot($civ13)->then(static fn (?string $root) => $root ? \Civ13\World\WorldStatus::read($root) : null),
                'boards' => new \Civ13\World\WorkBoards($bridge, static fn (string $id): PromiseInterface => self::charactersFor($civ13, $id)),
                'ai' => new \Civ13\World\AiJobs($bridge),
                'pictures' => \Civ13\World\ViewPictures::create($civ13->loop, $bridge, static fn (): PromiseInterface => self::groupRoot($civ13)),
                'mail' => new \Civ13\World\Mail($bridge),
                'notices' => \Civ13\World\Notices::forBot($civ13),
                'help' => self::playerHelp($civ13),
                'entry' => $civ13->discordEntry(),
                'entry_relayed' => isset($civ13->verifier->readOnly) && $civ13->verifier->readOnly,
                'staff_panel' => StaffOpsFactory::staffPanelOps($civ13),
                'staff_player' => StaffOpsFactory::staffPlayerOps($civ13),
                'staff_logs' => StaffOpsFactory::staffLogsOps($civ13),
                'staff_lists' => StaffOpsFactory::staffListsOps($civ13),
                'staff_poll' => static fn (): \Discord\Discord => $civ13->discord,
                'verify' => StaffOpsFactory::verifyOps($civ13),
                'profile' => StaffOpsFactory::profileOps($civ13),
                'leaderboard' => StaffOpsFactory::leaderboardOps($civ13),
            ] + (self::hasFortressServer($civ13) ? ['fortress' => self::fortressPlay($civ13)] : []) + [
                'messages' => static fn (Invocation $invocation, string $content) => Legacy\HubMessage::make([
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

    public function attachDiscord(object $discord): void
    {
        foreach ($this->registry->all() as $action) {
            $discord->listenCommand(
                [$this->registry->rootFor($action), ...$action->path()],
                fn (Interaction $interaction) => $this->router->handleSlash($interaction, $action)->then(null, fn (\Throwable $e) => $this->logDelivery($interaction, $e)),
                $action instanceof Completes ? function (Interaction $interaction, $option = null) use ($action) {
                    $this->suggest($interaction, $action, $option);

                    return null;
                } : null
            );
        }
        $discord->on(\Discord\WebSockets\Event::INTERACTION_CREATE, fn (Interaction $interaction) => $this->router->handle($interaction)?->then(null, fn (\Throwable $e) => $this->logDelivery($interaction, $e)));
    }

    public function suggest(Interaction $interaction, Completes $action, ?object $option = null): PromiseInterface
    {
        $field = (string) ($option->name ?? '');
        $typed = (string) ($option->value ?? '');
        $raw = $interaction->getRawAttributes();
        $userId = (string) (ComponentWalker::field($raw['member'] ?? null, 'user')['id'] ?? ComponentWalker::field($raw['user'] ?? null, null)['id'] ?? $interaction->user->id ?? '');
        try {
            $found = $userId !== '' && $field !== '' ? resolve($action->complete($field, $typed, $userId)) : resolve([]);
        } catch (\Throwable $e) {
            $found = reject($e);
        }

        return $found
            ->then(fn ($choices) => CharacterSlots::clean(is_array($choices) ? $choices : []), function (\Throwable $e) use ($field) {
                $this->logger?->debug("Autocomplete for `$field` gave no suggestions: {$e->getMessage()}");

                return [];
            })
            ->then(fn (array $choices) => $interaction->autoCompleteResult($choices))
            ->then(null, fn (\Throwable $e) => $this->logDelivery($interaction, $e));
    }

    private function logDelivery(Interaction $interaction, \Throwable $e): void
    {
        $this->logger?->warning('Command reply not delivered for `' . ($interaction->data->custom_id ?? $interaction->data->name ?? '?') . "`: {$e->getMessage()}");
    }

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
                continue;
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

    public static function hubMessage(Invocation $invocation, string $content): Legacy\HubMessage
    {
        return Legacy\HubMessage::make([
            'content' => $content,
            'member' => $invocation->member,
            'user_id' => $invocation->userId,
            'guild_id' => $invocation->guildId,
            'channel_id' => $invocation->channelId,
        ]);
    }

    public function prefix(Message $message, string $root, string $text): PromiseInterface
    {
        $playerRoot = $this->registry->playerRoot;
        $staffRoot = $this->registry->staffRoot;
        $base = new Invocation(Invocation::SOURCE_PREFIX, (string) ($message->author->id ?? ''), $message->member ?? null, [], $message->guild_id ?? null, $message->channel_id ?? null);
        if (trim($text) === '') {
            return $message->reply($this->hub->home($base->member)->toMessage());
        }
        if (! $parsed = $this->parser->parse($root, $text)) {
            return $message->reply(Reply::error("There's no `$root " . strtok(trim($text), ' ') . "` command. Try `{$playerRoot} help` or `menu`.")->toMessage());
        }

        $action = $parsed['action'];
        if ($action->ephemeral() && $this->registry->rootFor($action) === $staffRoot) {
            return $message->reply(Reply::text("Staff results are private. Use `/{$staffRoot} " . implode(' ', $action->path()) . "` or the menu (`/{$playerRoot} menu`).")->toMessage());
        }

        return $this->router->runPrefix($action, $base, $parsed['raw'])
            ->then(static function (Reply $reply) use ($message) {
                $sent = $message->reply($reply->toMessage());
                foreach ($reply->more() as $part) {
                    $sent = $sent->then(static fn () => $message->channel->sendMessage($part->toMessage()));
                }

                return $sent;
            });
    }

    public function reconcile(object $commands, callable $save, ?callable $unchanged = null): PromiseInterface
    {
        $saves = [];
        $actionCount = count($this->registry->all());
        foreach ($this->registry->roots() as $root) {
            if (! isset($this->reconcileCache[$root]) || $this->reconcileCache[$root]['count'] !== $actionCount) {
                $schema = $this->registry->schema($root);
                $this->reconcileCache[$root] = [
                    'count' => $actionCount,
                    'schema' => $schema,
                    'normalized' => self::normalize($schema),
                ];
            }
            $schema = $this->reconcileCache[$root]['schema'];
            if (! $schema['options']) {
                continue;
            }
            $existing = $commands->get('name', $root);
            $current = $existing ? ComponentWalker::toArrayTree($existing) : null;
            if (is_array($current) && self::normalize($current) === $this->reconcileCache[$root]['normalized']) {
                if ($unchanged !== null) {
                    $unchanged($root);
                }
                continue;
            }
            if ($existing) {
                $schema['id'] = $existing->id;
            }
            $saves[] = resolve($save($schema))->then(static fn () => $root);
        }

        return all($saves);
    }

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
            $out['choices'] = array_map(static fn ($c): array => [(string) $c['name'], (string) $c['value']], array_values((array) $node['choices']));
        }
        if (! empty($node['options'])) {
            $out['options'] = array_map(static fn ($o): array => self::normalize((array) $o), array_values((array) $node['options']));
        }

        return $out;
    }
}
