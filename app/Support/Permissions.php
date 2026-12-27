<?php

namespace App\Support;

use App\Models\JobOrder;
use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\UserRole;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ExportBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\ReplicateAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Repeater;
use Filament\Pages\Page;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class Permissions
{
    private const int USER_ROLE_CACHE_TTL_SECONDS = 3600;

    public const CRUD = [
        'viewAny' => 'See the list',
        'view' => 'View records',
        'create' => 'Create records',
        'update' => 'Edit records',
        'delete' => 'Delete records',
        'deleteAny' => 'Bulk delete records',
        'restore' => 'Restore records',
        'restoreAny' => 'Bulk restore records',
        'forceDelete' => 'Permanently delete records',
        'forceDeleteAny' => 'Bulk permanently delete records',
        'replicate' => 'Duplicate records',
        'reorder' => 'Reorder records',
    ];

    public const STUDIO_CRUD_ABILITIES = [
        'viewAny',
        'view',
        'create',
        'update',
        'delete',
        'deleteAny',
        'restore',
        'restoreAny',
        'forceDelete',
        'forceDeleteAny',
        'replicate',
        'reorder',
        'import',
        'export',
        'exportBulk',
    ];

    public static function isAdmin(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        return self::cachedUserPermissions($user)['is_admin'];
    }

    public static function allows(string $group, string $ability, ?bool $legacy = null, ?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        if (self::isAdmin($user)) {
            return $legacy ?? true;
        }

        if ($group === 'profile') {
            return $legacy ?? true;
        }

        if ($group === 'settings') {
            return match ($ability) {
                'save' => $legacy ?? self::allows('payroll-settings', 'viewAny', self::legacyRole($user) === UserRole::Finance, $user),
                default => $legacy ?? false,
            };
        }

        if (in_array($group, ['users', 'user-roles'], true)) {
            return self::configured($user, $group, $ability) ?? false;
        }

        return self::configured($user, $group, $ability)
            ?? $legacy
            ?? self::legacyAccess($user, $group, $ability);
    }

    public static function configured(User $user, string $group, string $ability): ?bool
    {
        if (self::isAdmin($user) || in_array($group, ['settings', 'profile'], true)) {
            return null;
        }

        $cached = self::cachedUserPermissions($user);
        $state = $user->permission_overrides[$group][$ability] ?? $cached['role_permissions'][$group][$ability] ?? null;

        return match ($state) {
            'allow' => true,
            'deny' => false,
            default => $cached['is_custom_role'] ? false : null,
        };
    }

    public static function legacyRole(?User $user = null): ?UserRole
    {
        $user ??= auth()->user();

        if (! $user) {
            return null;
        }

        $baseRole = self::cachedUserPermissions($user)['base_role'];

        return ($baseRole !== null ? UserRole::tryFrom($baseRole) : null) ?? $user->role;
    }

    public static function defaultAllowsForRole(UserRole $role, string $group, string $ability = ''): bool
    {
        if ($role === UserRole::Admin) {
            return true;
        }

        if ($group === 'dashboard' && $ability !== '') {
            return $role->value === $ability;
        }

        $definition = config("permissions.groups.{$group}", []);

        if ($ability === '') {
            return in_array($role->value, $definition['roles'] ?? [], true);
        }

        $roles = $definition['default_roles'][$ability]
            ?? $definition['default_roles']['*']
            ?? $definition['roles']
            ?? [];

        return in_array($role->value, $roles, true);
    }

    public static function legacyAccess(User $user, string $group, string $ability = ''): bool
    {
        $role = self::legacyRole($user);

        if (! $role) {
            return false;
        }

        return self::defaultAllowsForRole($role, $group, $ability);
    }

    /**
     * @return array<string, array{label: string, module: string, description?: string, roles: list<string>, default_roles?: array<string, list<string>>, sensitive?: list<string>, abilities: array<string, string>}>
     */
    public static function editableGroups(): array
    {
        return collect(config('permissions.groups', []))
            ->except(['settings', 'profile'])
            ->all();
    }

    public static function totalEditableAbilitiesCount(): int
    {
        $count = 0;

        foreach (self::editableGroups() as $group) {
            $count += count($group['abilities'] ?? []);
        }

        return $count;
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public static function resolveDefaultsForBaseRole(?UserRole $baseRole): array
    {
        $resolved = [];

        foreach (self::editableGroups() as $group => $definition) {
            foreach ($definition['abilities'] as $ability => $label) {
                $resolved[$group][$ability] = $baseRole instanceof UserRole
                    && self::defaultAllowsForRole($baseRole, $group, $ability)
                    ? 'allow'
                    : 'deny';
            }
        }

        return $resolved;
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public static function resolveRolePermissions(?UserRoleRecord $role = null, ?array $overridePermissions = null): array
    {
        $resolved = [];
        $stored = $overridePermissions ?? $role?->permissions ?? [];
        $baseRole = $role?->base_role;

        foreach (self::editableGroups() as $group => $definition) {
            foreach ($definition['abilities'] as $ability => $label) {
                $explicit = $stored[$group][$ability] ?? null;

                if (in_array($explicit, ['allow', 'deny'], true)) {
                    $resolved[$group][$ability] = $explicit;

                    continue;
                }

                if ($baseRole instanceof UserRole) {
                    $resolved[$group][$ability] = self::defaultAllowsForRole($baseRole, $group, $ability) ? 'allow' : 'deny';

                    continue;
                }

                $resolved[$group][$ability] = 'deny';
            }
        }

        return $resolved;
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public static function resolveUserPermissions(User $user, ?array $overrideOverrides = null): array
    {
        $cached = self::cachedUserPermissions($user);

        if ($overrideOverrides === null) {
            return $cached['resolved'];
        }

        return self::computeUserPermissions($user, $cached, $overrideOverrides);
    }

    public static function forgetUserCache(User $user): void
    {
        if (! $user->exists) {
            return;
        }

        $roleIds = array_unique([
            0,
            (int) ($user->user_role_id ?? 0),
            (int) ($user->getRawOriginal('user_role_id') ?? 0),
        ]);

        foreach ($roleIds as $roleId) {
            $roleVersion = $roleId > 0 ? self::roleCacheVersion($roleId) : '0';
            Cache::memo()->forget("permissions:user:{$user->id}:role:{$roleId}:{$roleVersion}");
        }
    }

    public static function forgetRoleCache(UserRoleRecord $role): void
    {
        if (! $role->exists) {
            return;
        }

        $timestamp = $role->updated_at?->getTimestamp() ?? time();

        Cache::memo()->forever(
            "permissions:role_version:{$role->id}",
            "{$timestamp}:".Str::ulid()->toBase32(),
        );
    }

    /**
     * @return array{
     *     has_role: bool,
     *     is_admin: bool,
     *     is_custom_role: bool,
     *     base_role: ?string,
     *     role_permissions: array<string, array<string, mixed>>,
     *     resolved: array<string, array<string, 'allow'|'deny'>>,
     * }
     */
    private static function cachedUserPermissions(User $user): array
    {
        if (! self::canUseCachedUserPermissions($user)) {
            $role = $user->loadMissing('userRole')->userRole;

            return self::buildUserPermissionPayload($user, $role);
        }

        return Cache::memo()->remember(
            self::userPermissionCacheKey($user),
            self::USER_ROLE_CACHE_TTL_SECONDS,
            static function () use ($user): array {
                $role = $user->user_role_id
                    ? UserRoleRecord::query()->find($user->user_role_id)
                    : null;

                return self::buildUserPermissionPayload($user, $role);
            },
        );
    }

    private static function canUseCachedUserPermissions(User $user): bool
    {
        return $user->exists
            && ! $user->isDirty(['role', 'user_role_id', 'permission_overrides']);
    }

    private static function userPermissionCacheKey(User $user): string
    {
        $roleId = (int) ($user->user_role_id ?? 0);
        $roleVersion = $roleId > 0 ? self::roleCacheVersion($roleId) : '0';

        return "permissions:user:{$user->id}:role:{$roleId}:{$roleVersion}";
    }

    private static function roleCacheVersion(int $roleId): string
    {
        return (string) Cache::memo()->rememberForever(
            "permissions:role_version:{$roleId}",
            static function () use ($roleId): string {
                $updatedAt = UserRoleRecord::query()
                    ->whereKey($roleId)
                    ->value('updated_at');

                $timestamp = $updatedAt ? strtotime((string) $updatedAt) : 0;

                return ($timestamp ?: 0).':'.Str::ulid()->toBase32();
            },
        );
    }

    /**
     * @return array{
     *     has_role: bool,
     *     is_admin: bool,
     *     is_custom_role: bool,
     *     base_role: ?string,
     *     role_permissions: array<string, array<string, mixed>>,
     *     resolved: array<string, array<string, 'allow'|'deny'>>,
     * }
     */
    private static function buildUserPermissionPayload(User $user, ?UserRoleRecord $role): array
    {
        $base = [
            'has_role' => $role !== null,
            'is_admin' => $role ? $role->isAdministrator() : $user->role === UserRole::Admin,
            'is_custom_role' => $role !== null && ! $role->base_role,
            'base_role' => $role?->base_role?->value,
            'role_permissions' => $role?->permissions ?? [],
        ];

        return [
            ...$base,
            'resolved' => self::computeUserPermissions($user, $base, $user->permission_overrides ?? []),
        ];
    }

    /**
     * @param  array{
     *     has_role: bool,
     *     is_admin: bool,
     *     is_custom_role: bool,
     *     base_role: ?string,
     *     role_permissions: array<string, array<string, mixed>>,
     * }  $roleSnapshot
     * @param  array<string, array<string, mixed>>  $overrides
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    private static function computeUserPermissions(User $user, array $roleSnapshot, array $overrides): array
    {
        $isAdmin = $roleSnapshot['is_admin'];
        $baseRole = $roleSnapshot['base_role'] !== null ? UserRole::tryFrom($roleSnapshot['base_role']) : null;
        $legacyRole = $baseRole ?? $user->role;
        $resolved = [];

        foreach (self::editableGroups() as $group => $definition) {
            foreach ($definition['abilities'] as $ability => $label) {
                if ($isAdmin) {
                    $resolved[$group][$ability] = 'allow';

                    continue;
                }

                $override = $overrides[$group][$ability] ?? null;

                if (in_array($override, ['allow', 'deny'], true)) {
                    $resolved[$group][$ability] = $override;

                    continue;
                }

                if ($roleSnapshot['has_role']) {
                    $explicit = $roleSnapshot['role_permissions'][$group][$ability] ?? null;

                    if (in_array($explicit, ['allow', 'deny'], true)) {
                        $resolved[$group][$ability] = $explicit;

                        continue;
                    }

                    if ($baseRole instanceof UserRole) {
                        $resolved[$group][$ability] = self::defaultAllowsForRole($baseRole, $group, $ability) ? 'allow' : 'deny';

                        continue;
                    }

                    $resolved[$group][$ability] = 'deny';

                    continue;
                }

                $resolved[$group][$ability] = $legacyRole instanceof UserRole
                    && self::defaultAllowsForRole($legacyRole, $group, $ability)
                    ? 'allow'
                    : 'deny';
            }
        }

        return $resolved;
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public static function cleanForRole(?array $state, ?UserRoleRecord $record = null): array
    {
        $permissions = [];
        $baseRole = $record?->base_role;

        foreach (self::editableGroups() as $group => $definition) {
            foreach ($definition['abilities'] as $ability => $label) {
                $value = $state[$group][$ability] ?? null;

                if (! in_array($value, ['allow', 'deny'], true)) {
                    continue;
                }

                if ($baseRole instanceof UserRole) {
                    $default = self::defaultAllowsForRole($baseRole, $group, $ability) ? 'allow' : 'deny';

                    if ($value === $default && ! isset($record->permissions[$group][$ability])) {
                        continue;
                    }

                    $permissions[$group][$ability] = $value;

                    continue;
                }

                if ($value === 'allow') {
                    $permissions[$group][$ability] = 'allow';
                }
            }
        }

        return $permissions;
    }

    /**
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public static function cleanOverrides(?array $state): array
    {
        $overrides = [];

        foreach (self::editableGroups() as $group => $definition) {
            foreach ($definition['abilities'] as $ability => $label) {
                $value = $state[$group][$ability] ?? null;

                if (in_array($value, ['allow', 'deny'], true)) {
                    $overrides[$group][$ability] = $value;
                }
            }
        }

        return $overrides;
    }

    /**
     * @param  array<string, array<string, 'allow'|'deny'>>  $targetResolved
     * @return array<string, array<string, 'allow'|'deny'>>
     */
    public static function minimalOverridesForTarget(?UserRoleRecord $baseRole, array $targetResolved): array
    {
        $baseResolved = self::resolveRolePermissions($baseRole);
        $overrides = [];

        foreach (self::editableGroups() as $group => $definition) {
            foreach ($definition['abilities'] as $ability => $label) {
                $targetDecision = $targetResolved[$group][$ability] ?? 'deny';
                $baseDecision = $baseResolved[$group][$ability] ?? 'deny';

                if ($targetDecision !== $baseDecision) {
                    $overrides[$group][$ability] = $targetDecision;
                }
            }
        }

        return $overrides;
    }

    /**
     * @param  array<string, array<string, 'allow'|'deny'>>  $fromResolved
     * @param  array<string, array<string, 'allow'|'deny'>>  $toResolved
     * @return array{
     *     gained: list<array{group: string, groupLabel: string, ability: string, label: string, sensitive: bool}>,
     *     lost: list<array{group: string, groupLabel: string, ability: string, label: string, sensitive: bool}>,
     *     totalChanges: int,
     * }
     */
    public static function diffPermissions(array $fromResolved, array $toResolved): array
    {
        $gained = [];
        $lost = [];

        foreach (self::editableGroups() as $group => $definition) {
            $sensitive = $definition['sensitive'] ?? [];

            foreach ($definition['abilities'] as $ability => $label) {
                $from = $fromResolved[$group][$ability] ?? 'deny';
                $to = $toResolved[$group][$ability] ?? 'deny';

                if ($from === $to) {
                    continue;
                }

                $entry = [
                    'group' => $group,
                    'groupLabel' => $definition['label'],
                    'ability' => $ability,
                    'label' => $label,
                    'sensitive' => in_array($ability, $sensitive, true),
                ];

                if ($to === 'allow') {
                    $gained[] = $entry;
                } else {
                    $lost[] = $entry;
                }
            }
        }

        return [
            'gained' => $gained,
            'lost' => $lost,
            'totalChanges' => count($gained) + count($lost),
        ];
    }

    /**
     * Find any allowed permissions in the given map that exceed the actor's own permissions.
     *
     * @param  array<string, array<string, string>>  $permissions
     * @return list<string>
     */
    public static function exceedsCeiling(array $permissions, ?User $actor = null): array
    {
        $actor ??= auth()->user();

        if (! $actor || self::isAdmin($actor)) {
            return [];
        }

        $violations = [];
        $editable = self::editableGroups();

        foreach ($permissions as $group => $abilities) {
            if (! isset($editable[$group]) || ! is_array($abilities)) {
                continue;
            }

            foreach ($abilities as $ability => $decision) {
                if ($decision !== 'allow' || ! isset($editable[$group]['abilities'][$ability])) {
                    continue;
                }

                if (! self::allows($group, $ability, user: $actor)) {
                    $violations[] = "{$editable[$group]['label']} → {$editable[$group]['abilities'][$ability]}";
                }
            }
        }

        return $violations;
    }

    /**
     * @param  array<string, array<string, string>>  $permissions
     */
    public static function assertWithinCeiling(array $permissions, ?User $actor = null, string $errorKey = 'permissions'): void
    {
        $violations = self::exceedsCeiling($permissions, $actor);

        if ($violations !== []) {
            $preview = implode(', ', array_slice($violations, 0, 3));
            $more = count($violations) > 3 ? ' (+'.(count($violations) - 3).' more)' : '';

            throw ValidationException::withMessages([
                $errorKey => "You cannot grant permissions you do not hold: {$preview}{$more}.",
            ]);
        }
    }

    /**
     * @return list<string>
     */
    public static function lockedAbilitiesFor(?User $actor = null): array
    {
        $actor ??= auth()->user();

        if (! $actor || self::isAdmin($actor)) {
            return [];
        }

        $locked = [];

        foreach (self::editableGroups() as $group => $definition) {
            foreach (array_keys($definition['abilities']) as $ability) {
                if (! self::allows($group, $ability, user: $actor)) {
                    $locked[] = "{$group}.{$ability}";
                }
            }
        }

        return $locked;
    }

    /**
     * @return array{
     *     modules: list<array{key: string, label: string, description: string, total: int}>,
     *     groups: list<array{
     *         key: string,
     *         label: string,
     *         module: string,
     *         description: string,
     *         abilities: list<array{key: string, label: string, kind: string, sensitive: bool}>,
     *     }>,
     * }
     */
    public static function studioCatalog(): array
    {
        $modulesConfig = config('permissions.modules', []);
        $editable = self::editableGroups();

        $moduleOrder = array_keys($modulesConfig);
        $groupsByModule = [];

        foreach ($editable as $groupKey => $definition) {
            $moduleKey = $definition['module'] ?? 'admin';
            $sensitive = $definition['sensitive'] ?? [];
            $abilities = [];

            foreach ($definition['abilities'] as $abilityKey => $label) {
                $abilities[] = [
                    'key' => $abilityKey,
                    'label' => $label,
                    'kind' => in_array($abilityKey, self::STUDIO_CRUD_ABILITIES, true) ? 'crud' : 'workflow',
                    'sensitive' => in_array($abilityKey, $sensitive, true),
                ];
            }

            $groupsByModule[$moduleKey][] = [
                'key' => $groupKey,
                'label' => $definition['label'],
                'module' => $moduleKey,
                'description' => $definition['description'] ?? '',
                'abilities' => $abilities,
            ];
        }

        $modules = [];
        $orderedGroups = [];

        foreach ($moduleOrder as $moduleKey) {
            $meta = $modulesConfig[$moduleKey];
            $moduleGroups = $groupsByModule[$moduleKey] ?? [];

            usort($moduleGroups, fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

            $total = 0;

            foreach ($moduleGroups as $group) {
                $total += count($group['abilities']);
                $orderedGroups[] = $group;
            }

            if ($total > 0) {
                $modules[] = [
                    'key' => $moduleKey,
                    'label' => $meta['label'],
                    'description' => $meta['description'] ?? '',
                    'total' => $total,
                ];
            }
        }

        return [
            'modules' => $modules,
            'groups' => $orderedGroups,
        ];
    }

    public static function dashboardWidgets(?User $user = null): array
    {
        $user ??= auth()->user();

        if (! $user) {
            return [];
        }

        $widgets = config('permissions.dashboard_widgets');
        $isAdmin = self::isAdmin($user);
        $legacyRole = $isAdmin ? null : self::legacyRole($user)?->value;
        $allowedGroups = [];

        if (self::allows('dashboard', 'admin', $isAdmin ? true : null, $user)) {
            $allowedGroups[] = 'admin';
        }

        if (! $isAdmin) {
            foreach (array_keys($widgets) as $roleKey) {
                if ($roleKey === 'admin') {
                    continue;
                }

                if (self::allows('dashboard', $roleKey, $legacyRole === $roleKey, $user)) {
                    $allowedGroups[] = $roleKey;
                }
            }
        }

        return collect($widgets)
            ->only($allowedGroups)
            ->flatten()
            ->unique()
            ->values()
            ->all();
    }

    public static function gate(User $user, string $ability, array $arguments): ?bool
    {
        $subject = $arguments[0] ?? null;
        if (($subject instanceof JobOrder || $subject === JobOrder::class)
        && in_array($ability, ['recordPayment', 'pay', 'invoice'], true)) {
            return false;
        }
        $model = $subject instanceof Model ? $subject::class : $subject;
        $group = is_string($model) ? config('permissions.models')[$model] ?? null : null;
        if ($group === 'proformas' && ! in_array(self::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations, UserRole::Sales], true)) {
            return false;
        }

        if (in_array($group, ['sales-orders', 'cost-estimates'], true)
        && ! in_array(self::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Sales, UserRole::Operations], true)) {
            return false;
        }

        if (in_array($group, ['payments', 'journal-entries', 'invoices'], true)
        && ! in_array(self::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Sales], true)) {
            return false;
        }

        if ($group === 'job-orders' && in_array($ability, ['editCostWorksheet', 'reviewProductionCost'], true)
            && ! in_array(self::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations], true)) {
            return false;
        }

        if ($group === 'job-orders' && isset($arguments[1]) && in_array($ability, ['editCostWorksheet', 'reviewProductionCost', 'recordPayment', 'manageMaterials', 'returnMaterials'], true)) {
            return null;
        }

        if (! $group || (! isset(self::CRUD[$ability]) && ! isset(config("permissions.groups.{$group}.abilities")[$ability]))) {
            return null;
        }

        $decision = self::configured($user, $group, $ability);

        if ($decision === false) {
            return false;
        }

        if ($decision === null) {
            return null;
        }

        $policy = Gate::getPolicyFor($model);

        return (! $policy || ! method_exists($policy, $ability)) ? true : null;
    }

    public static function actionAllowed(Action $action): bool
    {
        $component = $action->getLivewire();

        if (! ($component instanceof ResourcePage || $component instanceof RelationManager || $component instanceof Page)) {
            return true;
        }

        $group = match (true) {
            $component instanceof ResourcePage => $component::getResource()::getSlug(),
            $component instanceof RelationManager => $component->getPageClass()::getResource()::getSlug(),
            $component instanceof Page => $component::getSlug(),
        };

        if ($group === 'settings' && $action->getTable() !== null) {
            $group = 'user-roles';
        }

        if (! $group || ! config("permissions.groups.{$group}")) {
            return false;
        }

        if ($group === 'users' && $action->getName() === 'save_as_blueprint') {
            return self::isAdmin() || self::allows('user-roles', 'create', false);
        }

        if ($group === 'users' && $action->getName() === 'blueprints') {
            return self::isAdmin() || self::allows('user-roles', 'viewAny', false);
        }

        if ($group === 'user-roles' && $action->getName() === 'manage_users') {
            return self::isAdmin() || self::allows('users', 'viewAny', false);
        }

        $ability = match (true) {
            $action instanceof CreateAction => 'create',
            $action instanceof EditAction => 'update',
            $action instanceof ViewAction => 'view',
            $action instanceof DeleteAction => 'delete',
            $action instanceof DeleteBulkAction => 'deleteAny',
            $action instanceof RestoreAction => 'restore',
            $action instanceof RestoreBulkAction => 'restoreAny',
            $action instanceof ForceDeleteAction => 'forceDelete',
            $action instanceof ForceDeleteBulkAction => 'forceDeleteAny',
            $action instanceof ReplicateAction => 'replicate',
            $action instanceof ExportBulkAction => 'exportBulk',
            ($group === 'user-roles' && $action->getName() === 'clone') => 'create',
            ($group === 'users' && in_array($action->getName(), ['permissions', 'apply_preset', 'reset_overrides', 'toggle_active'], true)) => 'update',
            ($action->getName() === 'edit' && ! isset(config("permissions.groups.{$group}.abilities")['edit']))
                || ($component instanceof EditRecord && $action->getName() === 'save' && ! isset(config("permissions.groups.{$group}.abilities")['save'])) => 'update',
            $component instanceof CreateRecord && in_array($action->getName(), ['createAnother', 'createAndCustomize'], true) => 'create',
            default => $action->getName(),
        };

        if (! $ability) {
            return false;
        }

        $ability = preg_replace('/^(download|instant|save_download)_(pdf|svg|dxf)$/', '$1_formats', $ability);

        if ($component instanceof RelationManager) {
            $relation = Str::camel(class_basename($component));
            $ability = Str::beforeLast($relation, 'RelationManager').'_'.$ability;
        }

        $registered = isset(config("permissions.groups.{$group}.abilities")[$ability]);

        if ($parent = $action->getParentAction()) {
            if (! self::actionAllowed($parent)) {
                return false;
            }

            if (! $registered) {
                return true;
            }
        }

        if (! $registered) {
            $field = $action->getSchemaComponent();

            if (in_array($ability, ['cancel', 'back'], true) || $field instanceof Repeater || $field instanceof Builder) {
                return true;
            }
        }

        return self::allows($group, $ability);
    }
}
