<?php

namespace App\Filament\Resources\UserRoles\Pages;

use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\UserRoles\UserRoleResource;

class ListUserRoles extends ListRecords
{
    protected static string $resource = UserRoleResource::class;

    public function mount(): void
    {
        parent::mount();

        $this->redirect(UserRoleResource::settingsUrl(), navigate: true);
    }
}
