<?php

namespace App\Filament\Resources\Proformas\Pages;

use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\Proformas\ProformaResource;
use Filament\Actions\CreateAction;

class ListProformas extends ListRecords
{
    protected static string $resource = ProformaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
