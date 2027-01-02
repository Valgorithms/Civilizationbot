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

namespace Civ13\Player;

use Civ13\Civ13;
use Civ13\Exceptions\VerifierException;
use Discord\Discord;
use Discord\Helpers\Collection;
use Discord\Helpers\CollectionInterface;
use Discord\Parts\User\Member;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Async\async;
use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Handles remote/provisional verification registration and deregistration workflows.
 */
final class VerifierRegistrationService
{
    public function __construct(
        private readonly ?Discord $discord,
        private readonly ?LoggerInterface $logger,
        private readonly string $verifyUrl,
    ) {
    }

    public function provision(
        ?string $ckey,
        ?string $discordId,
        Civ13 $civ13,
        CollectionInterface $provisional,
        VerifierIndex $index,
        callable $isVerifiedFn,
    ): PromiseInterface {
        if (! $ckey || ! $discordId) {
            return reject(new \InvalidArgumentException('Invalid format! Please use the format `provision <byond username>; <discord id>`.'));
        }
        if (! $ckey = Civ13::sanitizeInput($ckey)) {
            return reject(new \InvalidArgumentException('Byond username was not passed. Please use the format `provision <byond username>; <discord id>`.'));
        }
        if (! is_numeric($discordId = Civ13::sanitizeInput($discordId))) {
            return reject(new \InvalidArgumentException("Discord id `$discordId` must be numeric."));
        }
        if ($isVerifiedFn($ckey, $discordId)) {
            return reject(new VerifierException("Either Byond account `$ckey` or <@$discordId> has already been verified."));
        }
        if (! $provisional->get('ss13', $ckey)) {
            $provisional->pushitem(['ss13' => $ckey, 'discord' => $discordId]);
            $index->invalidate();
            $civ13->VarSave('provisional.json', $provisional->toArray());
        }

        return resolve("Provisional registration for `$ckey` to <@$discordId> has been added.");
    }

    /**
     * @return array{success: bool, error: string}
     */
    public function handleVerifyResponse(
        string $ckey,
        string $discordId,
        bool $provisional,
        int $httpStatus,
        string $response,
        Civ13 $civ13,
        CollectionInterface $pending,
        CollectionInterface $provisionalCollection,
        VerifierIndex $index,
        callable $refreshVerifiedFn,
        callable $provisionalRegFn,
        callable $statusUpdateFn,
        callable $verifiedMemberFn,
    ): array {
        switch ($httpStatus) {
            case 200:
                $pending->offsetUnset($discordId);
                $refreshVerifiedFn(false);

                return $this->applyVerifiedMemberSuccess($ckey, $discordId, $civ13);

            case 400:
                $refreshVerifiedFn(false);

                return [
                    'success' => false,
                    'error' => $this->websiteError($civ13->technician_id, 'The verification website couldn\'t process that request. This is usually temporary — try again in a moment.'),
                ];

            case 401:
                return [
                    'success' => false,
                    'error' => $this->websiteError($civ13->technician_id, 'I do not currently have the necessary authorization from the website to complete your request. Please try again later.'),
                ];

            case 403:
                $refreshVerifiedFn(false);

                return $this->applyAlreadyVerifiedRole($ckey, $discordId, $civ13, $verifiedMemberFn);

            case 0:
                $statusUpdateFn($civ13->verifier_online = false);
                $error = $this->websiteError($civ13->technician_id, 'The website could not be reached. Please try again later.');
                if (! $provisional) {
                    $this->persistProvisional($ckey, $discordId, $civ13, $provisionalCollection, $index);
                    $error = $provisionalRegFn($ckey, $discordId)
                        ? "The website could not be reached. Provisionally registered `$ckey` with Discord ID <@$discordId>."
                        : $error . PHP_EOL . 'Provisional registration is already pending and a new provisional role will not be provided at this time.';
                }

                return ['success' => false, 'error' => $error];

            default:
                return ['success' => false, 'error' => $this->httpStatusError($civ13->technician_id, $httpStatus, $response)];
        }
    }

    /**
     * @return PromiseInterface<array{success: bool, error: string}>
     */
    public function handleVerifyResponseAsync(
        string $ckey,
        string $discordId,
        bool $provisional,
        int $httpStatus,
        string $response,
        Civ13 $civ13,
        CollectionInterface $pending,
        CollectionInterface $provisionalCollection,
        VerifierIndex $index,
        callable $refreshVerifiedAsyncFn,
        callable $provisionalRegAsyncFn,
        callable $statusUpdateFn,
        callable $verifiedMemberFn,
    ): PromiseInterface {
        switch ($httpStatus) {
            case 200:
                $pending->offsetUnset($discordId);

                return $refreshVerifiedAsyncFn(false)->then(
                    fn (): array => $this->applyVerifiedMemberSuccess($ckey, $discordId, $civ13),
                    fn (): array => $this->applyVerifiedMemberSuccess($ckey, $discordId, $civ13),
                );

            case 400:
                $error = $this->websiteError($civ13->technician_id, 'The verification website couldn\'t process that request. This is usually temporary — try again in a moment.');

                return $refreshVerifiedAsyncFn(false)->then(
                    static fn (): array => ['success' => false, 'error' => $error],
                    static fn (): array => ['success' => false, 'error' => $error],
                );

            case 401:
                return resolve([
                    'success' => false,
                    'error' => $this->websiteError($civ13->technician_id, 'I do not currently have the necessary authorization from the website to complete your request. Please try again later.'),
                ]);

            case 403:
                return $refreshVerifiedAsyncFn(false)->then(
                    fn (): array => $this->applyAlreadyVerifiedRole($ckey, $discordId, $civ13, $verifiedMemberFn),
                    fn (): array => $this->applyAlreadyVerifiedRole($ckey, $discordId, $civ13, $verifiedMemberFn),
                );

            case 0:
                $statusUpdateFn($civ13->verifier_online = false);
                $error = $this->websiteError($civ13->technician_id, 'The website could not be reached. Please try again later.');
                if (! $provisional) {
                    $this->persistProvisional($ckey, $discordId, $civ13, $provisionalCollection, $index);

                    return $provisionalRegAsyncFn($ckey, $discordId)->then(
                        static fn (bool $provisioned): array => [
                            'success' => false,
                            'error' => $provisioned
                                ? "The website could not be reached. Provisionally registered `$ckey` with Discord ID <@$discordId>."
                                : $error . PHP_EOL . 'Provisional registration is already pending and a new provisional role will not be provided at this time.',
                        ]
                    );
                }

                return resolve(['success' => false, 'error' => $error]);

            default:
                return resolve([
                    'success' => false,
                    'error' => $this->httpStatusError($civ13->technician_id, $httpStatus, $response),
                ]);
        }
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function unverify(
        string $id,
        Civ13 $civ13,
        CollectionInterface &$verified,
        VerifierIndex $index,
        callable $unverifyRequestFn,
        callable $refreshVerifiedFn,
        callable $statusUpdateFn,
    ): array {
        $prep = $this->prepareUnverify($id, $civ13, $verified, $index);
        if (isset($prep['error'])) {
            return $prep['error'];
        }
        $removed = $prep['removed'];
        $message = '';
        if ($this->verifyUrl !== '') {
            ['response' => $response, 'http_status' => $httpStatus] = $unverifyRequestFn($id);
            $applied = $this->applyUnverifyHttpStatus($id, (int) $httpStatus, (string) $response, $civ13, $removed, $statusUpdateFn);
            $message = $applied['message'];
            if ($applied['refresh']) {
                $refreshVerifiedFn(false);
            }
        }

        return $this->finalizeUnverify($message, $removed);
    }

    /**
     * @return PromiseInterface<array{success: bool, message: string}>
     */
    public function unverifyAsync(
        string $id,
        Civ13 $civ13,
        CollectionInterface &$verified,
        VerifierIndex $index,
        callable $unverifyRequestAsyncFn,
        callable $refreshVerifiedAsyncFn,
        callable $statusUpdateFn,
    ): PromiseInterface {
        $prep = $this->prepareUnverify($id, $civ13, $verified, $index);
        if (isset($prep['error'])) {
            return resolve($prep['error']);
        }
        $removed = $prep['removed'];
        if ($this->verifyUrl === '') {
            return resolve($this->finalizeUnverify('', $removed));
        }

        return $unverifyRequestAsyncFn($id)->then(
            function (array $res) use ($id, $civ13, $removed, $refreshVerifiedAsyncFn, $statusUpdateFn): PromiseInterface {
                $applied = $this->applyUnverifyHttpStatus(
                    $id,
                    (int) ($res['http_status'] ?? 0),
                    (string) ($res['response'] ?? ''),
                    $civ13,
                    $removed,
                    $statusUpdateFn,
                );
                if ($applied['refresh']) {
                    return $refreshVerifiedAsyncFn(false)->then(
                        fn (): array => $this->finalizeUnverify($applied['message'], $removed),
                        fn (): array => $this->finalizeUnverify($applied['message'], $removed),
                    );
                }

                return resolve($this->finalizeUnverify($applied['message'], $removed));
            }
        );
    }

    public function provisionalRegistration(
        string $ckey,
        string $discordId,
        Civ13 $civ13,
        CollectionInterface $verified,
        CollectionInterface $provisional,
        VerifierIndex $index,
        callable $verifyFn,
    ): bool {
        $run = null;
        $run = function (string $ckey, string $discordId) use (&$run, $civ13, $verified, $provisional, $index, $verifyFn): bool {
            $channel = isset($civ13->channel_ids['staff_bot']) ? $this->discord?->getChannel($civ13->channel_ids['staff_bot']) : null;
            if ($verified->get('discord', $discordId)) {
                $provisional->pull($ckey);
                $index->invalidate();
                $civ13->VarSave('provisional.json', $provisional->toArray());
                if ($channel) {
                    $civ13->sendMessage($channel, "User <@$discordId> is already verified and could not be provisionally registered.");
                }

                return false;
            }
            $result = $this->verifyUrl !== '' ? $verifyFn($ckey, $discordId, true) : [];

            return $this->handleProvisionalVerifyResult(
                $ckey,
                $discordId,
                $result,
                $civ13,
                $provisional,
                $index,
                $channel,
                async(static function () use (&$run, $ckey, $discordId, $civ13): void {
                    unset($civ13->timers['provisional_registration_' . $discordId]);
                    $run($ckey, $discordId);
                })
            );
        };

        return $run($ckey, $discordId);
    }

    /**
     * @return PromiseInterface<bool>
     */
    public function provisionalRegistrationAsync(
        string $ckey,
        string $discordId,
        Civ13 $civ13,
        CollectionInterface $verified,
        CollectionInterface $provisional,
        VerifierIndex $index,
        callable $verifyAsyncFn,
    ): PromiseInterface {
        $run = null;
        $run = function (string $ckey, string $discordId) use (&$run, $civ13, $verified, $provisional, $index, $verifyAsyncFn): PromiseInterface {
            $channel = isset($civ13->channel_ids['staff_bot']) ? $this->discord?->getChannel($civ13->channel_ids['staff_bot']) : null;
            if ($verified->get('discord', $discordId)) {
                $provisional->pull($ckey);
                $index->invalidate();
                $civ13->VarSave('provisional.json', $provisional->toArray());
                if ($channel) {
                    $civ13->sendMessage($channel, "User <@$discordId> is already verified and could not be provisionally registered.");
                }

                return resolve(false);
            }

            $verifyPromise = $this->verifyUrl !== '' ? $verifyAsyncFn($ckey, $discordId, true) : resolve([]);

            return $verifyPromise->then(function (array $result) use (&$run, $ckey, $discordId, $civ13, $provisional, $index, $channel): bool {
                return $this->handleProvisionalVerifyResult(
                    $ckey,
                    $discordId,
                    $result,
                    $civ13,
                    $provisional,
                    $index,
                    $channel,
                    async(static function () use (&$run, $ckey, $discordId, $civ13): void {
                        unset($civ13->timers['provisional_registration_' . $discordId]);
                        $run($ckey, $discordId)->then(null, $civ13->onRejectedDefault ?? static function (): void {});
                    })
                );
            });
        };

        return $run($ckey, $discordId);
    }

    /** @return array{success: bool, error: string} */
    private function applyVerifiedMemberSuccess(string $ckey, string $discordId, Civ13 $civ13): array
    {
        $error = "`$ckey` " . (isset($civ13->ages[$ckey]) ? "- ({$civ13->ages[$ckey]})" : '') . " has been verified and registered to <@$discordId> (Civ13)";
        if (! isset($civ13->ages[$ckey])) {
            $civ13->ages[$ckey] = $civ13->getByondAge($ckey) ?: null;
        }
        if (! $member = $this->discord?->guilds?->get('id', $civ13->civ13_guild_id)?->members?->get('id', $discordId)) {
            return ['success' => false, 'error' => "($ckey - " . ($civ13->ages[$ckey] ?? 'N/A') . ") was verified but the member couldn't be found in the server."];
        }
        $channel = isset($civ13->channel_ids['staff_bot']) ? $this->discord?->getChannel($civ13->channel_ids['staff_bot']) : null;
        if (isset($civ13->panic_bans[$ckey])) {
            $civ13->__panicUnban($ckey);
            $error .= ' and the panic bunker ban removed.';
            if (! $member->roles->has($civ13->role_ids['Verified'])) {
                $civ13->addDiscordRole($member, $civ13->role_ids['Verified'], "approveme verified ($ckey)");
            }
            if ($channel) {
                $civ13->sendMessage($channel, "Verified and removed the panic bunker ban from $member (`$ckey` - {$civ13->ages[$ckey]}).");
            }
        } elseif ($civ13->bancheck($ckey, true)) {
            if (! $member->roles->has($civ13->role_ids['Verified'])) {
                $civ13->replaceDiscordRoles($member, [$civ13->role_ids['Verified'], $civ13->role_ids['Banished']], "approveme verified ($ckey)");
            }
            if ($channel) {
                $civ13->sendMessage($channel, "Added the banished role to $member (`$ckey` - {$civ13->ages[$ckey]}).");
            }
        } else {
            if (! $member->roles->has($civ13->role_ids['Verified'])) {
                $civ13->addDiscordRole($member, $civ13->role_ids['Verified'], "approveme verified ($ckey)");
            }
            if ($channel) {
                $civ13->sendMessage($channel, "Verified $member. (`$ckey`" . (isset($civ13->ages[$ckey]) ? " - {$civ13->ages[$ckey]})" : ')'));
            }
        }

        return ['success' => true, 'error' => $error];
    }

    /** @return array{success: bool, error: string} */
    private function applyAlreadyVerifiedRole(string $ckey, string $discordId, Civ13 $civ13, callable $verifiedMemberFn): array
    {
        if (($guild = $this->discord?->guilds?->get('id', $civ13->civ13_guild_id))
            && ($members = $guild->members->filter(static fn (Member $member) => ! $member->roles->has($civ13->role_ids['Verified']) && ! $member->roles->has($civ13->role_ids['Banished']) && ! $member->roles->has($civ13->role_ids['Permabanished'])))
            && ($member = $members->get('id', $discordId))
            && ($m = $verifiedMemberFn($member))) {
            $civ13->addDiscordRole($m, $civ13->role_ids['Verified'], "approveme verified ($ckey)");
        }

        return ['success' => false, 'error' => "Either Byond account `$ckey` or <@$discordId> has already been verified."];
    }

    private function persistProvisional(string $ckey, string $discordId, Civ13 $civ13, CollectionInterface $provisionalCollection, VerifierIndex $index): void
    {
        if (! $provisionalCollection->get('ss13', $ckey)) {
            $provisionalCollection->pushitem(['ss13' => $ckey, 'discord' => $discordId]);
            $index->invalidate();
            $civ13->VarSave('provisional.json', $provisionalCollection->toArray());
        }
    }

    /** @return array{error?: array{success: bool, message: string}, removed?: array} */
    private function prepareUnverify(string $id, Civ13 $civ13, CollectionInterface &$verified, VerifierIndex $index): array
    {
        if (! $verifiedArray = $civ13->VarLoad('verified.json')) {
            $this->logger?->warning('Unable to load the verified list.');

            return ['error' => ['success' => false, 'message' => 'Unable to load the verified list.']];
        }
        $removed = array_filter($verifiedArray, static fn ($value): bool => $value['ss13'] === $id || $value['discord'] === $id);
        if (! $removed) {
            $this->logger?->info("Unable to find `$id` in the verified list.");

            return ['error' => ['success' => false, 'message' => "Unable to find `$id` in the verified list."]];
        }
        $verifiedArray = array_values(array_diff_key($verifiedArray, $removed));
        $verified = new Collection($verifiedArray, 'discord');
        $index->invalidate();
        $civ13->VarSave('verified.json', $verifiedArray);

        return ['removed' => $removed];
    }

    /** @return array{message: string, refresh: bool} */
    private function applyUnverifyHttpStatus(string $id, int $httpStatus, string $response, Civ13 $civ13, array $removed, callable $statusUpdateFn): array
    {
        switch ($httpStatus) {
            case 200:
                $guild = $this->discord?->guilds?->get('id', $civ13->civ13_guild_id);
                $members = [];
                foreach ($removed as $item) {
                    if ($guild && isset($item['discord']) && $member = $guild->members->get('id', $item['discord'])) {
                        $members[] = $member;
                    }
                }
                $message = ! $members ? "`$id` was unverified but the member couldn't be found in the server." : '';
                foreach ($members as $member) {
                    if (isset($civ13->role_ids['Verified']) && $member->roles->has($civ13->role_ids['Verified'])) {
                        $civ13->replaceDiscordRoles($member, [], "unverified ($id)");
                    }
                }
                if ($channel = isset($civ13->channel_ids['staff_bot']) ? $this->discord?->getChannel($civ13->channel_ids['staff_bot']) : null) {
                    $civ13->sendMessage($channel, "Unverified `$id`.");
                }

                return ['message' => $message, 'refresh' => true];
            case 403:
                return ['message' => "ID `$id` was not already verified.", 'refresh' => true];
            case 405:
                return ['message' => $this->websiteError($civ13->technician_id, 'The method used to access the website is not allowed. Please check the configuration of the website.') . " Reason: $response", 'refresh' => false];
            case 0:
                $statusUpdateFn($civ13->verifier_online = false);

                return ['message' => $this->websiteError($civ13->technician_id, 'The website could not be reached. Please try again later.'), 'refresh' => false];
            default:
                return ['message' => $this->httpStatusError($civ13->technician_id, $httpStatus, $response), 'refresh' => false];
        }
    }

    /** @return array{success: bool, message: string} */
    private function finalizeUnverify(string $message, array $removed): array
    {
        $removedItems = implode(PHP_EOL, array_map(static fn ($item) => json_encode($item, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), $removed));
        if ($removedItems) {
            $message = ltrim($message . PHP_EOL . 'Removed from the verified list: ```json' . PHP_EOL . $removedItems . PHP_EOL . '```');
        }
        if ($message) {
            $this->logger?->info($message);
        }

        return ['success' => true, 'message' => $message];
    }

    private function handleProvisionalVerifyResult(
        string $ckey,
        string $discordId,
        array $result,
        Civ13 $civ13,
        CollectionInterface $provisional,
        VerifierIndex $index,
        mixed $channel,
        callable $retryFn,
    ): bool {
        if (! empty($result['success'])) {
            $provisional->pull($ckey);
            $index->invalidate();
            $civ13->VarSave('provisional.json', $provisional->toArray());
            if ($channel) {
                $civ13->sendMessage($channel, "Successfully verified Byond account `$ckey` with Discord ID <@$discordId>.");
            }

            return false;
        }
        $member = $this->discord?->guilds?->get('id', $civ13->civ13_guild_id)?->members?->get('id', $discordId);
        if (! empty($result['error'])) {
            if (str_starts_with($result['error'], 'The website') || $this->verifyUrl === '') {
                if ($member && $this->verifyUrl !== '' && $this->discord !== null) {
                    if (! isset($civ13->timers['provisional_registration_' . $discordId])) {
                        $civ13->timers['provisional_registration_' . $discordId] = $this->discord->getLoop()->addTimer(1800, $retryFn);
                    }
                    if (! $member->roles->has($civ13->role_ids['Verified']) && $channel) {
                        $civ13->sendMessage($channel, "Failed to verify Byond account `$ckey` with Discord ID <@$discordId>: {$result['error']}" . PHP_EOL . 'Providing provisional verification role and trying again in 30 minutes... ');
                    }
                }
                if ($member && ! $member->roles->has($civ13->role_ids['Verified'])) {
                    $civ13->replaceDiscordRoles($member, [$civ13->role_ids['Verified']], "Provisional verification `$ckey`");
                }

                return true;
            }
            if ($member && $member->roles->has($civ13->role_ids['Verified'])) {
                $civ13->replaceDiscordRoles($member, [], 'Provisional verification failed');
            }
            $provisional->pull($ckey);
            $index->invalidate();
            $civ13->VarSave('provisional.json', $provisional->toArray());
            if ($channel) {
                $civ13->sendMessage($channel, "Failed to verify Byond account `$ckey` with Discord ID <@$discordId>: {$result['error']}");
            }

            return false;
        }
        if ($channel) {
            $civ13->sendMessage($channel, "Something went wrong trying to process the provisional registration for Byond account `$ckey` with Discord ID <@$discordId>. If this error persists, contact <@{$civ13->technician_id}>.");
        }

        return false;
    }

    public function websiteError(string $technicianId, string $message): string
    {
        return $message . PHP_EOL . "If this error persists, contact <@{$technicianId}>.";
    }

    public function httpStatusError(string $technicianId, int $httpStatus, string $response): string
    {
        $msg = match ($httpStatus) {
            404 => 'The website could not be found or is misconfigured. Please try again later.',
            502 => 'The website is temporarily unavailable. Please try again later.',
            503 => 'The website timed out while attempting to process the request because the database is currently unreachable. Please try again later.',
            504 => 'The website timed out while attempting to process the request. Please try again later.',
            default => "There was an error attempting to process the request: [$httpStatus] $response",
        };

        return $this->websiteError($technicianId, $msg);
    }
}
