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

namespace Civ13\MessageCommand\Commands;

use Civ13\Civ13;
use Civ13\MessageCommand\Civ13MessageCommand;
use Discord\Builders\Components\Button;
use Discord\Builders\Components\Container;
use Discord\Builders\Components\MediaGallery;
use Discord\Builders\Components\Section;
use Discord\Builders\Components\Separator;
use Discord\Builders\Components\TextDisplay;
use Discord\Builders\MessageBuilder;
use Discord\Parts\Channel\Message;
use Discord\Parts\User\Member;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Handles the "verifyme" command for Civ14 (SS14) verification.
 */
class Civ14Verify extends Civ13MessageCommand
{
    protected const string TITLE = 'SS14 Verification';

    protected const string DESCRIPTION_TEXT = 'Complete the steps below to receive the **SS14 Verified** role.';
    protected const string DESCRIPTION_BANNER_URL = 'https://raw.githubusercontent.com/Civ13/Civ14/refs/heads/master/Resources/Textures/Logo/splash.png';
    protected const string DESCRIPTION_BANNER_ALT = 'Civilization 14 Banner';

    protected const string STEP_ONE_TODO = '1. Link your Discord account.';
    protected const string STEP_ONE_DONE = '1. Your Discord account is linked.';
    protected const string STEP_TWO_TODO = '2. Link your SS14 account.';
    protected const string STEP_TWO_DONE = '2. Your SS14 account is linked.';
    protected const string STEP_THREE_TODO = '3. Earn at least one medal by playing the game.';
    protected const string STEP_THREE_DONE = '3. You have earned at least one medal.';

    protected const string INITIAL = 'Run `/civ verify` again once you finish the remaining steps.';
    protected const string ROLE_ADDED = 'You have been granted the **SS14 Verified** role.';
    protected const string ROLE_EXISTS = 'You already have the **SS14 Verified** role.';
    protected const string UNAVAILABLE = 'SS14 verification is not available right now.';

    protected const string ACCENT_COLOR_DEFAULT = 'f1c40f';
    protected const string ACCENT_COLOR_SUCCESS = '2ecc71';
    protected const string ACCENT_COLOR_ERROR = 'e91e63';

    protected const string DEFAULT_OAUTH_BASE = 'http://www.civ13.com:16260';

    protected Container $container;

    /**
     * @inheritDoc
     */
    public function __invoke(Message $message, string $command, array $message_filtered): PromiseInterface
    {
        return $this->createBuilderAsync($message->member)->then(
            static fn (MessageBuilder $builder): PromiseInterface => $message->reply($builder)
        );
    }

    /**
     * Resolves the OAuth base URL from bot configuration or environment, falling back to {@see self::DEFAULT_OAUTH_BASE}.
     */
    public function oauthBaseUrl(): string
    {
        $configured = getenv('VERIFIER_PUBLIC_URL');
        if (is_string($configured) && trim($configured) !== '') {
            return rtrim(trim($configured), '/');
        }
        $host = trim((string) ($this->civ13->options['web_address'] ?? ''));
        $port = getenv('VERIFIER_HOST_PORT');
        $portInt = is_string($port) && ctype_digit(trim($port)) ? (int) trim($port) : 16260;
        if ($host !== '' && $host !== '127.0.0.1' && $host !== '0.0.0.0') {
            $scheme = str_starts_with($host, 'https://') || str_starts_with($host, 'http://') ? '' : 'http://';
            $host = rtrim($host, '/');

            return str_contains(preg_replace('#^https?://#', '', $host) ?? $host, ':')
                ? $scheme.$host
                : $scheme.$host.':'.$portInt;
        }

        return self::DEFAULT_OAUTH_BASE;
    }

    public function dwaOAuthUrl(): string
    {
        return $this->oauthBaseUrl().'/dwa?login';
    }

    public function ss14OAuthUrl(): string
    {
        return $this->oauthBaseUrl().'/ss14wa?login';
    }

    /**
     * Checks the three SS14 verification steps for `$discord_id` without side effects.
     *
     * @return array{discord: bool, ss14: bool, medal: bool}
     */
    public function stepsFor(string $discord_id): array
    {
        $ip = $this->getIPFromDiscord($discord_id);
        $ss14 = $ip ? $this->getSS14FromIP($ip) : null;
        $medals = ($ss14 !== null) && array_reduce(
            $this->civ13->civ14_enabled_gameservers ?? [],
            static fn ($carry, $gameserver) => $carry || Civ14Medals::getMedals($gameserver, $ss14),
            false
        );

        return [
            'discord' => (bool) $ip,
            'ss14' => (bool) $ss14,
            'medal' => (bool) $medals,
        ];
    }

    /**
     * Asynchronously builds the Components V2 reply for `$member` without blocking the event loop.
     *
     * @return PromiseInterface<MessageBuilder>
     */
    public function createBuilderAsync(Member $member): PromiseInterface
    {
        return $this->createContainerAsync($member)->then(
            static fn (Container $container): MessageBuilder => Civ13::createBuilder(true)->addComponent($container)
        );
    }

    /**
     * Builds the SS14 verification Components V2 container asynchronously, pairing step text
     * with direct link buttons via {@see Section} accessories.
     *
     * @return PromiseInterface<Container>
     */
    public function createContainerAsync(Member $member): PromiseInterface
    {
        $roleLabel = isset($this->civ13->role_ids['SS14 Verified'])
            ? '<@&'.$this->civ13->role_ids['SS14 Verified'].'>'
            : '**SS14 Verified**';

        $this->container = Container::new()->setAccentColor(self::ACCENT_COLOR_DEFAULT)->addComponents([
            TextDisplay::new('## '.self::TITLE),
            MediaGallery::new()->addItem(self::DESCRIPTION_BANNER_URL, self::DESCRIPTION_BANNER_ALT),
            TextDisplay::new('Complete the steps below to receive the '.$roleLabel.' role.'),
            Separator::new(),
        ]);

        if (! isset(
            $this->civ13->ss14verifier,
            $this->civ13->role_ids['SS14 Verified']
        )) {
            return resolve(
                $this->container
                    ->addComponent(TextDisplay::new('### '.self::UNAVAILABLE))
                    ->setAccentColor(self::ACCENT_COLOR_ERROR)
            );
        }

        if ($member->roles->has($this->civ13->role_ids['SS14 Verified'])) {
            return resolve(
                $this->container
                    ->addComponent(TextDisplay::new('### You already have the '.$roleLabel.' role.'))
                    ->setAccentColor(self::ACCENT_COLOR_SUCCESS)
            );
        }

        if (($this->civ13->ss14verifier->getEndpoint()->getIndex($member->id)) !== false) {
            $this->addRole($member);

            return resolve(
                $this->container
                    ->addComponent(TextDisplay::new('### You have been granted the '.$roleLabel.' role.'))
                    ->setAccentColor(self::ACCENT_COLOR_SUCCESS)
            );
        }

        $ip = $this->getIPFromDiscord($member->id);
        $ss14 = $ip ? $this->getSS14FromIP($ip) : null;
        $medals = ($ss14 !== null) && array_reduce(
            $this->civ13->civ14_enabled_gameservers,
            static fn ($carry, $gameserver) => $carry || Civ14Medals::getMedals($gameserver, $ss14),
            false
        );

        if ($ip) {
            $this->container->addComponent(TextDisplay::new('✅ '.self::STEP_ONE_DONE));
        } else {
            $this->container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new('❌ '.self::STEP_ONE_TODO))
                    ->setAccessory(
                        Button::new(Button::STYLE_LINK)
                            ->setEmoji('🔗')
                            ->setLabel('Link Discord')
                            ->setUrl($this->dwaOAuthUrl())
                    )
            );
        }

        if ($ss14) {
            $this->container->addComponent(TextDisplay::new('✅ '.self::STEP_TWO_DONE));
        } else {
            $this->container->addComponent(
                Section::new()
                    ->addComponent(TextDisplay::new('❌ '.self::STEP_TWO_TODO))
                    ->setAccessory(
                        Button::new(Button::STYLE_LINK)
                            ->setEmoji('🔗')
                            ->setLabel('Link SS14')
                            ->setUrl($this->ss14OAuthUrl())
                    )
            );
        }

        $this->container->addComponent(TextDisplay::new(
            $medals ? '✅ '.self::STEP_THREE_DONE : '❌ '.self::STEP_THREE_TODO
        ));

        if (! ($ip && $ss14 && $medals)) {
            return resolve($this->container->addComponents([
                Separator::new(),
                TextDisplay::new('-# '.self::INITIAL),
            ]));
        }

        return $this->processAsync($member, $roleLabel)->then(
            fn (string $status): Container => $this->container->addComponents([
                Separator::new(),
                TextDisplay::new('### '.$status),
            ])
        );
    }

    /**
     * Asynchronously verifies `$member` through the SS14 verifier without blocking ReactPHP's event loop.
     *
     * @return PromiseInterface<string>
     */
    public function processAsync(Member $member, string $roleLabel = '**SS14 Verified**'): PromiseInterface
    {
        if (! isset($this->civ13->ss14verifier)) {
            if (isset($this->container)) {
                $this->container->setAccentColor(self::ACCENT_COLOR_ERROR);
            }

            return resolve(self::UNAVAILABLE);
        }

        return $this->civ13->ss14verifier->process($member->id)->then(
            function () use ($member, $roleLabel): string {
                if ($member->roles->has($this->civ13->role_ids['SS14 Verified'])) {
                    return 'You already have the '.$roleLabel.' role.';
                }
                $this->addRole($member);
                if (isset($this->container)) {
                    $this->container->setAccentColor(self::ACCENT_COLOR_SUCCESS);
                }

                return 'You have been granted the '.$roleLabel.' role.';
            },
            function (\Throwable $e): string {
                if (isset($this->container)) {
                    $this->container->setAccentColor(self::ACCENT_COLOR_ERROR);
                }

                return $e->getMessage();
            }
        );
    }

    /**
     * Assigns the "SS14 Verified" role to the specified Discord member.
     *
     * @return PromiseInterface<Member>
     */
    protected function addRole(Member $member): PromiseInterface
    {
        return $this->civ13->addRoles($member, $this->civ13->role_ids['SS14 Verified']);
    }

    /**
     * Retrieves the IP address associated with a given Discord user ID from the current sessions.
     */
    protected function getIPFromDiscord(string $discord_id): ?string
    {
        if (! isset($this->civ13->verifier_server)) {
            return null;
        }
        $sessions = $this->civ13->verifier_server->getSessions();
        if (! isset($sessions['dwa'])) {
            return null;
        }
        foreach ($sessions['dwa'] as $ip => $array) {
            if (
                isset($array['user'], $array['user']->id)
                && ($array['user']->id == $discord_id)
            ) {
                return (string) $ip;
            }
        }

        return null;
    }

    /**
     * Retrieves the SS14 name associated with an IP address from session data.
     */
    public function getSS14FromIP(string $ip): ?string
    {
        if (! isset($this->civ13->verifier_server)) {
            return null;
        }
        $sessions = $this->civ13->verifier_server->getSessions();
        if (! isset($sessions['ss14wa'])) {
            return null;
        }
        if (
            isset($sessions['ss14wa'][$ip]['user'], $sessions['ss14wa'][$ip]['user']->name)
            && $sessions['ss14wa'][$ip]['user']->name
        ) {
            return (string) $sessions['ss14wa'][$ip]['user']->name;
        }

        return null;
    }
}
