<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Pages\CreateRecord;
use App\Filament\Resources\Users\UserResource;
use App\Support\Permissions;
use App\UserRole;
use Filament\Actions\Action;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    public bool $customizeAfterCreate = false;

    public function createAndCustomize(): void
    {
        $this->customizeAfterCreate = true;
        $this->create();
    }

    protected function getFormActions(): array
    {
        return [
            $this->getCreateFormAction(),
            Action::make('createAndCustomize')
                ->label('Create & customize permissions')
                ->color('gray')
                ->visible(fn (): bool => UserResource::canManageBlueprints() || Permissions::allows('users', 'update', false))
                ->action('createAndCustomize'),
            $this->getCancelFormAction(),
        ];
    }

    protected function afterCreate(): void
    {
        $warehouseIds = $this->data['warehouse_ids'] ?? [];
        $this->record->warehouses()->sync($this->record->hasOperationalRole(UserRole::Warehouse) ? $warehouseIds : []);
    }

    protected function getRedirectUrl(): string
    {
        if ($this->customizeAfterCreate && ! Permissions::isAdmin($this->record)) {
            return UserResource::getUrl('permissions', ['record' => $this->record]);
        }

        return parent::getRedirectUrl();
    }
}
