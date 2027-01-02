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

namespace Civ13\Core;

use Discord\Discord;
use Discord\Helpers\Collection;
use Discord\Helpers\ExCollectionInterface;
use Discord\Parts\Guild\Guild;
use Discord\Parts\Guild\Role;
use Discord\Parts\User\Member;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

/**
 * Discord guild role resolution, permission/rank inspection, and role mutation helpers.
 */
final class DiscordRoleService
{
    /**
     * @param array<string, string> $roleIds
     * @param list<string>          $unsetRoleKeys
     * @param list<string>          $factionTeams
     */
    public function __construct(
        private readonly ?Discord $discord,
        private readonly ?LoggerInterface $logger,
        private string $guildId,
        private array $roleIds = [],
        private array $unsetRoleKeys = [],
        private readonly array $factionTeams = ['Red Faction', 'Blue Faction'],
    ) {
    }

    public function setGuildId(string $guildId): void
    {
        $this->guildId = $guildId;
    }

    /** @param array<string, string> $roleIds */
    public function setRoleIds(array $roleIds): void
    {
        $this->roleIds = $roleIds;
    }

    /** @return array<string, string> */
    public function getRoleIds(): array
    {
        return $this->roleIds;
    }

    /**
     * @param  array<string> $requiredRoles
     */
    public function hasRequiredConfigRoles(array $requiredRoles = []): bool
    {
        if (! $guild = $this->discord->guilds->get('id', $this->guildId)) {
            $this->logger->error('Guild ' . $this->guildId . ' is missing from the bot');

            return false;
        }
        if ($diff = array_diff($requiredRoles, array_keys($this->roleIds))) {
            $this->logger->error('Required roles are missing from the `role_ids` config', $diff);

            return false;
        }
        foreach ($requiredRoles as $role) {
            if (! isset($this->roleIds[$role]) || ! $guild->roles->get('id', $this->roleIds[$role])) {
                $this->logger->error("$role role is missing from the guild");

                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, string> $roleIds
     * @param  array<string>         $unsetRoleKeys
     * @return array{role_ids: array<string, string>, faction_ids: list<string>}
     */
    public function resolveRoleIds(array $roleIds, array $unsetRoleKeys = []): array
    {
        $this->roleIds = $roleIds;
        $this->unsetRoleKeys = $unsetRoleKeys;
        $factionIds = $this->buildFactionIds();

        try {
            if (! $guild = $this->discord->guilds->get('id', $this->guildId)) {
                return ['role_ids' => $this->roleIds, 'faction_ids' => $factionIds];
            }
            $roles = $guild->roles ?? null;
            if (! is_iterable($roles)) {
                return ['role_ids' => $this->roleIds, 'faction_ids' => $factionIds];
            }
            $names = [];
            foreach ($roles as $role) {
                $names[(string) $role->id] = (string) $role->name;
            }

            return $this->applyRoleNames($names, $this->roleIds, $this->unsetRoleKeys);
        } catch (\Throwable $e) {
            $this->logger->warning('Role name fallback skipped: ' . $e->getMessage());

            return ['role_ids' => $this->roleIds, 'faction_ids' => $factionIds];
        }
    }

    /**
     * @param  array<string, string> $names
     * @param  array<string, string> $roleIds
     * @param  array<string>         $unsetRoleKeys
     * @return array{role_ids: array<string, string>, faction_ids: list<string>}
     */
    public function applyRoleNames(array $names, array $roleIds, array $unsetRoleKeys = []): array
    {
        $this->roleIds = $roleIds;
        $this->unsetRoleKeys = $unsetRoleKeys;
        $wanted = $this->roleIds + array_fill_keys($this->unsetRoleKeys, '');
        foreach (self::fallbackRoleIds($wanted, $names) as $key => $id) {
            if ($id !== '' && ($this->roleIds[$key] ?? null) !== $id) {
                $this->logger->info("Role id for `$key` not found in the guild; using the role named `$key` ($id)");
                $this->roleIds[$key] = $id;
            }
        }

        return ['role_ids' => $this->roleIds, 'faction_ids' => $this->buildFactionIds()];
    }

    /**
     * @param  array<string, string> $roleIds
     * @param  array<string, string> $roles
     * @return array<string, string>
     */
    public static function fallbackRoleIds(array $roleIds, array $roles): array
    {
        $byName = [];
        foreach ($roles as $id => $name) {
            $byName[mb_strtolower($name)] ??= (string) $id;
        }
        foreach ($roleIds as $key => $id) {
            if (isset($roles[(string) $id])) {
                continue;
            }
            $lowerKey = mb_strtolower((string) $key);
            if (isset($byName[$lowerKey])) {
                $roleIds[$key] = $byName[$lowerKey];
            }
        }

        return $roleIds;
    }

    public function checkRolePosition(string $roleId, Guild $guild): bool
    {
        if ($roleId == $guild->id) {
            return false;
        }
        if (! $bot = $guild->members->get('id', $this->discord->id)) {
            return false;
        }
        if (! $role = $guild->roles->get('id', $roleId)) {
            return false;
        }
        foreach ($bot->roles as $brole) {
            if ($brole->position > $role->position && $brole->permissions->manage_roles) {
                return true;
            }
        }

        return false;
    }

    public static function comparePositionTo(Role $role, Role $role2): int
    {
        if ($role->position === $role2->position) {
            return $role2->id <=> $role->id;
        }

        return $role->position <=> $role2->position;
    }

    /**
     * @param ExCollectionInterface<Role> $roles
     */
    public static function getHighestRole(ExCollectionInterface $roles): ?Role
    {
        $highest = null;
        foreach ($roles as $role) {
            if ($highest === null || self::comparePositionTo($role, $highest) > 0) {
                $highest = $role;
            }
        }

        return $highest;
    }

    /**
     * @param array<string>         $allowedRanks
     * @param array<string, string> $roleIds
     */
    public function hasRank(Member $member, array $allowedRanks = ['Owner', 'Chief Technical Officer', 'Ambassador'], ?array $roleIds = null): bool
    {
        $map = $roleIds ?? $this->roleIds;
        foreach ($allowedRanks as $rank) {
            if (isset($map[$rank]) && $member->roles->has($map[$rank])) {
                return true;
            }
        }

        return false;
    }

    public function getRole(string $sanitizedInput): ?Role
    {
        if (! $guild = $this->discord->guilds->get('id', $this->guildId)) {
            return null;
        }

        return is_numeric($sanitizedInput)
            ? $guild->roles->get('id', $sanitizedInput)
            : $guild->roles->get('name', $sanitizedInput);
    }

    public function removeRoles(
        Member $member,
        Collection|array|Role|string|int $roles,
        bool $patch = true,
        bool $canWrite = true,
    ): PromiseInterface {
        if (! $canWrite) {
            return resolve($member);
        }
        $roleIds = array_filter(self::rolesToIdArray($roles), static fn ($roleId) => $member->roles->has($roleId));
        if (! $roleIds) {
            return resolve($member);
        }

        if ($patch) {
            $newRoles = $member->roles->filter(static fn (Role $role) => ! in_array($role->id, $roleIds));

            return $newRoles !== $member->roles
                ? $member->setRoles($newRoles->toArray())
                : resolve($member);
        }

        return array_reduce(
            $roleIds,
            static fn (PromiseInterface $promise, $roleId) => $promise->then(static fn () => $member->removeRole($roleId)),
            resolve($member)
        )->then(static fn () => $member->guild->members->get('id', $member->id));
    }

    public function addRoles(
        Member $member,
        Collection|array|Role|string|int $roles,
        bool $patch = true,
        bool $canWrite = true,
    ): PromiseInterface {
        if (! $canWrite) {
            return resolve($member);
        }
        $roleIds = array_filter(self::rolesToIdArray($roles), static fn ($roleId) => ! $member->roles->has($roleId));
        if (! $roleIds) {
            return resolve($member);
        }

        if ($patch) {
            return $member->setRoles(
                array_merge(
                    $member->roles->map(static fn ($role) => $role->id)->values(),
                    $roleIds
                )
            );
        }

        return array_reduce(
            $roleIds,
            static fn (PromiseInterface $promise, $roleId) => $promise->then(static fn () => $member->addRole($roleId)),
            resolve($member)
        )->then(static fn () => $member->guild->members->get('id', $member->id));
    }

    public function setRoles(
        Member $member,
        Collection|array|Role|string|int $addRoles = [],
        Collection|array|Role|string|int $removeRoles = [],
        bool $canWrite = true,
    ): PromiseInterface {
        if (! $canWrite) {
            return resolve($member);
        }

        $addIds = array_filter(self::rolesToIdArray($addRoles), static fn ($roleId) => ! $member->roles->has($roleId));
        $removeIds = array_filter(self::rolesToIdArray($removeRoles), static fn ($roleId) => $member->roles->has($roleId));
        if (! $addIds && ! $removeIds) {
            return resolve($member);
        }

        $current = [];
        foreach ($member->roles as $role) {
            $current[] = (string) $role->id;
        }

        return $member->setRoles(array_values(array_unique(array_diff(array_merge($current, $addIds), $removeIds))));
    }

    /**
     * @return list<string>
     */
    public static function rolesToIdArray(Collection|array|Role|string|int $roles): array
    {
        if ($roles instanceof Collection && $roles->first() instanceof Role) {
            return $roles->map(static fn ($role) => $role->id)->toArray();
        }
        if (is_array($roles)) {
            return array_values(array_map(static fn ($role) => $role instanceof Role ? (string) $role->id : (string) $role, $roles));
        }
        if ($roles instanceof Role) {
            return [(string) $roles->id];
        }
        if (is_string($roles) || is_int($roles)) {
            return ["$roles"];
        }
        throw new \InvalidArgumentException('Invalid roles array');
    }

    /** @return list<string> */
    private function buildFactionIds(): array
    {
        return array_values(array_filter(array_map(fn ($key) => $this->roleIds[$key] ?? null, $this->factionTeams)));
    }
}
