<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Support\Permissions;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BlueprintService
{
    /**
     * Save a user's current effective permission set (base role + overrides) as a reusable blueprint.
     *
     * @param  array<string, array<string, string>>|null  $liveOverrides
     */
    public function saveUserAsBlueprint(
        User $user,
        string $name,
        ?string $description = null,
        ?UserRole $operationalRole = null,
        bool $assignToUser = true,
        ?array $liveOverrides = null,
    ): UserRoleRecord {
        $trimmedName = trim($name);
        $this->ensureUniqueRoleName($trimmedName);

        return DB::transaction(function () use ($user, $trimmedName, $description, $operationalRole, $assignToUser, $liveOverrides): UserRoleRecord {
            $lockedUser = User::query()->with('userRole')->lockForUpdate()->findOrFail($user->id);

            $resolved = Permissions::resolveUserPermissions($lockedUser, $liveOverrides);
            Permissions::assertWithinCeiling($resolved, auth()->user(), 'name');
            $effectiveRole = $operationalRole ?? ($lockedUser->role === UserRole::Admin ? UserRole::Staff : ($lockedUser->role ?? UserRole::Staff));

            if ($effectiveRole === UserRole::Admin) {
                $effectiveRole = UserRole::Staff;
            }

            $blueprint = UserRoleRecord::create([
                'name' => $trimmedName,
                'description' => filled($description) ? trim($description) : null,
                'operational_role' => $effectiveRole,
                'source_role_id' => $lockedUser->user_role_id,
                'permissions' => Permissions::cleanForRole($resolved),
            ]);

            if ($assignToUser && ! Permissions::isAdmin($lockedUser)) {
                $lockedUser->forceFill([
                    'user_role_id' => $blueprint->id,
                    'role' => $blueprint->operationalType(),
                    'permission_overrides' => null,
                ])->save();
            }

            return $blueprint;
        });
    }

    /**
     * Clone an existing system role or custom blueprint into a new custom blueprint.
     */
    public function cloneBlueprint(
        UserRoleRecord $source,
        string $name,
        ?string $description = null,
        ?UserRole $operationalRole = null,
    ): UserRoleRecord {
        $trimmedName = trim($name);
        $this->ensureUniqueRoleName($trimmedName);

        $resolved = $source->isAdministrator()
            ? collect(Permissions::editableGroups())
                ->mapWithKeys(fn (array $group, string $key): array => [
                    $key => array_fill_keys(array_keys($group['abilities']), 'allow'),
                ])
                ->all()
            : Permissions::resolveRolePermissions($source);

        Permissions::assertWithinCeiling($resolved, auth()->user(), 'name');

        $effectiveOperational = $operationalRole ?? ($source->isAdministrator() ? UserRole::Staff : $source->operationalType());

        if ($effectiveOperational === UserRole::Admin) {
            $effectiveOperational = UserRole::Staff;
        }

        return UserRoleRecord::create([
            'name' => $trimmedName,
            'description' => filled($description) ? trim($description) : $source->description,
            'operational_role' => $effectiveOperational,
            'source_role_id' => $source->id,
            'permissions' => Permissions::cleanForRole($resolved),
        ]);
    }

    /**
     * Compute minimal overrides to load onto the target user so they match another blueprint's effective permissions.
     *
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public function overridesFromBlueprint(User $target, UserRoleRecord $blueprint): array
    {
        $target->loadMissing('userRole');
        $targetBase = $target->userRole;

        $blueprintResolved = $blueprint->isAdministrator()
            ? collect(Permissions::editableGroups())
                ->mapWithKeys(fn (array $group, string $key): array => [
                    $key => array_fill_keys(array_keys($group['abilities']), 'allow'),
                ])
                ->all()
            : Permissions::resolveRolePermissions($blueprint);

        if ($targetBase) {
            return Permissions::minimalOverridesForTarget($targetBase, $blueprintResolved);
        }

        return Permissions::minimalOverridesForTarget(
            new UserRoleRecord(['permissions' => []]),
            $blueprintResolved,
        );
    }

    /**
     * Compute minimal overrides to load onto the target user so they match a teammate's exact effective permissions.
     *
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public function overridesFromUser(User $target, User $source): array
    {
        $target->loadMissing('userRole');
        $sourceResolved = Permissions::resolveUserPermissions($source);

        if ($target->userRole) {
            return Permissions::minimalOverridesForTarget($target->userRole, $sourceResolved);
        }

        return $sourceResolved;
    }

    /**
     * Switch a user onto a blueprint and optionally clear personal overrides.
     */
    public function assignBlueprint(User $user, UserRoleRecord $blueprint, bool $clearOverrides = true): void
    {
        DB::transaction(function () use ($user, $blueprint, $clearOverrides): void {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->id);

            $lockedUser->user_role_id = $blueprint->id;
            $lockedUser->role = $blueprint->operationalType();

            if ($clearOverrides || $blueprint->isAdministrator()) {
                $lockedUser->permission_overrides = null;
            }

            $lockedUser->save();
        });
    }

    public function deleteBlueprint(UserRoleRecord $blueprint): void
    {
        if (! $blueprint->canBeDeleted()) {
            throw ValidationException::withMessages([
                'blueprint' => $blueprint->isSystem()
                    ? 'Built-in system roles cannot be deleted.'
                    : 'Reassign all users off this blueprint before deleting it.',
            ]);
        }

        $blueprint->delete();
    }

    private function ensureUniqueRoleName(string $name): void
    {
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Enter a blueprint name.']);
        }

        if (UserRoleRecord::query()->where('name', $name)->exists()) {
            throw ValidationException::withMessages(['name' => 'A role blueprint with this name already exists.']);
        }
    }
}
