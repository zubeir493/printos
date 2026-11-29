<?php

namespace App\Support;

use App\Models\User;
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
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class Permissions
{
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

    public static function allows(string $group, string $ability, ?bool $legacy = null, ?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user) {
            return false;
        }

        if ($user->role === UserRole::Admin) {
            return $legacy ?? true;
        }

        if (in_array($group, ['users', 'settings'], true)) {
            return $group === 'settings' && ($legacy ?? false);
        }

        return self::configured($user, $group, $ability)
            ?? $legacy
            ?? self::legacyAccess($user, $group, $ability);
    }

    public static function configured(User $user, string $group, string $ability): ?bool
    {
        if ($user->role === UserRole::Admin || in_array($group, ['users', 'settings'], true)) {
            return null;
        }

        $role = $user->loadMissing('userRole')->userRole;
        $state = $user->permission_overrides[$group][$ability] ?? $role?->permissions[$group][$ability] ?? null;

        return match ($state) {
            'allow' => true,
            'deny' => false,
            default => $role && ! $role->base_role ? false : null,
        };
    }

    public static function legacyRole(?User $user = null): ?UserRole
    {
        $user ??= auth()->user();

        return $user?->loadMissing('userRole')->userRole?->base_role ?? $user?->role;
    }

    public static function legacyAccess(User $user, string $group, string $ability = ''): bool
    {
        $role = self::legacyRole($user);
        $definition = config("permissions.groups.{$group}", []);
        $roles = $definition['default_roles'][$ability] ?? $definition['roles'] ?? [];

        return $role === UserRole::Admin || in_array($role?->value, $roles, true);
    }

    public static function dashboardWidgets(): array
    {
        $widgets = config('permissions.dashboard_widgets');
        if (auth()->user()?->role === UserRole::Admin) {
            return $widgets['admin'];
        }

        return collect($widgets)
            ->except('admin')
            ->filter(fn (array $group, string $role): bool => self::allows('dashboard', $role, self::legacyRole()?->value === $role))
            ->flatten()
            ->unique()
            ->all();
    }

    public static function gate(User $user, string $ability, array $arguments): ?bool
    {
        $subject = $arguments[0] ?? null;
        $model = $subject instanceof Model ? $subject::class : $subject;
        $group = is_string($model) ? config('permissions.models')[$model] ?? null : null;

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

        $group = match (true) {
            $component instanceof ResourcePage => $component::getResource()::getSlug(),
            $component instanceof RelationManager => $component->getPageClass()::getResource()::getSlug(),
            $component instanceof Page => $component::getSlug(),
            default => null,
        };

        if (! $group || ! config("permissions.groups.{$group}")) {
            return true;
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
            ($group === 'job-orders' && $action->getName() === 'edit') || ($component instanceof EditRecord && $action->getName() === 'save') => 'update',
            $component instanceof CreateRecord && $action->getName() === 'createAnother' => 'create',
            default => $action->getName(),
        };

        if (! $ability) {
            return true;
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

            if ($ability === 'cancel' || $field instanceof Repeater || $field instanceof Builder) {
                return true;
            }
        }

        return self::allows($group, $ability);
    }
}
