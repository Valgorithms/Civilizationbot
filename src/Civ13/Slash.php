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

use Byond\Byond;
use Civ13\Exceptions\MissingSystemPermissionException;
use Civ13\MessageCommand\Commands\Civ14Verify;
//use Civ14\GameServer as SS14GameServer;
use Discord\Builders\MessageBuilder;
use Discord\Discord;
use React\Promise\PromiseInterface;
use Discord\Parts\Channel\Message;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\Interactions\Command\Command;
use Discord\Parts\Interactions\Command\Option;
use Discord\Parts\User\Member;
use Discord\Parts\Permissions\RolePermission;
use Discord\Repository\Guild\GuildCommandRepository;
use Discord\Repository\Interaction\GlobalCommandRepository;
use Monolog\Logger;

use function React\Promise\resolve;
use function React\Promise\reject;

class Slash
{
    public Civ13 $civ13;
    public Discord $discord;
    public Logger $logger;
    private bool $setup = false;
    private ?\Civ13\Safehouse\DiscordRoute $safehouseRoute = null;
    /** `/civ`, `/civstaff`, their prefix forms and the Components V2 hub. */
    public ?\Civ13\Command\CommandService $commands = null;

    /** @param Civ13 $civ13 The bot instance; its `discord` and `logger` are bound by reference. */
    public function __construct(Civ13 &$civ13)
    {
        $this->civ13 = &$civ13;
        $this->discord = &$civ13->discord;
        $this->logger = &$civ13->logger;
        $this->afterConstruct();
    }
    /*
    * This function is called after the constructor is finished.
    * It is used to load the files, start the timers, and start handling events.
    */
    protected function afterConstruct(): void
    {
        if (($this->civ13->options['safehouse_enabled'] ?? false) === true) {
            $gateway = $this->civ13->options['safehouse_gateway'] ?? null;
            if (!$gateway instanceof \Civ13\Safehouse\AsyncGateway || $this->civ13->civ13_guild_id === '') {
                throw new \LogicException('Enabled safehouse requires an injected async gateway and configured guild');
            }
            $this->safehouseRoute = new \Civ13\Safehouse\DiscordRoute($gateway, $this->civ13->civ13_guild_id, true);
            $this->discord->listenCommand('safehouse', fn (Interaction $interaction): PromiseInterface => $this->safehouseRoute->handle($interaction));
        }
        $this->attachCommandHub();
        $this->__declareListeners();
        $fn = function () {
            $this->logger->info('Setting up Interaction commands...');
            $this->setup();
            if ($application_commands = $this->discord->__get('application_commands')) {
                if ($names = array_map(fn ($command) => $command->getName(), $application_commands)) {
                    $this->logger->debug(sprintf('[APPLICATION COMMAND LIST] `%s`', implode('`, `', $names)));
                }
            }
        };
        $this->civ13->ready
            ? $fn()
            : $this->discord->once('init', fn () => $fn());
    }
    /** Builds the command registry and attaches its slash, prefix and hub routes; a failure leaves the rest of the bot running. */
    private function attachCommandHub(): void
    {
        try {
            $this->commands = \Civ13\Command\CommandService::forBot($this->civ13);
            $this->commands->attachDiscord($this->discord);
            if (isset($this->civ13->messageServiceManager)) {
                $this->commands->attachPrefix($this->civ13->messageServiceManager->messageHandler);
                $this->logger->info('Command menu: '.$this->commands->attachLegacy($this->civ13->messageServiceManager->messageHandler).' older commands added');
            }
        } catch (\Throwable $e) {
            $this->commands = null;
            $this->logger->error("Command hub inactive: {$e->getMessage()}");
        }
    }
    /**
     * Sets up the bot by updating commands, guild commands, and declaring listeners.
     */
    private function setup(): PromiseInterface
    {
        if ($this->setup) {
            return reject(new \LogicException('Slash commands already setup'));
        }
        $this->__updateCommands();
        $this->__updateGuildCommands();
        $this->setup = true;

        return resolve(null);
    }
    /**
     * Saves a command to the specified repository.
     *
     * @param  GlobalCommandRepository|GuildCommandRepository $commands The repository to save the command to.
     * @param  Command                                        $command  The command to save.
     * @return PromiseInterface<Command>                      A promise that resolves when the command is saved.
     */
    private function save(GlobalCommandRepository|GuildCommandRepository $commands, Command $command): PromiseInterface
    {
        $tracked = \Civ13\Command\RegistrationLog::track($this->logger, self::scope($commands), ['name' => $command->name, 'type' => $command->type, 'id' => $command->id], fn () => $commands->save($command));

        return $this->civ13->then($tracked)->then($this->civ13->onFulfilledDefault, $this->civ13->onRejectedDefault);
    }

    /** `global` or `guild`, for registration log lines. */
    private static function scope(GlobalCommandRepository|GuildCommandRepository $commands): string
    {
        return $commands instanceof GuildCommandRepository ? 'guild' : 'global';
    }

    /** Responds to `$interaction`, automatically switching to an embed (>2000 chars) or a file attachment (>4096 chars) for long content. */
    public function respondWithMessage(Interaction $interaction, MessageBuilder|string $content, bool $ephemeral = false, string $file_name = 'message.txt') : PromiseInterface
    {
        if ($content instanceof MessageBuilder) {
            return $interaction->respondWithMessage($content, $ephemeral);
        }
        $builder = Civ13::createBuilder();
        if (strlen($content) <= 2000) {
            return $interaction->respondWithMessage($builder->setContent($content), $ephemeral)->then($this->civ13->onFulfilledDefault, $this->civ13->onRejectedDefault);
        }
        if (strlen($content) <= 4096) {
            return $interaction->respondWithMessage($builder->addEmbed($this->civ13->createEmbed()->setDescription($content)), $ephemeral)->then($this->civ13->onFulfilledDefault, $this->civ13->onRejectedDefault);
        }

        return $interaction->respondWithMessage($builder->addFileFromContent($file_name, $content), $ephemeral)->then($this->civ13->onFulfilledDefault, $this->civ13->onRejectedDefault);
    }

    /** Sends a follow-up to `$interaction`, automatically switching to an embed (>2000 chars) or a file attachment (>4096 chars) for long content. */
    public function sendFollowUpMessage(Interaction $interaction, MessageBuilder|string $content, bool $ephemeral = false, string $file_name = 'message.txt') : PromiseInterface
    {
        if ($content instanceof MessageBuilder) {
            return $interaction->sendFollowUpMessage($content, $ephemeral);
        }
        $builder = Civ13::createBuilder();
        if (strlen($content) <= 2000) {
            return $interaction->sendFollowUpMessage($builder->setContent($content), $ephemeral)->then($this->civ13->onFulfilledDefault, $this->civ13->onRejectedDefault);
        }
        if (strlen($content) <= 4096) {
            return $interaction->sendFollowUpMessage($builder->addEmbed($this->civ13->createEmbed()->setDescription($content)), $ephemeral)->then($this->civ13->onFulfilledDefault, $this->civ13->onRejectedDefault);
        }

        return $interaction->sendFollowUpMessage($builder->addFileFromContent($file_name, $content), $ephemeral)->then($this->civ13->onFulfilledDefault, $this->civ13->onRejectedDefault);
    }

    /** Freshens the global application command list, ensures the built-in `ping` command exists and runs any registered `ready_slash` callbacks. */
    private function __updateCommands(): void
    {
        $this->discord->application->commands->freshen()->then(function (GlobalCommandRepository $commands): void {
            if ($this->safehouseRoute !== null) {
                $schema = \Civ13\Safehouse\Controller::schema();
                if ($existing = $commands->get('name', 'safehouse')) {
                    $schema['id'] = $existing->id;
                }
                // Reconcile only this named command; never bulk overwrite.
                $this->save($commands, new Command($this->discord, $schema));
            }
            if ($this->commands !== null) {
                try {
                    // Saved only when the schema changed, to spare the daily create budget.
                    $this->commands->reconcile($commands, fn (array $schema) => $this->save($commands, new Command($this->discord, $schema)), fn (string $name) => \Civ13\Command\RegistrationLog::unchanged($this->logger, 'global', ['name' => $name], 'schema unchanged, not saved'))
                        ->then(null, fn (\Throwable $e) => $this->logger->error("Command hub schema not saved: {$e->getMessage()}"));
                } catch (\Throwable $e) {
                    $this->logger->error("Command hub schema not saved: {$e->getMessage()}");
                }
            }
            if ($names = array_map(fn (Command $command) => $command->name, iterator_to_array($commands))) {
                $this->logger->debug(sprintf('[GLOBAL APPLICATION COMMAND LIST] `%s`', implode('`, `', $names)));
            }

            // if ($command = $commands->get('name', 'ping')) $commands->delete($command);
            if (! $commands->get('name', 'ping')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'ping',
                    'description' => 'Replies with Pong!',
                ]));
            }

            // if ($command = $commands->get('name', 'help')) $commands->delete($command);
            if (! $commands->get('name', 'help')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'help',
                    'description' => 'View a list of available commands',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                ]));
            }

            if ($command = $commands->get('name', 'pull')) {
                $commands->delete($command);
            }
            /*if (! $commands->get('name', 'pull')) $this->save($commands, new Command($this->discord, [
                    'name'                       => 'pull',
                    'description'                => "Update the bot's code",
                    'contexts'                   => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['view_audit_log' => true]),
            ]));*/

            if ($command = $commands->get('name', 'update')) {
                $commands->delete($command);
            }
            /*if (! $commands->get('name', 'update')) $this->save($commands, new Command($this->discord, [
                    'name'                       => 'update',
                    'description'                => "Update the bot's dependencies",
                    'contexts'                   => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['view_audit_log' => true]),
            ]));*/

            if ($command = $commands->get('name', 'stats')) {
                $commands->delete($command);
            }
            /*if (! $commands->get('name', 'stats')) $this->save($commands, new Command($this->discord, [
                'name'                       => 'stats',
                'description'                => 'Get runtime information about the bot',
                'contexts'                   => [Interaction::CONTEXT_TYPE_GUILD],
                'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
            ]));*/

            if ($command = $commands->get('name', 'invite')) {
                $commands->delete($command);
            }
            /*if (! $commands->get('name', 'invite')) $this->save($commands, new Command($this->discord, [
                    'name'                       => 'invite',
                    'description'                => 'Bot invite link',
                    'contexts'                   => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['manage_guild' => true]),
            ]));*/

            // if ($command = $commands->get('name', 'players')) $commands->delete($command);
            if (! $commands->get('name', 'players')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'players',
                    'description' => 'Show Space Station 13 server information',
                ]));
            }

            // if ($command = $commands->get('name', 'ckey')) $commands->delete($command);
            if (! $commands->get('name', 'ss14')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'ss14',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                ]));
            }
            
            // if ($command = $commands->get('name', 'ckey')) $commands->delete($command);
            if (! $commands->get('name', 'ckey')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'ckey',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                ]));
            }

            // if ($command = $commands->get('name', 'ckeyinfo')) $commands->delete($command);
            if (! $commands->get('name', 'ckeyinfo')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'ckeyinfo',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['view_audit_log' => true]),
                ]));
            }

            // if ($command = $commands->get('name', 'bancheck')) $commands->delete($command);
            if (! $commands->get('name', 'bancheck')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'bancheck',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                ]));
            }

            // if ($command = $commands->get('name', 'bancheck_ckey')) $commands->delete($command);
            if (! $commands->get('name', 'bancheck_ckey')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'bancheck_ckey',
                    'description' => 'Check if a ckey is banned on the server',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                    'options' => [
                        [
                            'name' => 'ckey',
                            'description' => 'Byond.com username',
                            'type' => Option::STRING,
                            'required' => true,
                        ],
                    ],
                ]));
            }

            // if ($command = $commands->get('name', 'bansearch')) $commands->delete($command);
            if (! $commands->get('name', 'bansearch_centcom')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'bansearch_centcom',
                    'description' => 'Check if a ckey is banned on centcom.melonmesa.com',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'options' => [
                        [
                            'name' => 'ckey',
                            'description' => 'Byond.com username',
                            'type' => Option::STRING,
                            'required' => true,
                        ],
                    ],
                ]));
            }

            // if ($command = $commands->get('name', 'unverify')) $commands->delete($command);
            if (! $commands->get('name', 'unverify')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'unverify',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['administrator' => true]),
                ]));
            }

            // if ($command = $commands->get('name', 'ban')) $commands->delete($command);
            if (! $commands->get('name', 'ban')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'ban',
                    'description' => 'Ban a ckey from the Civ13.com servers',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                    'options' => [
                        [
                            'name' => 'ckey',
                            'description' => 'The byond username being banned',
                            'type' => Option::STRING,
                            'required' => true,
                        ],
                        [
                            'name' => 'duration',
                            'description' => 'How long to ban the user for (e.g. 999 years)',
                            'type' => Option::STRING,
                            'required' => true,
                        ],
                        [
                            'name' => 'reason',
                            'description' => 'Why the user is being banned',
                            'type' => Option::STRING,
                            'required' => true,
                        ],
                    ],
                ]));
            }

            if ($command = $commands->get('name', 'panic_bunker')) {
                $commands->delete($command);
            }
            /*if (! $commands->get('name', 'panic_bunker')) $this->save($commands, new Command($this->discord, [
                'name'                       => 'panic_bunker',
                'description'                => 'Toggles the panic bunker',
                'contexts'                   => [Interaction::CONTEXT_TYPE_GUILD],
                'default_member_permissions' => (string) new RolePermission($this->discord, ['manage_guild' => true]),
            ]));*/

            // if ($command = $commands->get('name', 'join_campaign')) $commands->delete($command);
            if (! $commands->get('name', 'join_campaign')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'join_campaign',
                    'description' => 'Get a role to join the campaign',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                ]));
            }

            // if ($command = $commands->get('name', 'assign_faction')) $commands->delete($command);
            $choices = array_map(fn ($faction) => ['name' => $faction, 'value' => $faction], Civ13::faction_teams);
            $choices[] = ['name' => 'Random', 'value' => 'random'];
            $choices[] = ['name' => 'None', 'value' => 'none'];
            if (! $commands->get('name', 'assign_faction')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'assign_faction',
                    'description' => 'Assign someone to a faction',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'options' => [
                        [
                            'name' => 'ckey',
                            'description' => 'Byond username (or Discord ID)',
                            'type' => Option::STRING,
                            'required' => true,
                        ],
                        [
                            'name' => 'team',
                            'description' => 'Team to assign the user to',
                            'type' => Option::STRING,
                            'required' => true,
                            'choices' => $choices,
                        ],
                    ],
                ]));
            }

            /* Deprecated, use the /rankme or chat command instead
            if ($command = $commands->get('name', 'rank')) $commands->delete($command);
            if (! $commands->get('name', 'rank')) $this->save($commands, new Command($this->discord, [
                'type'     => Command::USER,
                'name'     => 'rank',
                'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
            ]));*/

            /* Deprecated, use the chat command instead
            if ($command = $commands->get('name', 'medals')) $commands->delete($command);
            if (! $commands->get('name', 'medals')) $this->save($commands, new Command($this->discord, [
                'type'     => Command::USER,
                'name'     => 'medals',
                'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
            ]));
            */

            /* Deprecated, use the chat command instead
            if ($command = $commands->get('name', 'brmedals')) $commands->delete($command);
            if (! $commands->get('name', 'brmedals')) $this->save($commands, new Command($this->discord, [
                'type'     => Command::USER,
                'name'     => 'brmedals',
                'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
            ]));*/

            if (! empty($this->civ13->functions['ready_slash'])) {
                foreach (array_values($this->civ13->functions['ready_slash']) as $func) {
                    $func($this, $commands);
                }
            } // Will be deprecated in the future
            //else $this->logger->debug('No ready slash functions found!');
        });
    }
    /** Freshens the Civ13 guild command list and (re)declares the guild-scoped interaction commands. */
    private function __updateGuildCommands(): void
    {
        if (!$guild = $this->discord->guilds->get('id', $this->civ13->civ13_guild_id)) {
            $this->logger->warning('Configured guild unavailable; guild command registration skipped');
            return;
        }
        $guild->commands->freshen()->then(function (GuildCommandRepository $commands): void {
            if ($names = array_map(fn (Command $command) => $command->name, iterator_to_array($commands))) {
                $this->logger->debug(sprintf('[GUILD APPLICATION COMMAND LIST] `%s`', implode('`, `', $names)));
            }
            
            // if ($command = $commands->get('name', 'unban')) $commands->delete($command);
            if (! $commands->get('name', 'unban')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'unban',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                ]));
            }

            // if ($command = $commands->get('name', 'parole')) $commands->delete($command);
            if (! $commands->get('name', 'parole')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'parole',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                ]));
            }
            
            /* Deprecated
            if ($command = $commands->get('name', 'permitted')) $commands->delete($command);
            if (! $commands->get('name', 'permitted')) $this->save($commands, new Command($this->discord, [
                'type'                       => Command::USER,
                'name'                       => 'permitted',
                'contexts'                   => [Interaction::CONTEXT_TYPE_GUILD],
                'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
            ]));*/

            // if ($command = $commands->get('name', 'permit')) $commands->delete($command);
            if (! $commands->get('name', 'permit')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'permit',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                ]));
            }

            // if ($command = $commands->get('name', 'revoke')) $commands->delete($command);
            if (! $commands->get('name', 'revoke')) {
                $this->save($commands, new Command($this->discord, [
                    'type' => Command::USER,
                    'name' => 'revoke',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                    'default_member_permissions' => (string) new RolePermission($this->discord, ['moderate_members' => true]),
                ]));
            }

            if ($command = $commands->get('name', 'statistics')) {
                $commands->delete($command);
            }
            /*if (! $commands->get('name', 'statistics')) $this->save($commands, new Command($this->discord, [
                'type'                       => Command::USER,
                'name'                       => 'statistics',
                'contexts'                   => [Interaction::CONTEXT_TYPE_GUILD],
                // 'default_member_permissions' => (string) new RolePermission($this->discord, ['view_audit_log' => true]),
            ]));*/
            
            $server_choices = [];
            foreach ($this->civ13->enabled_gameservers as &$gameserver) {
                $server_choices[] = [
                    'name' => $gameserver->name,
                    'value' => $gameserver->key,
                ];
            }
            if ($server_choices) { // Only add the ranking commands if there are servers to choose from
                // if ($command = $commands->get('name', 'rank')) $commands->delete($command);
                if (! $commands->get('name', 'rank')) {
                    $this->save($commands, new Command($this->discord, [
                        'name' => 'rank',
                        'description' => 'See your ranking on a Civ13 server',
                        'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                        'options' => [
                            [
                                'name' => 'server',
                                'description' => 'Which server to look up rankings for',
                                'type' => Option::STRING,
                                'required' => true,
                                'choices' => $server_choices,
                            ],
                            [
                                'name' => 'ckey',
                                'description' => 'Byond.com username',
                                'type' => Option::STRING,
                                'required' => false,
                            ],
                        ],
                    ]));
                }

                // if ($command = $commands->get('name', 'ranking')) $commands->delete($command);
                if (! $commands->get('name', 'ranking')) {
                    $this->save($commands, new Command($this->discord, [
                        'name' => 'ranking',
                        'description' => 'See the ranks of the top players on a Civ13 server',
                        'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                        'options' => [
                            [
                                'name' => 'server',
                                'description' => 'Which server to look up rankings for',
                                'type' => Option::STRING,
                                'required' => true,
                                'choices' => $server_choices,
                            ],
                        ],
                    ]));
                }

                if (! $commands->get('name', 'restart_server')) {
                    $this->save($commands, new Command($this->discord, [
                        'type' => Command::CHAT_INPUT,
                        'name' => 'restart_server',
                        'description' => 'Restart a Civ13 server',
                        'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                        'default_member_permissions' => (string) new RolePermission($this->discord, ['view_audit_log' => true]),
                        'options' => [
                            [
                                'name' => 'server',
                                'description' => 'Which server to restart',
                                'type' => Option::STRING,
                                'required' => true,
                                'choices' => $server_choices,
                            ],
                        ],
                    ]));
                }
            }   // Remove the ranking commands if there are no servers to choose from
            // if ($command = $commands->get('name', 'rank')) $commands->delete($command);
            // if ($command = $commands->get('name', 'ranking')) $commands->delete($command);
            // if ($command = $commands->get('name', 'restart_server')) $commands->delete($command);
            
            // if ($command = $commands->get('name', 'approveme')) $commands->delete($command);
            // Reconciled every start so the optional ckey (in-game verification) reaches existing installs.
            $approveme = [
                'name' => 'approveme',
                'description' => 'Civ13 verification: leave ckey empty for an in-game code',
                'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                'options' => [
                    [
                        'name' => 'ckey',
                        'description' => 'Byond.com username (leave empty to verify from inside the game)',
                        'type' => Option::STRING,
                        'required' => false,
                    ],
                ],
            ];
            if ($existing = $commands->get('name', 'approveme')) {
                $approveme['id'] = $existing->id;
            }
            $this->save($commands, new Command($this->discord, $approveme));

            // if ($command = $commands->get('name', 'verifyme')) $commands->delete($command);
            if (! $commands->get('name', 'verifyme')) {
                $this->save($commands, new Command($this->discord, [
                    'name' => 'verifyme',
                    'description' => 'Civ14 verification process',
                    'contexts' => [Interaction::CONTEXT_TYPE_GUILD],
                ]));
            }
        });
    }
    /** Registers every `listenCommand` handler for the interaction commands (git pull, verify, etc.). */
    private function __declareListeners(): void
    {
        $this->discord->listenCommand('pull', function (Interaction $interaction): PromiseInterface {
            if (!OSFunctions::legacyShellAvailable()) {
                return $this->respondWithMessage($interaction, 'This maintenance command is unavailable in Windows/portable mode.', true);
            }
            $this->logger->info('[GIT PULL]');
            OSFunctions::execInBackground('git pull');
            $this->civ13->loop->addTimer(5, function () {
                if ($channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                    $this->civ13->sendMessage($channel, 'Forcefully moving the HEAD back to origin/main... (2/3)');
                }
                OSFunctions::execInBackground('git reset --hard origin/main');
            });
            $this->civ13->loop->addTimer(10, function () {
                if ($channel = $this->discord->getChannel($this->civ13->channel_ids['staff_bot'])) {
                    $this->civ13->sendMessage($channel, 'Updating code from GitHub... (3/3)');
                }
                OSFunctions::execInBackground('git pull');
            });

            return $this->respondWithMessage($interaction, 'Updating code from GitHub...');
        });
        
        $this->discord->listenCommand('update', function (Interaction $interaction): PromiseInterface {
            if (!OSFunctions::legacyShellAvailable()) {
                return $this->respondWithMessage($interaction, 'This maintenance command is unavailable in Windows/portable mode.', true);
            }
            $this->logger->info('[COMPOSER UPDATE]');
            OSFunctions::execInBackground('composer update');

            return $this->respondWithMessage($interaction, 'Updating dependencies...');
        });
        $this->discord->listenCommand('restart_server', function (Interaction $interaction): PromiseInterface {
            if (! isset($interaction->data->options['server'])) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('No server specified'));
            }
            if (! isset($this->civ13->enabled_gameservers[$interaction->data->options['server']->value])) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("No gamserver found for `{$interaction->data->options['server']->value}`"));
            }
            $gameserver = &$this->civ13->enabled_gameservers[$interaction->data->options['server']->value];
            if ($gameserver->engine === 'byond' && (PHP_OS_FAMILY === 'Windows' || getenv('CIVILIZATIONBOT_PROFILE'))) {
                // Acknowledge within Discord's deadline; never equate a queued request with readiness.
                return $interaction->acknowledgeWithResponse(true)->then(function () use ($interaction, $gameserver): PromiseInterface {
                    try { $request = $gameserver->Restart(); }
                    catch (\Throwable) { return $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent('Native restart is unavailable; inspect the local supervisor profile.')); }
                    if ($gameserver->hasGaiaHost()) {
                        return $request->then(
                            fn () => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent("Restart accepted: the server is saving, then starting again. Use `{$gameserver->key}hoststatus` to follow it.")),
                            fn (\Throwable $error) => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent('Restart not started: '.substr($error->getMessage(), 0, 300)))
                        );
                    }
                    return $request->then(
                        fn () => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent('The local supervisor reports save-safe restart and readiness.')),
                        fn () => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent('Native restart rejected or outcome unknown. Inspect the retained supervisor operation before retrying.'))
                    );
                });
            }
            return $interaction->acknowledgeWithResponse(true)->then(fn () => $gameserver->Restart())->then(
                fn ($receipt) => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent(
                    $gameserver->engine === 'opendream'
                        ? "Restart request completed for `{$gameserver->name}`. Engine: opendream. Process control does not establish gameplay readiness."
                        : "Legacy restart scheduled for `{$gameserver->name}`. Completion and gameplay readiness have not been observed."
                )),
                fn (\Throwable $error) => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent('Restart failed: '.$error->getMessage()))
            );
        });
        
        $this->discord->listenCommand(
            'ping',
            fn (Interaction $interaction): PromiseInterface => $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Pong!'))
        );

        $this->discord->listenCommand(
            'help',
            fn (Interaction $interaction): PromiseInterface => $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent($this->civ13->messageServiceManager->generateHelp($interaction->member->roles)), true)
        );

        $this->discord->listenCommand(
            'stats',
            fn (Interaction $interaction): PromiseInterface => $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Civ13 Stats')->addEmbed($this->civ13->stats->handle()->setFooter($this->civ13->embed_footer)))
        );
        
        $this->discord->listenCommand(
            'invite',
            fn (Interaction $interaction): PromiseInterface => $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent($this->discord->application->getInviteURLAttribute('8')), true)
        );

        $this->discord->listenCommand('players', function (Interaction $interaction): PromiseInterface {
            //$this->respondWithMessage($interaction, array_reduce($this->civ13->enabled_gameservers, fn($builder, $gameserver) => $builder->addEmbed($gameserver->generateServerstatusEmbed()), Civ13::createBuilder())->setContent(implode(PHP_EOL, array_map(fn($gameserver) => "{$gameserver->name}: {$gameserver->ip}:{$gameserver->port}", $this->civ13->enabled_gameservers))))
            return $this->respondWithMessage($interaction, $this->civ13->createServerstatusEmbed());
        });

        $this->discord->listenCommand(
            'ckey',
            fn (Interaction $interaction): PromiseInterface => ($item = $this->civ13->verifier->get('discord', $interaction->data->target_id))
                ? $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`{$interaction->data->target_id}` is registered to `{$item['ss13']}`"), true)
                : $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true)
        );

        if ($this->civ13->ss14verifier !== null) {
        $this->discord->listenCommand(
            'ss14',
            fn (Interaction $interaction): PromiseInterface => ($item = $this->civ13->ss14verifier->get('discord', $interaction->data->target_id))
                ? $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`{$interaction->data->target_id}` is registered to `{$item['ss14']}`"), true)
                : $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with an SS14 account or it does not exist in the cache yet"), true)
        );

        }

        $this->discord->listenCommand('bancheck', function (Interaction $interaction): PromiseInterface {
            if (! $item = $this->civ13->verifier->get('discord', $interaction->data->target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }

            return $interaction->acknowledge()->then(function () use ($interaction, $item) { // wait until the bot says "Is thinking..."
                $content = '';
                $reason = 'unknown';
                $found = false;
                foreach ($this->civ13->enabled_gameservers as &$gameserver) {
                    if (file_exists($gameserver->basedir.$this->civ13::bans) && ($file = @fopen($gameserver->basedir.$this->civ13::bans, 'r'))) {
                        while (($fp = fgets($file, 4096)) !== false) {
                            $linesplit = explode(';', trim(str_replace('|||', '', $fp))); // $split_ckey[0] is the ckey
                            if ((count($linesplit) >= 8) && ($linesplit[8] == strtolower($item['ss13']))) {
                                $found = true;
                                $type = $linesplit[0];
                                $reason = $linesplit[3];
                                $admin = $linesplit[4];
                                $date = $linesplit[5];
                                $duration = $linesplit[7];
                                $content .= "`$date`: `$admin` `$type` banned `{$item['ss13']}` from `{$gameserver->name}` for `{$duration}` with the reason `$reason`".PHP_EOL;
                            }
                        }
                        fclose($file);
                    }
                }
                if (! $found) {
                    $content .= "No bans were found for `{$item['ss13']}`.".PHP_EOL;
                    if ($member = $this->civ13->verifier->getVerifiedMember($item['ss13'])) {
                        if ($member->roles->has($this->civ13->role_ids['Banished'])) {
                            $this->civ13->removeDiscordRole($member, $this->civ13->role_ids['Banished']);
                        }
                    }
                } elseif ($member = $this->civ13->verifier->getVerifiedMember($item['ss13'])) {
                    if (! $member->roles->has($this->civ13->role_ids['Banished'])) {
                        $this->civ13->addDiscordRole($member, $this->civ13->role_ids['Banished']);
                    }
                }
                if (strlen($content) <= 2000) {
                    return $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent($content), true);
                }
                if (strlen($content) <= 4096) {
                    return $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->addEmbed($this->civ13->createEmbed()->setDescription($content)));
                }

                return $this->respondWithMessage($interaction, Civ13::createBuilder()->addFileFromContent($item['ss13'].'_bans.json', $content), true);
            });
        });

        $this->discord->listenCommand('bancheck_ckey', function (Interaction $interaction): PromiseInterface {
            if (! isset($interaction->data->options['ckey']) || ! $ckey = Civ13::sanitizeInput($interaction->data->options['ckey']->value)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('No ckey specified'), true);
            }
            if ($this->civ13->bancheck($ckey)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`$ckey` is currently banned on one of the Civ13.com servers."), true);
            }

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`$ckey` is not currently banned on one of the Civ13.com servers."), true);
        });

        $this->discord->listenCommand('bansearch_centcom', function (Interaction $interaction): PromiseInterface {
            if (! isset($interaction->data->options['ckey']) || ! $ckey = Civ13::sanitizeInput($interaction->data->options['ckey']->value)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('No ckey specified'), true);
            }
            if (! $json = Byond::bansearch_centcom($ckey)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("Unable to locate bans for `$ckey` on centcom.melonmesa.com."), true);
            }
            if ($json === '[]') {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("No bans were found for `$ckey` on centcom.melonmesa.com."), true);
            }

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->addFileFromContent($ckey.'_bans.json', $json), true);
        });

        $this->discord->listenCommand('ban', function (Interaction $interaction): PromiseInterface {
            if (! isset($interaction->data->options['ckey'], $interaction->data->options['duration'], $interaction->data->options['reason'])) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Missing required parameters'), true);
            }
            $arr = ['ckey' => Civ13::sanitizeInput($interaction->data->options['ckey']->value), 'duration' => $interaction->data->options['duration']->value, 'reason' => $interaction->data->options['reason']->value." Appeal at {$this->civ13->discord_formatted}"];

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent($this->civ13->ban($arr, $this->civ13->verifier->getVerifiedItem($interaction->user)['ss13'])));
        });
        
        $this->discord->listenCommand('unverify', function (Interaction $interaction): PromiseInterface {
            if (! $item = $this->civ13->verifier->get('discord', $interaction->data->target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }

            return $interaction->acknowledge()->then(function () use ($interaction, $item) { // wait until the bot says "Is thinking..."
                if ($interaction->user->id !== $this->civ13->technician_id) {
                    return $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent("You do not have permission to unverify <@{$interaction->data->target_id}>"), true);
                }

                return $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent('Unverifying `'.($item['ss13'] ?? $item['discord']).'`...'))->then(function ($message) use ($interaction, $item) {
                    $content = $this->civ13->verifier->unverify($item['ss13'] ?? $item['discord']);
                    $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent('Processed request to unverify `'.($item['ss13'] ?? $item['discord']).'`.'));
                    if (! $content['success']) {
                        return $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent($content['message']), true);
                    }

                    return $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent($content['message']), true);
                });
            });
        });
        
        $this->discord->listenCommand('unban', function (Interaction $interaction): PromiseInterface {
            if (! $item = $this->civ13->verifier->get('discord', $interaction->data->target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }
            $admin = $this->civ13->verifier->getVerifiedItem($interaction->user->id)['ss13'] ?? $interaction->user->username;
            return $this->civ13->unban($item['ss13'], $admin)->then(
                fn () => $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`$admin` queued an unban for `{$item['ss13']}`.")),
                fn (\Throwable $error) => $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Unban failed; some destinations may already have queued the request.'), true)
            );
        });

        $this->discord->listenCommand('parole', function (Interaction $interaction): PromiseInterface {
            if (! $item = $this->civ13->verifier->get('discord', $interaction->data->target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }
            $this->civ13->paroleCkey($ckey = $item['ss13'], $interaction->user->id, true);
            $admin = $this->civ13->verifier->getVerifiedItem($interaction->user->id)['ss13'];
            if ($member = $this->civ13->verifier->getVerifiedMember($item)) {
                if (! $member->roles->has($this->civ13->role_ids['Paroled'])) {
                    $this->civ13->addDiscordRole($member, $this->civ13->role_ids['Paroled'], "`$admin` ({$interaction->user->username}) paroled `$ckey`");
                }
            }
            if ($channel = $this->discord->getChannel($this->civ13->channel_ids['parole_logs'])) {
                $channel->sendMessage("`$ckey` (<@{$item['discord']}>) has been placed on parole by `$admin` (<@{$interaction->user->id}>).");
            }

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`$ckey` (<@{$item['discord']}>) has been placed on parole."), true);
        });

        $this->discord->listenCommand('release', function (Interaction $interaction): PromiseInterface {
            if (! $item = $this->civ13->verifier->getVerifiedItem($interaction->data->target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }
            $this->civ13->paroleCkey($ckey = $item['ss13'], $interaction->user->id, false);
            $admin = $this->civ13->verifier->getVerifiedItem($interaction->user->id)['ss13'];
            if ($member = $this->civ13->verifier->getVerifiedMember($item)) {
                if ($member->roles->has($this->civ13->role_ids['Paroled'])) {
                    $this->civ13->removeDiscordRole($member, $this->civ13->role_ids['Paroled'], "`$admin` ({$interaction->user->username}) released `$ckey`");
                }
            }
            if ($channel = $this->discord->getChannel($this->civ13->channel_ids['parole_logs'])) {
                $channel->sendMessage("`$ckey` (<@{$item['discord']}>) has been released from parole by `$admin` (<@{$interaction->user->id}>).");
            }

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`$ckey` (<@{$item['discord']}>) has been released on parole."), true);
        });

        /* Deprecated
        $this->discord->listenCommand('permitted', function (Interaction $interaction): PromiseInterface
        {
            if (! $item = $this->civ13->verifier->get('discord', $interaction->data->target_id)) return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            $content = "`{$item['ss13']}` is not currently permitted to bypass Byond account restrictions.";
            if (in_array($item['ss13'], $this->civ13->permitted)) $content = "`{$item['ss13']}` is currently permitted to bypass Byond account restrictions.";
            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent($content));
        });
        */
        
        $this->discord->listenCommand('permit', function (Interaction $interaction): PromiseInterface {
            if (! $item = $this->civ13->verifier->get('discord', $interaction->data->target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }
            $this->civ13->permitCkey($item['ss13']);

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`{$interaction->user->username}` has permitted `{$item['ss13']}` to bypass Byond account restrictions."));
        });

        $this->discord->listenCommand('revoke', function (Interaction $interaction): PromiseInterface {
            if (! $item = $this->civ13->verifier->get('discord', $interaction->data->target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }
            $this->civ13->permitCkey($item['ss13'], false);

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("`{$interaction->user->username}` has removed permission from `{$item['ss13']}` to bypass Byond account restrictions."));
        });

        $this->discord->listenCommand(
            'ckeyinfo',
            fn (Interaction $interaction): PromiseInterface => ($item = $this->civ13->verifier->get('discord', $interaction->data->target_id))
            ? $interaction->acknowledge()->then(
                fn (): PromiseInterface => // wait until the bot says "Is thinking..."
                $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent("Generating ckeyinfo for `{$item['ss13']}`..."), true)->then(
                    fn (Message $message): PromiseInterface => $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->addEmbed($this->civ13->ckeyinfoEmbed($item['ss13'])), true)->then(
                        fn (Message $message): PromiseInterface => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent("Generated ckeyinfo for `{$item['ss13']}`."))
                    )
                )
            )
            : $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true)
        );

        $this->discord->listenCommand('statistics', function (Interaction $interaction): PromiseInterface { // TODO: Review this and make it actually useful
            if (! $item = $this->civ13->verifier->get('discord', $interaction->data->target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->data->target_id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Currently disabled'), true);
            
            $game_ids = [];
            $ips = [];
            $regions = [];
            // $cids = [];
            $players = [];
            $embed = $this->civ13->createEmbed()->setTitle($item['ss13']);
            if ($user = $this->civ13->verifier->getVerifiedUser($item)) {
                $embed->setAuthor("{$user->username} ({$user->id})", $user->avatar);
            }
            foreach ($this->civ13->enabled_gameservers as &$server) {
                $collection = $server->getRoundsCollection();
                foreach ($collection as $round) {
                    $game_id = $round['game_id'] ?? null;
                    $p = $round['players'] ?? [];
                    $s = $round['start'] ?? null;
                    $e = $round['end'] ?? null;
                    if (isset($p[$item['ss13']])) {
                        if ($game_id && ! in_array($game_id, $game_ids)) {
                            $game_ids[] = $game_id;
                        }
                        if (isset($p[$item['ss13']]['ip']) && $p[$item['ss13']]['ip']) {
                            foreach ($p[$item['ss13']]['ip'] as $ip) {
                                if (! in_array($ip, $ips)) {
                                    $ips[] = $ip;
                                }
                            }
                        }
                        $start_time = $p[$item['ss13']]['login']; // Formatted as [H:i:s]
                        $end_time = isset($p[$item['ss13']]['logout']) ? $p[$item['ss13']]['logout'] : null;
                        // if (isset($p[$item['ss13']]['cid']) && $p[$item['ss13']]['cid']) foreach ($p[$item['ss13']]['cid'] as $cid) if (! in_array($cid, $cids)) $cids[] = $cid;

                        // Get players played with
                        foreach (array_keys($p) as $ckey) {
                            if ($ckey === $item['ss13']) {
                                continue;
                            }
                            $s_t = $p[$ckey]['login'];
                            $e_t = isset($p[$ckey]['logout']) ? $p[$ckey]['logout'] : null;
                            // TODO: Only add if the player was online at the same time
                            $p[] = $ckey;
                        }
                    }
                }
            }
            
            if (isset($this->civ13->ages[$item['ss13']])) {
                $embed->addFieldValues('Created', $this->civ13->ages[$item['ss13']], true);
            }
            foreach ($ips as $ip) {
                if (! in_array($region = $this->civ13->getIpData($ip)['countryCode'] ?? 'unknown', $regions)) {
                    $regions[] = $region;
                }
            }
            if (! empty($regions)) {
                $embed->addFieldValues('Region Codes', implode(', ', $regions), true);
            }
            // $embed->addFieldValues('Known IP addresses', count($ips));
            // $embed->addFieldValues('Known Computer IDs', count($cids));
            $embed
                ->addFieldValues('Games Played', count($game_ids), true)
                ->addFieldValues('Unique Players Played With', count($players), true);

            $messagebuilder = (Civ13::createBuilder())
                ->setContent("Statistics for `{$item['ss13']}` starting from <t:1688464620:D>")
                ->addEmbed($embed);

            return $this->respondWithMessage($interaction, $messagebuilder, true);
        });
        
        $this->discord->listenCommand(
            'panic_bunker',
            fn (Interaction $interaction): PromiseInterface => $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Panic bunker is now '.(($this->civ13->panic_bunker = ! $this->civ13->panic_bunker) ? 'enabled.' : 'disabled.')))
        );

        $this->discord->listenCommand('join_campaign', function (Interaction $interaction): PromiseInterface {
            if (! $this->civ13->canWriteDiscordRoles()) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent(Civ13::DISCORD_ROLE_AUTHORITY_MESSAGE), true);
            }

            //return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Factions are not ready to be assigned yet'), true);
            if (! $this->civ13->verifier->getVerifiedItem($interaction->member->id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('You are either not currently verified with a byond username or do not exist in the cache yet'), true);
            }
            foreach ($interaction->member->roles as $role) {
                if (in_array($role->id, $this->civ13->faction_ids)) {
                    return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('You are already in a faction!'), true);
                }
            }
            $roleCounts = [];
            foreach ($this->civ13->faction_ids as $role_id) {
                $roleCounts[$role_id] = $interaction->guild->members->filter(fn ($member) => $member->roles->has($role_id))->count();
            }
            if (! $roleCounts) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('No factions are currently available'), true);
            }
            $selectedRoles = array_keys($roleCounts, min($roleCounts)); // Get the role(s) with the lowest member count
            $this->civ13->addDiscordRole($interaction->member, $selectedRole = $selectedRoles[array_rand($selectedRoles)]);

            return $this->respondWithMessage($interaction, Civ13::createBuilder(true)->setContent("You've been assigned to <@&$selectedRole>"), true);
        });

        $this->discord->listenCommand('assign_faction', function (Interaction $interaction): PromiseInterface {
            if (! $this->civ13->canWriteDiscordRoles()) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent(Civ13::DISCORD_ROLE_AUTHORITY_MESSAGE), true);
            }

            if (! $interaction->member->roles->has($this->civ13->role_ids['Faction Organizer'])) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('You do not have permission to assign factions!'), true);
            }
            if (! isset($interaction->data->options['team']) || ! $target_team = $interaction->data->options['team']->value) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Invalid team.'), true);
            }
            if (! isset($interaction->data->options['ckey']) || ! $target_id = Civ13::sanitizeInput($interaction->data->options['ckey']->value)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Invalid ckey or Discord ID.'), true);
            }
            if (! $target_member = $this->civ13->verifier->getVerifiedMember($target_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('The member is either not currently verified with a byond username or do not exist in the cache yet'), true);
            }
            if ($target_team === 'random') {
                $target_team = array_rand(Civ13::faction_teams);
            }
            if ($target_team === 'none') {
                $this->civ13->removeRoles($target_member, $this->civ13->faction_ids, true); // Multiple roles COULD be removed so we should PATCH

                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("The faction roles have been removed from <@{$target_member->id}>"), true);
            }
            if (! in_array($target_team, Civ13::faction_teams) || ! isset($this->civ13->role_ids[$target_team]) || ! $role_id = $this->civ13->role_ids[$target_team] ?? null) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("Invalid or unconfigured team: `$target_team`."), true);
            }
            if ($target_member->roles->has($role_id)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('The member is already in this faction!'), true);
            }
            $this->civ13->removeRoles($target_member, $this->civ13->faction_ids, true)->then(fn (Member $member) => $this->civ13->addRoles($member, $role_id)); // Only one role is being added so we don't need to PATCH

            return $this->respondWithMessage($interaction, Civ13::createBuilder(true)->setContent("The <@&$role_id> role has been assigned to <@{$target_member->id}>"), true);
        });

        $this->discord->listenCommand('rank', function (Interaction $interaction): PromiseInterface {
            if (! isset($interaction->data->options['ckey']) || ! $ckey = $interaction->data->options['ckey']->value ?? $this->civ13->verifier->get('discord', $interaction->member->id)['ss13'] ?? null) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("<@{$interaction->member->id}> is not currently verified with a byond username or it does not exist in the cache yet"), true);
            }
            if (is_numeric($ckey = Civ13::sanitizeInput($ckey)) && ! $ckey = $this->civ13->verifier->get('discord', $ckey)['ss13']) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("The Byond username or Discord ID `{$interaction->data->options['ckey']->value}` is not currently verified with a Byond username or it does not exist in the cache yet"), true);
            }

            return $interaction->acknowledge()->then(
                fn (): PromiseInterface => // wait until the bot says "Is thinking..."
                $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent("Generating rank for `$ckey`..."), true)->then(
                    fn ($message): PromiseInterface => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent($this->civ13->enabled_gameservers[$interaction->data->options['server']->value]->getRank($ckey)))
                )
            );
        });
        
        $this->discord->listenCommand('ranking', function (Interaction $interaction): PromiseInterface {
            if (! isset($interaction->data->options['server']) || ! $server = $interaction->data->options['server']->value) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('No server specified'), true);
            }
            if (! $gameserver = $this->civ13->enabled_gameservers[$server]) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("No enabled server found for `{$server}`"), true);
            }
            
            $promise = $interaction->acknowledge(); // wait until the bot says "Is thinking..."
            $promise = $promise->then(
                static fn (): PromiseInterface => $gameserver->recalculateRanking(),
                fn (\LogicException $e) => $this->logger->error($e->getMessage())
            );
            $promise = $promise->then(
                static fn (): PromiseInterface => $gameserver->getRanking(),
                fn (MissingSystemPermissionException $e): PromiseInterface => $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent($e->getMessage()), true)
            );
            $promise = $promise->then(
                fn (string $ranking): PromiseInterface => $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent($ranking), true),
                fn (MissingSystemPermissionException $e): PromiseInterface => $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent($e->getMessage()), true)
            );

            return $promise;
        });

        /**
         * 1. Checks if the member already has the 'Verified' role and responds accordingly.
         * 2. Validates the provided 'ckey' option and responds with an error message if invalid.
         * 3. Checks if the member or 'ckey' is softbanned and responds with an investigation message if true.
         * 4. If the member is not already verified, acknowledges the interaction and processes the verification.
         * 5. If the member is already verified, responds with a welcome message and sets the 'Verified' role.
         */
        $this->discord->listenCommand('approveme', function (Interaction $interaction): PromiseInterface {
            if ($interaction->member->roles->has($this->civ13->role_ids['Verified'])) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('You already have the verification role!'), true);
            }
            if (! isset($interaction->data->options['ckey'])) { // In-game verification: a private single-use code
                if ($this->civ13->verifier->readOnly) {
                    return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Run `/approveme` with CivilizationBot for your in-game verification code; that code works on every Civ13 server.'), true);
                }
                if (isset($this->civ13->softbanned[$interaction->member->id])) {
                    return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('This account is currently under investigation.'), true);
                }
                if ($this->civ13->verifier->get('discord', $interaction->member->id)) {
                    return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('You are already verified! Your roles are being restored.'), true)->then(
                        fn (): PromiseInterface => $this->civ13->replaceDiscordRoles($interaction->member, [$this->civ13->role_ids['Verified']], 'approveme in-game (already verified)')
                    );
                }

                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent(InGameVerification::codeMessage($this->civ13->verifier->inGame->issue($interaction->member->id))), true);
            }
            if (! $ckey = Civ13::sanitizeInput($interaction->data->options['ckey']->value)) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('Invalid ckey.'), true);
            }
            if (isset($this->civ13->softbanned[$interaction->member->id]) || isset($this->civ13->softbanned[$ckey])) {
                return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent('This account is currently under investigation.'));
            }
            if (! $item = $this->civ13->verifier->get('discord', $interaction->member->id)) {
                return $interaction->acknowledge()->then(
                    fn (): PromiseInterface => // wait until the bot says "Is thinking..."
                    $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent('Working...'))->then(
                        fn (Message $message): PromiseInterface => $this->sendFollowUpMessage($interaction, Civ13::createBuilder()->setContent($this->civ13->verifier->process($ckey, $interaction->member->id, $interaction->member)), true)->then(
                            fn (Message $message): PromiseInterface => $interaction->updateOriginalResponse(Civ13::createBuilder()->setContent('Verified request received. Please check my response for further instructions.'))
                        )
                    )
                );
            }

            return $this->respondWithMessage($interaction, Civ13::createBuilder()->setContent("Welcome to {$interaction->member->guild->name}}! Your roles have been set and you should now have access to the rest of the server."), true)->then(
                fn (): PromiseInterface => $this->civ13->replaceDiscordRoles($interaction->member, [$this->civ13->role_ids['Verified']], "approveme {$item['ss13']}")
            );
        });

        $this->discord->listenCommand(
            'verifyme',
            fn (Interaction $interaction): PromiseInterface => $this->respondWithMessage($interaction, (new Civ14Verify($this->civ13))->createBuilder($interaction->member), true)
        );
    }
}
