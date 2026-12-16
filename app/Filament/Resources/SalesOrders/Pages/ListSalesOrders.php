<?php

namespace App\Filament\Resources\SalesOrders\Pages;

use App\Filament\Exports\SalesOrderExporter;
use App\Filament\Imports\SalesOrderImporter;
use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;

class ListSalesOrders extends ListRecords
{
    protected static string $resource = SalesOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->visible(fn () => SalesOrderResource::canCreate()),
            ActionGroup::make([
                ImportAction::make()
                    ->importer(SalesOrderImporter::class),
                ExportAction::make()
                    ->exporter(SalesOrderExporter::class),
            ]),
        ];
    }
}
