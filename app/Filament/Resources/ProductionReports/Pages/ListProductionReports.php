<?php

namespace App\Filament\Resources\ProductionReports\Pages;

use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\ProductionReports\ProductionReportResource;

class ListProductionReports extends ListRecords
{
    protected static string $resource = ProductionReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            //
        ];
    }
}
