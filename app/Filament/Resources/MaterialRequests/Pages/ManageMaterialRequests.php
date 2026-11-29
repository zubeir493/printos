<?php

namespace App\Filament\Resources\MaterialRequests\Pages;

use App\Filament\Resources\MaterialRequests\MaterialRequestResource;
use App\Filament\Resources\Pages\ManageRecords;
use Filament\Actions\CreateAction;

class ManageMaterialRequests extends ManageRecords
{
    protected static string $resource = MaterialRequestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
