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

namespace Civ13\Lifecycle;

use Civ13\Exceptions\MissingSystemPermissionException;
use Discord\Discord;
use Discord\Helpers\Collection;
use Discord\Helpers\CollectionInterface;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Async\async;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Manages server round history, current round identity, player login/logout tracking,
 * and atomic round state persistence.
 */
final class RoundTracker
{
    public function __construct(
        private readonly string $key,
        private readonly ?Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly \Closure $varLoadFn,
        private readonly \Closure $varSaveFn,
        private readonly \Closure $isPermittedFn,
        private readonly \Closure $getIpDataFn,
        private readonly \Closure $staffBotChannelIdFn,
        private readonly \Closure $banVpnFn,
        private readonly \Closure $sendMessageFn,
        private readonly \Closure $nextVpnBanCountFn,
        private readonly ?\Closure $getIpDataAsyncFn = null,
    ) {
    }

    public function loadInitial(array &$rounds, string &$currentRound): void
    {
        if (! $rounds = ($this->varLoadFn)("{$this->key}_rounds.json") ?? []) {
            $rounds = [];
            ($this->varSaveFn)("{$this->key}_rounds.json", $rounds);
        }
        if (! $loadedCurrent = ($this->varLoadFn)("{$this->key}_current_round.json") ?? []) {
            $loadedCurrent = [];
            ($this->varSaveFn)("{$this->key}_current_round.json", $loadedCurrent);
        }
        if ($id = array_shift($loadedCurrent)) {
            $rounds[$currentRound = $id]['interrupted'] = true;
            ($this->varSaveFn)("{$this->key}_rounds.json", $rounds);
        } else {
            $this->logger->warning("No current round found for {$this->key}.");
        }
    }

    public function getRoundMessageId(?string &$currentRoundMessageId): ?string
    {
        if (isset($currentRoundMessageId)) {
            return $currentRoundMessageId;
        }
        if ($serializedArray = ($this->varLoadFn)($this->getRoundMessageIdFileName())) {
            return $currentRoundMessageId = array_shift($serializedArray);
        }

        return null;
    }

    public function getRoundMessageIdFileName(): string
    {
        return "{$this->key}_current_round_message_id.json";
    }

    public function getRoundsCollection(array $rounds): CollectionInterface
    {
        return new Collection(
            array_filter(array_map(
                static fn (int|string $gameId, array $round): array => array_merge($round, ['game_id' => $gameId]),
                array_keys($rounds),
                $rounds
            )),
            'game_id'
        );
    }

    public function logNewRound(array &$rounds, string &$currentRound, string $gameId, string $time): void
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,80}$/D', $gameId)) {
            throw new \InvalidArgumentException('Invalid round identity.');
        }
        if (isset($rounds[$gameId])) {
            if ($currentRound !== $gameId) {
                throw new \LogicException('Historical round cannot become current.');
            }
            if (! ($this->varSaveFn)("{$this->key}_rounds.json", $rounds)
                || ! ($this->varSaveFn)("{$this->key}_current_round.json", [$currentRound])) {
                throw new MissingSystemPermissionException('Unable to persist round state.');
            }

            return;
        }
        if (isset($rounds[$currentRound])) {
            $rounds[$currentRound]['end'] ??= substr($time, 1, -1) . ' ' . date('m/d/Y');
        }
        $rounds[$currentRound = $gameId] = [
            'game_id' => $gameId,
            'log' => '/' . date('Y/m-F/d-l') . '.log',
            'start' => substr($time, 1, -1) . ' ' . date('m/d/Y'),
            'end' => null,
            'players' => [],
            'interrupted' => false,
        ];
        if (! ($this->varSaveFn)("{$this->key}_rounds.json", $rounds)
            || ! ($this->varSaveFn)("{$this->key}_current_round.json", [$currentRound])) {
            throw new MissingSystemPermissionException('Unable to persist round state.');
        }
    }

    public function logPlayerLogin(
        bool $enabled,
        array &$players,
        array &$rounds,
        string $currentRound,
        string $ckey,
        string $time,
        string $ip = '',
        string $cid = '',
    ): PromiseInterface {
        if (! $enabled) {
            return reject(new \LogicException('Game server is not enabled.'));
        }
        if (! preg_match('/^[a-z0-9]{1,64}$/D', $ckey)) {
            return reject(new \InvalidArgumentException('Invalid ckey provided.'));
        }
        if (! $currentRound) {
            $this->logger->warning($err = "No current round found for {$this->key} logPlayerLogin.");

            return reject(new \LogicException($err));
        }
        if (! in_array($ckey, $players, true)) {
            $players[] = $ckey;
        }
        $rounds[$currentRound]['players'][$ckey] ??= [
            'ip' => [],
            'cid' => [],
            'login' => $time,
        ];
        if ($ip !== '' && ! in_array($ip, $rounds[$currentRound]['players'][$ckey]['ip'] ?? [], true)) {
            $rounds[$currentRound]['players'][$ckey]['ip'][] = $ip;
        }
        if ($cid !== '' && ! in_array($cid, $rounds[$currentRound]['players'][$ckey]['cid'] ?? [], true)) {
            $rounds[$currentRound]['players'][$ckey]['cid'][] = $cid;
        }
        if (! ($this->varSaveFn)("{$this->key}_rounds.json", $rounds)) {
            return reject(new MissingSystemPermissionException('Unable to persist player login.'));
        }

        if (($this->isPermittedFn)($ckey)) {
            return resolve(null);
        }
        if ($ip === '') {
            return resolve(null);
        }

        $lookup = $this->getIpDataAsyncFn !== null
            ? ($this->getIpDataAsyncFn)($ip)
            : async(fn (): mixed => ($this->getIpDataFn)($ip))();

        if (! $lookup instanceof PromiseInterface) {
            $lookup = resolve($lookup);
        }

        return $lookup->then(
            function (mixed $ipData) use ($ckey): PromiseInterface {
                if (! is_array($ipData)) {
                    return resolve(null);
                }
                $reason = null;
                if (! empty($ipData['proxy'])) {
                    $reason = 'Proxy';
                } elseif (! empty($ipData['hosting'])) {
                    $reason = 'Hosting';
                }
                $staffBotChannel = ($this->staffBotChannelIdFn)();
                if ($reason !== null && $staffBotChannel && ($channel = $this->discord?->getChannel($staffBotChannel))) {
                    $vpnBanCount = ($this->nextVpnBanCountFn)($ckey);
                    $duration = $vpnBanCount > 2 ? '3 days' : '2 minutes';

                    return ($this->sendMessageFn)(
                        $channel,
                        ($this->banVpnFn)($ckey, $duration) . " ($reason)"
                    );
                }

                return resolve(null);
            },
            function (\Throwable $error) use ($ckey): PromiseInterface {
                $this->logger->warning("IP lookup failed for {$ckey}: {$error->getMessage()}");

                return resolve(null);
            }
        );
    }

    public function logPlayerLogout(
        bool $enabled,
        array &$players,
        array &$rounds,
        string $currentRound,
        string $ckey,
        string $time,
    ): PromiseInterface {
        if (! $enabled) {
            return reject(new \LogicException('Game server is not enabled.'));
        }
        if (! preg_match('/^[a-z0-9]{1,64}$/D', $ckey)) {
            return reject(new \InvalidArgumentException('Invalid ckey provided.'));
        }
        if (($idx = array_search($ckey, $players, true)) !== false) {
            unset($players[$idx]);
        }
        if (! $currentRound) {
            $this->logger->warning($err = "No current round found for {$this->key} logPlayerLogout");

            return reject(new \LogicException($err));
        }
        $rounds[$currentRound]['players'][$ckey] ??= [
            'ip' => [],
            'cid' => [],
            'login' => $time,
        ];
        $rounds[$currentRound]['players'][$ckey]['logout'] = $time;
        if (! ($this->varSaveFn)("{$this->key}_rounds.json", $rounds)) {
            return reject(new MissingSystemPermissionException('Unable to persist player logout.'));
        }

        return resolve($rounds);
    }

    public function getRounds(array $rounds, ?array $ckeys = [], ?array $overrideRounds = null): array
    {
        $source = $overrideRounds ?? $rounds;
        if (! $ckeys) {
            return $source;
        }

        return array_filter($source, static function (array $round) use ($ckeys): bool {
            foreach ($ckeys as $ckey) {
                if (! isset($round['players'][$ckey])) {
                    return false;
                }
            }

            return true;
        });
    }

    public function getRound(array $rounds, string $gameId): array
    {
        return $rounds[$gameId] ?? [];
    }
}
