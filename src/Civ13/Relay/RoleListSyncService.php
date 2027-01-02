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

namespace Civ13\Relay;

use Civ13\Civ13;
use Civ13\Exceptions\InvalidConfigException;
use Civ13\Exceptions\MissingSystemPermissionException;
use Civ13\Exceptions\VerifierException;
use Civ13\Server\GuardedRoleFormatter;
use Civ13\Server\Ipc;
use Civ13\Verifier;
use Discord\Discord;
use Discord\Parts\User\Member;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Generates and atomically replaces server role list files (`admins.txt`, `whitelist.txt`, `factionlist.txt`).
 */
final class RoleListSyncService
{
    public const array ADMIN_PERMISSIONS = [
        'Owner' => ['Host', '65535'],
        'Chief Technical Officer' => ['Chief Technical Officer', '65535'],
        'Host' => ['Host', '65535'],
        'Head Admin' => ['Head Admin', '16382'],
        'Ambassador' => ['Ambassador', '16382'],
        'Admin' => ['Admin', '16254'],
    ];

    public const array GOD_PERMISSION = ['God' => ['God', '0']];

    public function __construct(
        private readonly ?Discord $discord,
        private readonly LoggerInterface $logger,
        private readonly string $guildId,
    ) {
    }

    public static function adminPermissions(array $roleIds): array
    {
        $god = $roleIds['God'] ?? null;
        if (! is_string($god) || preg_match('/^[1-9][0-9]{16,19}$/D', $god) !== 1) {
            return self::ADMIN_PERMISSIONS;
        }
        foreach (self::ADMIN_PERMISSIONS as $name => $_) {
            if (($roleIds[$name] ?? null) === $god) {
                return self::ADMIN_PERMISSIONS;
            }
        }

        return self::ADMIN_PERMISSIONS + self::GOD_PERMISSION;
    }

    public function updateFilesFromMemberRoles(?Verifier $verifier, callable $callback, array $filePaths, array $requiredRoles): PromiseInterface
    {
        if ($verifier === null) {
            $this->logger->error($err = 'Unable to update files from member roles: Verifier is not set.');

            return reject(new VerifierException($err));
        }
        $beforeReplace = $callback instanceof GuardedRoleFormatter ? $callback->beforeWrite(...) : null;
        $fileContents = '';
        foreach ($verifier->verified as $item) {
            if ($member = $verifier->getVerifiedMember($item)) {
                $fileContents .= $callback($member, $item, $requiredRoles);
            }
        }
        try {
            foreach ($filePaths as $fp) {
                Ipc::replace($fp, $fileContents, $beforeReplace);
            }
        } catch (\Throwable $error) {
            return reject($error);
        }

        return resolve(null);
    }

    public function whitelistUpdate(
        bool $enabled,
        callable $hasRequiredRolesFn,
        ?Verifier $verifier,
        string $whitelistPath,
        array $roleIds,
        callable $updateFn,
        ?array $requiredRoles = ['Verified'],
    ): PromiseInterface {
        $requiredRoles ??= ['Verified'];
        if (! $hasRequiredRolesFn($requiredRoles) || ! $enabled) {
            return reject(new \RuntimeException('Role list update unavailable or inaccessible.'));
        }
        $beforeReplace = null;
        if (($verifier->readOnly ?? false) === true) {
            $records = iterator_to_array($verifier->verified, false);
            if (! $verifier->hostedAccessAuthority($records)) {
                return reject(new \RuntimeException('Role list update unavailable or inaccessible.'));
            }
            $beforeReplace = static function () use ($verifier, $records): void {
                $current = iterator_to_array($verifier->verified, false);
                if ($current !== $records || ! $verifier->hostedAccessAuthority($current)) {
                    throw new \RuntimeException('Role list update unavailable or inaccessible.');
                }
            };
        }
        if (! @touch($whitelistPath)) {
            $this->logger->warning("Unable to open `{$whitelistPath}`");

            return reject(new \RuntimeException('Role list update unavailable or inaccessible.'));
        }

        $callback = static function (Member $member, array $item, array $roles) use ($roleIds): string {
            $string = '';
            foreach ($roles as $role) {
                if ($member->roles->has($roleIds[$role])) {
                    $string .= "{$item['ss13']} = {$item['discord']}" . PHP_EOL;
                }
            }

            return $string;
        };
        if ($beforeReplace !== null) {
            $callback = new GuardedRoleFormatter($callback, $beforeReplace);
        }

        return $updateFn($callback, [$whitelistPath], $requiredRoles);
    }

    public function factionlistUpdate(
        bool $enabled,
        callable $hasRequiredRolesFn,
        string $factionlistPath,
        array $roleIds,
        callable $updateFn,
        ?array $requiredRoles = null,
    ): PromiseInterface {
        if (! $enabled) {
            return reject(new \RuntimeException('Role list update unavailable or inaccessible.'));
        }
        if (! $requiredRoles) {
            $requiredRoles = array_merge(Civ13::faction_teams, Civ13::faction_admins);
        }
        if (! $hasRequiredRolesFn($requiredRoles)) {
            return reject(new \RuntimeException('Role list update unavailable or inaccessible.'));
        }
        if (! @touch($factionlistPath)) {
            $this->logger->warning("Unable to open `{$factionlistPath}`");

            return reject(new \RuntimeException('Role list update unavailable or inaccessible.'));
        }

        $callback = static function (Member $member, array $item, array $roles) use ($roleIds): string {
            return array_reduce($roles, static function (string $carry, string $role) use ($member, $item, $roleIds): string {
                return $member->roles->has($roleIds[$role])
                    ? $carry . "{$item['ss13']};{$role}" . PHP_EOL
                    : $carry;
            }, '');
        };

        return $updateFn($callback, [$factionlistPath], $requiredRoles);
    }

    public function adminlistUpdate(
        bool $enabled,
        callable $hasRequiredRolesFn,
        string $adminsPath,
        array $roleIds,
        callable $updateFn,
        ?array $requiredRoles = null,
    ): PromiseInterface {
        if (! $enabled) {
            return reject(new \LogicException('Game server is not enabled.'));
        }
        if (! $requiredRoles) {
            $requiredRoles = self::adminPermissions($roleIds);
            if (isset($requiredRoles['God']) && ! $this->discord?->guilds->get('id', $this->guildId)?->roles->get('id', $roleIds['God'])) {
                unset($requiredRoles['God']);
            }
        }
        if (! $hasRequiredRolesFn(array_keys($requiredRoles))) {
            $this->logger->warning($err = 'Missing required roles for adminlist update.');

            return reject(new InvalidConfigException($err));
        }
        if (! @touch($adminsPath)) {
            $this->logger->warning($err = "Unable to open `{$adminsPath}`");

            return reject(new MissingSystemPermissionException($err));
        }

        $callback = static function (Member $member, array $item, array $roles) use ($roleIds): string {
            $string = '';
            $checkedIds = [];
            foreach (array_keys($roles) as $role) {
                if ($member->roles->has($roleIds[$role]) && ! in_array($member->id, $checkedIds, true)) {
                    $string .= "{$item['ss13']};{$roles[$role][0]};{$roles[$role][1]}|||\n";
                    $checkedIds[] = $member->id;
                }
            }

            return $string;
        };

        return $updateFn($callback, [$adminsPath], $requiredRoles);
    }

    public function listadmins(string $adminsPath): string|false
    {
        if (($admins = @file_get_contents($adminsPath)) === false) {
            $this->logger->warning("Unable to read `{$adminsPath}`");

            return false;
        }

        return $admins;
    }
}
