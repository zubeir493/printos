<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Pages\CreateRecord;
use App\Filament\Resources\Users\UserResource;
use App\UserRole;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected function afterCreate(): void
    {
        $warehouseIds = $this->data['warehouse_ids'] ?? [];
        $this->record->warehouses()->sync($this->record->hasOperationalRole(UserRole::Warehouse) ? $warehouseIds : []);
    }
}
