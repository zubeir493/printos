<?php

namespace App\Filament\Infolists\Components;

use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Support\Permissions;
use App\UserRole;
use Filament\Infolists\Components\Entry;

class PermissionSummaryEntry extends Entry
{
    protected string $view = 'filament.infolists.components.permission-summary';

    /**
     * @return array<string, mixed>
     */
    public function getSummaryPayload(): array
    {
        $record = $this->getRecord();

        if (! $record instanceof User) {
            return [
                'isAdmin' => false,
                'roleName' => 'Unassigned',
                'scopeSummary' => '',
                'catalog' => Permissions::studioCatalog(),
                'baseline' => [],
                'overrides' => [],
                'effective' => [],
            ];
        }

        $record->loadMissing('userRole');
        $role = $record->userRole;
        $isAdmin = Permissions::isAdmin($record);
        $roleName = $role?->name ?? ($isAdmin ? 'Administrator' : ($record->role?->name ?? 'Unassigned'));
        $scopeSummary = $role
            ? $role->operationalScopeSummary()
            : (new UserRoleRecord(['operational_role' => $record->role === UserRole::Admin ? null : $record->role]))->operationalScopeSummary();

        if ($isAdmin) {
            $scopeSummary = (new UserRoleRecord)->forceFill(['base_role' => UserRole::Admin])->operationalScopeSummary();
        }

        $baseline = $role
            ? Permissions::resolveRolePermissions($role)
            : Permissions::resolveDefaultsForBaseRole($record->role);

        return [
            'isAdmin' => $isAdmin,
            'roleName' => $roleName,
            'scopeSummary' => $scopeSummary,
            'catalog' => Permissions::studioCatalog(),
            'baseline' => $baseline,
            'overrides' => $record->permission_overrides ?? [],
            'effective' => Permissions::resolveUserPermissions($record),
        ];
    }
}
