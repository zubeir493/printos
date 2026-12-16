<?php

namespace App\Filament\Support;

use App\Filament\Forms\Components\PermissionStudioField;
use App\Filament\Infolists\Components\PermissionSummaryEntry;
use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Support\Permissions;

class PermissionFields
{
    /** @return array<string, array{label: string, module: string, description?: string, roles: list<string>, abilities: array<string, string>}> */
    public static function groups(): array
    {
        return Permissions::editableGroups();
    }

    public static function editor(string $statePath = 'permissions', ?string $inheritLabel = null): PermissionStudioField
    {
        return PermissionStudioField::make($statePath)
            ->hiddenLabel()
            ->columnSpanFull()
            ->mode($inheritLabel !== null ? 'user' : 'role');
    }

    public static function clean(?array $state, ?UserRoleRecord $record = null): array
    {
        return Permissions::cleanForRole($state, $record);
    }

    /** @return array<int, PermissionSummaryEntry> */
    public static function summary(User $user): array
    {
        return [
            PermissionSummaryEntry::make('effective_permissions')
                ->hiddenLabel()
                ->columnSpanFull(),
        ];
    }
}
