<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Filament\Support\PermissionFields;
use App\UserRole;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Gate;

class EditUserPermissions extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected static ?string $title = 'Edit user permissions';

    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        Gate::authorize('manageUserRoles');
        abort_if($this->getRecord()->role === UserRole::Admin, 403);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([PermissionFields::editor('permission_overrides', 'Inherit from role')]);
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return ['permission_overrides' => PermissionFields::clean($data['permission_overrides'] ?? [])];
    }

    protected function getCancelFormAction(): Action
    {
        return parent::getCancelFormAction()->url($this->getRedirectUrl());
    }

    protected function getRedirectUrl(): string
    {
        return UserResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
