<?php

namespace App\Filament\Resources\UserRoles\Pages;

use App\Filament\Resources\UserRoles\UserRoleResource;
use App\Models\UserRole;
use App\Services\Auth\BlueprintService;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditUserRole extends EditRecord
{
    protected static string $resource = UserRoleResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected function getHeaderActions(): array
    {
        return [
            UserRoleResource::cloneBlueprintAction()
                ->record($this->getRecord()),
            DeleteAction::make()
                ->authorize(fn (): bool => UserRoleResource::canDelete($this->getRecord()))
                ->action(function (): void {
                    app(BlueprintService::class)->deleteBlueprint($this->getRecord());
                    $this->redirect(UserRoleResource::settingsUrl(), navigate: true);
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data['permissions'] = Permissions::cleanForRole($data['permissions'] ?? [], $this->getRecord());
        $resolved = Permissions::resolveRolePermissions($this->getRecord(), $data['permissions']);
        Permissions::assertWithinCeiling($resolved, auth()->user(), 'data.permissions');

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $role = UserRole::query()->lockForUpdate()->findOrFail($record->getKey());
        $operationalType = $role->operationalType();
        $role->update($data);

        if ($role->operationalType() !== $operationalType) {
            $role->users()->update(['role' => $role->operationalType()->value]);
            Permissions::forgetRoleCache($role);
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
