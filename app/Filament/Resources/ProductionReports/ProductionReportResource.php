<?php

namespace App\Filament\Resources\ProductionReports;

use App\Filament\Resources\ProductionReports\Pages\EditProductionReport;
use App\Filament\Resources\ProductionReports\Pages\ListProductionReports;
use App\Filament\Resources\ProductionReports\Pages\ViewProductionReport;
use App\Filament\Resources\ProductionReports\Schemas\ProductionReportForm;
use App\Filament\Resources\ProductionReports\Tables\ProductionReportsTable;
use App\Filament\Support\PermissionResource;
use App\Models\ProductionReport;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProductionReportResource extends PermissionResource
{
    protected static ?string $model = ProductionReport::class;

    protected static ?string $navigationLabel = 'Weekly Reports';

    protected static ?string $navigationParentItem = 'Production Plans';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentMagnifyingGlass;

    protected static ?int $navigationSort = 170;

    public static function form(Schema $schema): Schema
    {
        return ProductionReportForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ProductionReportsTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with([
            'productionPlan',
            'machines.productionPlanMachine.machine',
            'machines.items.productionPlanItem.jobOrder',
            'machines.items.productionPlanItem.jobOrderComponent',
        ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    protected static function allowsCreate(): bool
    {
        return false;
    }

    protected static function allowsEdit($record): bool
    {
        return $record?->status === 'draft';
    }

    protected static function allowsDelete($record): bool
    {
        return $record?->status === 'draft';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductionReports::route('/'),
            'view' => ViewProductionReport::route('/{record}'),
            'edit' => EditProductionReport::route('/{record}/edit'),
        ];
    }
}
