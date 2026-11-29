<?php

namespace App\Filament\Resources\UserRoles\Pages;

use App\Filament\Resources\Pages\CreateRecord;
use App\Filament\Resources\UserRoles\UserRoleResource;
use App\Filament\Support\PermissionFields;
use Filament\Actions\Action;

class CreateUserRole extends CreateRecord
{
    protected static string $resource = UserRoleResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['permissions'] = PermissionFields::clean($data['permissions'] ?? []);

        return $data;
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
