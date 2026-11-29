<?php

namespace App\Filament\Resources\Shifts\Pages;

use App\Filament\Resources\Pages\ManageRecords;
use App\Filament\Resources\Shifts\ShiftResource;
use Filament\Actions\CreateAction;

class ManageShifts extends ManageRecords
{
    protected static string $resource = ShiftResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Create shift')->modalHeading('Create a shift')->modalSubmitActionLabel('Create shift')->modalWidth('3xl')->stickyModalHeader()->stickyModalFooter(),
        ];
    }
}
