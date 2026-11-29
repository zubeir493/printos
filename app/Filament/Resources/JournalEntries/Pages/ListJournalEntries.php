<?php

namespace App\Filament\Resources\JournalEntries\Pages;

use App\Filament\Exports\JournalEntryExporter;
use App\Filament\Imports\JournalEntryImporter;
use App\Filament\Resources\JournalEntries\JournalEntryResource;
use App\Filament\Resources\Pages\ListRecords;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;

class ListJournalEntries extends ListRecords
{
    protected static string $resource = JournalEntryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            ActionGroup::make([
                ImportAction::make()
                    ->importer(JournalEntryImporter::class),
                ExportAction::make()
                    ->exporter(JournalEntryExporter::class),
            ]),
        ];
    }
}
