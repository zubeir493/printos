<?php

namespace App\Filament\Resources\ExpenseTrackingItems\Pages;

use App\Filament\Resources\ExpenseTrackingItems\ExpenseTrackingItemResource;
use App\Filament\Resources\Pages\ManageRecords;
use Filament\Actions\CreateAction;

class ManageExpenseTrackingItems extends ManageRecords
{
    protected static string $resource = ExpenseTrackingItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
