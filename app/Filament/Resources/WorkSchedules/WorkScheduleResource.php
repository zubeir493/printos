<?php

namespace App\Filament\Resources\WorkSchedules;

use App\Filament\Resources\WorkSchedules\Pages\ManageWorkSchedules;
use App\Filament\Support\PermissionResource;
use App\Models\WorkSchedule;

class WorkScheduleResource extends PermissionResource
{
    protected static ?string $model = WorkSchedule::class;

    protected static bool $shouldRegisterNavigation = false;

    public static function getPages(): array
    {
        return ['index' => ManageWorkSchedules::route('/')];
    }
}
