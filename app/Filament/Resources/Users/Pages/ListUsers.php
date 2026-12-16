<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\UserRoles\UserRoleResource;
use App\Filament\Resources\Users\UserResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('blueprints')
                ->label('Role blueprints')
                ->icon(Heroicon::OutlinedShieldCheck)
                ->color('gray')
                ->visible(fn (): bool => Gate::allows('manageUserRoles'))
                ->url(UserRoleResource::settingsUrl()),
            CreateAction::make(),
        ];
    }
}
