<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\UserRole as UserRoleRecord;
use App\UserRole;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected ?bool $hasDatabaseTransactions = true;

    protected function getHeaderActions(): array
    {
        return [
            UserResource::editPermissionsAction(),
            DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['user_role_id'] ??= UserRoleRecord::query()->where('base_role', $this->record->role?->value ?? UserRole::Staff->value)->value('id');
        $data['warehouse_ids'] = $this->record->warehouses()->pluck('warehouses.id')->all();

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if ($this->record->is(Auth::user())) {
            unset($data['user_role_id'], $data['is_active']);
        }

        if (isset($data['user_role_id'])
            && (string) $data['user_role_id'] !== (string) $this->record->user_role_id
            && ($this->data['override_transition'] ?? 'clear') === 'clear') {
            $data['permission_overrides'] = null;
        }

        return $data;
    }

    protected function afterSave(): void
    {
        $warehouseIds = $this->data['warehouse_ids'] ?? [];
        $this->record->unsetRelation('userRole');
        $this->record->warehouses()->sync($this->record->hasOperationalRole(UserRole::Warehouse) ? $warehouseIds : []);
    }
}
