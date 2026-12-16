<?php

namespace App\Filament\Resources\UserRoles\Pages;

use App\Filament\Resources\Pages\CreateRecord;
use App\Filament\Resources\UserRoles\UserRoleResource;
use App\Models\UserRole;
use App\Support\Permissions;
use App\UserRole as RoleType;
use Filament\Actions\Action;

class CreateUserRole extends CreateRecord
{
    protected static string $resource = UserRoleResource::class;

    public function mount(): void
    {
        parent::mount();

        $templateId = request()->query('copy');

        if (! is_scalar($templateId) || blank($templateId)) {
            return;
        }

        $template = UserRole::find($templateId);

        if (! $template) {
            return;
        }

        $resolved = $template->isAdministrator()
            ? collect(Permissions::editableGroups())
                ->mapWithKeys(fn (array $group, string $key): array => [
                    $key => array_fill_keys(array_keys($group['abilities']), 'allow'),
                ])
                ->all()
            : Permissions::resolveRolePermissions($template);

        $this->form->fill([
            'template_role_id' => $template->id,
            'operational_role' => ($template->isAdministrator() ? RoleType::Staff : $template->operationalType())->value,
            'description' => $template->description,
            'permissions' => Permissions::cleanForRole($resolved),
        ]);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['permissions'] = Permissions::cleanForRole($data['permissions'] ?? []);
        Permissions::assertWithinCeiling($data['permissions'], auth()->user(), 'data.permissions');

        if (is_scalar($templateId = $this->data['template_role_id'] ?? null) && filled($templateId)) {
            $data['source_role_id'] = (int) $templateId;
        }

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
