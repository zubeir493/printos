<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Exports\JobOrderExporter;
use App\Filament\Imports\JobOrderImporter;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\Pages\ListRecords;
use App\Filament\Support\PanelAccess;
use App\Filament\Widgets\JobOrdersStatsWidget;
use App\Support\Permissions;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;
use Illuminate\Database\Eloquent\Builder;

class ListJobOrders extends ListRecords
{
    protected static string $resource = JobOrderResource::class;

    protected function getTableQuery(): Builder
    {
        return JobOrderResource::getEloquentQuery(activeProductionOnly: false);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->visible(fn () => JobOrderResource::canCreate()),
            ActionGroup::make([
                ImportAction::make()
                    ->importer(JobOrderImporter::class)->visible(fn (): bool => Permissions::allows('job-orders', 'import', PanelAccess::legacyRoleIs('admin', 'operations'))),
                ExportAction::make()
                    ->exporter(JobOrderExporter::class)->visible(fn (): bool => Permissions::allows('job-orders', 'export', PanelAccess::canSeeMoneyValues())),
            ]),
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            JobOrdersStatsWidget::class,
        ];
    }
}
