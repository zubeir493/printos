<?php

namespace App\Filament\Resources\ProductionPlans\Pages;

use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\ProductionPlans\ProductionPlanResource;
use Filament\Actions\CreateAction;

class ListProductionPlans extends ListRecords
{
    protected static string $resource = ProductionPlanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
