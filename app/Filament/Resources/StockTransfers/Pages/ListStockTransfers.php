<?php

namespace App\Filament\Resources\StockTransfers\Pages;

use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\StockTransfers\StockTransferResource;
use Filament\Actions\CreateAction;

class ListStockTransfers extends ListRecords
{
    protected static string $resource = StockTransferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
