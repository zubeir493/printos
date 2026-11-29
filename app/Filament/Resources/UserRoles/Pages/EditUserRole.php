<?php

namespace App\Filament\Resources\UserRoles\Pages;

use App\Filament\Resources\UserRoles\UserRoleResource;
use App\Filament\Support\PermissionFields;
use App\Models\UserRole;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditUserRole extends EditRecord
{
    protected static string $resource = UserRoleResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['permissions'] = PermissionFields::clean($data['permissions'] ?? []);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $role = UserRole::query()->lockForUpdate()->findOrFail($record->getKey());
        $operationalType = $role->operationalType();
        $role->update($data);

        if ($role->operationalType() !== $operationalType) {
            $role->users()->update(['role' => $role->operationalType()->value]);
        }

        return $role;
    }

    protected function getCancelFormAction(): Action
    {
        return parent::getCancelFormAction()->url(UserRoleResource::settingsUrl());
    }

    protected function getRedirectUrl(): string
    {
        return UserRoleResource::settingsUrl();
    }
}
