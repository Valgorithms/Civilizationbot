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

namespace Civ14;

use Civ13\Civ13;
use Discord\Helpers\Collection;
use Discord\Helpers\ExCollectionInterface;
use Discord\Parts\User\Member;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;
//use SS14\Endpoints\OAuth2Endpoint;
use VerifierServer\Endpoints\SS14VerifiedEndpoint;

use RuntimeException;
use Traversable;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * @property Civ13                $civ13
 * @property SS14VerifiedEndpoint $endpoint
 *
 * @property-read LoggerInterface $logger
 */
class Verifier
{
    use DynamicPropertyAccessorTrait;

    protected Civ13 $civ13;
    //protected $oauth_endpoint;
    protected SS14VerifiedEndpoint $endpoint;

    /** Resolves the `/ss14verified` endpoint on the running verifier server and wires up member-join role syncing. */
    public function __construct(Civ13 &$civ13)
    {
        /** @var Civ13 $civ13 */
        $this->civ13 = &$civ13;
        if (! isset($this->civ13->verifier_server)) {
            $this->logger->error($err = 'No SS14 verifier server set.');
            throw new RuntimeException($err);
        }
        /*if (!$oauth_endpoint = &$this->civ13->verifier_server->getEndpoint('/ss14wa')) {
            $this->logger->error($err = "No SS14 OAuth2 endpoint found.");
            throw new RuntimeException($err);
        }
        $this->oauth_endpoint = &$oauth_endpoint;*/
        if (! $endpoint = &$this->civ13->verifier_server->getEndpoint('/ss14verified')) {
            $this->logger->error($err = 'No SS14 verified endpoint found.');
            throw new RuntimeException($err);
        }
        $this->endpoint = &$endpoint;
        $this->afterConstruct();
    }
    /** Registers this instance as `civ13->ss14verifier` and subscribes to `GUILD_MEMBER_ADD` for role syncing. */
    protected function afterConstruct(): void
    {
        $this->civ13->ss14verifier = &$this;
        $this->logger->info('Added SS14 Verifier');
        $this->civ13->discord->on('GUILD_MEMBER_ADD', fn (Member $member) => $this->joinRoles($member));
    }

    /**
     * @throws RuntimeException         User is already verified
     * @return PromiseInterface<string> The SS14 name associated with the provided Discord ID.
     */
    public function process(string $discord): PromiseInterface
    {
        if ($item = $this->getEndpoint()->fetch('discord', $discord)) {
            return resolve($item['ss14']);
        }

        return $this->getIPFromDiscord($discord)
            ->then(fn (string $requesting_ip) => $this->getSS14FromIP($requesting_ip))
            ->then(fn (string $ss14) => $this->verify($discord, $ss14))
            ->then(function (string $ss14) use ($discord) {
                if (
                    isset($this->civ13->channel_ids['staff_bot'])
                    && $channel = $this->civ13->discord->getChannel($this->civ13->channel_ids['staff_bot'])
                ) {
                    $channel->sendMessage("`$ss14` has been verified and registered to <@$discord> (Civ14)");
                }

                return $ss14;
            });
    }
    
    /**
     * @throws RuntimeException
     * @return PromiseInterface
     *
     * @see Civ13\MessageCommand\Commands\Civ14Verify::getIPFromDiscord()
     */
    protected function getIPFromDiscord(string $discord): PromiseInterface
    {
        $sessions = $this->civ13->verifier_server->getSessions();
        if (! isset($sessions['dwa'])) {
            $this->logger->warning($err = 'No DWA OAuth2 sessions found.');

            return reject(new RuntimeException($err));
        }
        if (! isset($sessions['ss14wa'])) {
            $this->logger->warning($err = 'No SS14 OAuth2 sessions found.');

            return reject(new RuntimeException($err));
        }
        $requesting_ip = null;
        $discord_id = null;
        foreach ($sessions['dwa'] as $ip => $array) {
            if (! isset($array['user']->id)) {
                continue;
            }
            if ($array['user']->id == $discord) {
                $requesting_ip = $ip;
                $discord_id = $array['user']->id;
                break;
            }
        }
        if (! $discord_id || ! $requesting_ip) {
            $this->logger->warning($err = "OAuth2 session not found for Discord ID `$discord`.");

            return reject(new RuntimeException($err));
        }

        /** @var string $requesting_ip */
        return resolve($requesting_ip);
    }

    /**
     * @throws RuntimeException
     * @return PromiseInterface<string>
     *
     * @see Civ13\MessageCommand\Commands\Civ14Verify::getSS14FromIP()
     */
    protected function getSS14FromIP(string $ip): PromiseInterface
    {
        $sessions = $this->civ13->verifier_server->getSessions();
        if (! isset($sessions['ss14wa'])) {
            $this->logger->warning($err = 'No SS14 sessions found.');

            return reject(new RuntimeException($err));
        }
        if (! isset($sessions['ss14wa'][$ip]['user'], $sessions['ss14wa'][$ip]['user']->name) || ! $ss14 = $sessions['ss14wa'][$ip]['user']->name) {
            $this->logger->warning(($err = 'No SS14 sessions found for IP.')." IP: `$ip`.");

            return reject(new RuntimeException($err));
        }

        /** @var string $ss14 */
        return resolve($ss14);
    }
    
    /**
     * @throws RuntimeException         User is already verified
     * @return PromiseInterface<string>
     */
    public function verify(string $discord, string $ss14): PromiseInterface
    {
        if ($this->endpoint->getIndex($discord, $ss14) !== false) {
            $this->logger->warning($err = "Discord ID `$discord` or SS14 name `$ss14` is already verified.");

            return reject(new RuntimeException($err));
        }
        $this->endpoint->add($discord, $ss14);
        $this->logger->info("Discord ID `$discord` has been SS14 verified as `$ss14`.");

        return resolve($ss14);
    }

    /**
     * @throws RuntimeException        User is not already verified
     * @return PromiseInterface<array>
     */
    public function unverify(string $discord = '', string $ss14 = ''): PromiseInterface
    {
        if (! $splice = $this->endpoint->remove($discord, $ss14)) {
            $this->logger->warning($err = "Neither Discord ID \`{$discord}\` nor SS14 name \`{$ss14}\` is already verified.");

            return reject(new RuntimeException($err));
        }
        
        $this->logger->info('Unverified SS14: '.json_encode($splice));

        return resolve($splice);
    }

    /** @return PromiseInterface<Member>|null */
    public function joinRoles(Member $member): ?PromiseInterface
    {
        if ($member->guild_id !== $this->civ13->civ13_guild_id) {
            return null;
        }
        if (isset($this->civ13->softbanned[$member->id])) {
            return null;
        }

        return ($this->endpoint->getIndex($member->id) === false)
            ? null
            : $this->civ13->replaceDiscordRoles($member, [$this->civ13->role_ids['SS14 Verified']], 'SS14 verified join');
    }

    /** The verified record matching `$key` => `$value` (e.g. `discord`, `ss14`), or null. */
    public function get(int|string $key, string $value): ?array
    {
        return $this->endpoint->fetch($key, $value);
    }

    /** The bot instance this verifier belongs to. */
    public function getCiv13()
    {
        return $this->civ13;
    }

    /** The underlying SS14 verified-users endpoint. */
    public function getEndpoint(): SS14VerifiedEndpoint
    {
        return $this->endpoint;
    }

    /** Backs the `logger` magic property. */
    public function getLoggerProperty(): LoggerInterface
    {
        return $this->civ13->logger;
    }

    /**
     * @inheritDoc
     *
     * Iterates the verified list.
     */
    public function getIterator(): Traversable
    {
        return new \ArrayIterator($this->toArray());
    }

    /** The full verified list as a plain array. */
    public function toArray(): array
    {
        return $this->endpoint->getState()->getVerifyList();
    }

    /** The verified list as a Collection keyed by `$discrim` (default `ss14`). */
    public function toCollection(string $discrim = 'ss14'): ExCollectionInterface
    {
        return new Collection($this->endpoint->getState()->getVerifyList(), $discrim);
    }

    /**
     * @inheritDoc
     *
     * Serialises to the verified list.
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    /**
     * @inheritDoc
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }
}
