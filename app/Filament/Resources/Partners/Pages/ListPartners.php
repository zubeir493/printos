<?php

namespace App\Filament\Resources\Partners\Pages;

use App\Filament\Exports\PartnerExporter;
use App\Filament\Imports\PartnerImporter;
use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Resources\Partners\PartnerResource;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;

class ListPartners extends ListRecords
{
    protected static string $resource = PartnerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->visible(fn () => PartnerResource::canCreate()),
            ActionGroup::make([
                ImportAction::make()
                    ->importer(PartnerImporter::class),
                ExportAction::make()
                    ->exporter(PartnerExporter::class),
            ]),
        ];
    }
}
