<?php

namespace App\Filament\Resources\CostEstimates;

use App\Filament\Resources\CostEstimates\Pages\CreateCostEstimate;
use App\Filament\Resources\CostEstimates\Pages\EditCostEstimate;
use App\Filament\Resources\CostEstimates\Pages\ListCostEstimates;
use App\Filament\Resources\CostEstimates\Pages\ViewCostEstimate;
use App\Filament\Resources\CostEstimates\RelationManagers\CostEstimateLinesRelationManager;
use App\Filament\Resources\CostEstimates\Schemas\CostEstimateForm;
use App\Filament\Resources\CostEstimates\Tables\CostEstimatesTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\CostEstimate;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class CostEstimateResource extends PermissionResource
{
    protected static ?string $navigationLabel = 'Estimator';

    protected static ?string $model = CostEstimate::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-calculator';

    protected static ?int $navigationSort = 10;

    protected static function allowsViewAny(): bool
    {
        return static::permits('viewAny', PanelAccess::canSeeMoneyValues());
    }

    protected static function allowsEdit($record): bool
    {
        return static::permits('update', PanelAccess::canSeeMoneyValues()) && ($record?->isEditable() ?? true);
    }

    protected static function allowsCreate(): bool
    {
        return static::permits('create', PanelAccess::canSeeMoneyValues());
    }

    protected static function allowsView($record): bool
    {
        return static::permits('view', PanelAccess::canSeeMoneyValues());
    }

    public static function form(Schema $schema): Schema
    {
        return CostEstimateForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CostEstimatesTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['partner']);
    }

    public static function getRelations(): array
    {
        return [
            CostEstimateLinesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCostEstimates::route('/'),
            'create' => CreateCostEstimate::route('/create'),
            'view' => ViewCostEstimate::route('/{record}'),
            'edit' => EditCostEstimate::route('/{record}/edit'),
        ];
    }
}
