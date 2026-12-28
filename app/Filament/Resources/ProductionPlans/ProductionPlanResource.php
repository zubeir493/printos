<?php

namespace App\Filament\Resources\ProductionPlans;

use App\Filament\Resources\ProductionPlans\Pages\CreateProductionPlan;
use App\Filament\Resources\ProductionPlans\Pages\EditProductionPlan;
use App\Filament\Resources\ProductionPlans\Pages\ListProductionPlans;
use App\Filament\Resources\ProductionPlans\Pages\ViewProductionPlan;
use App\Filament\Resources\ProductionPlans\Schemas\ProductionPlanForm;
use App\Filament\Resources\ProductionPlans\Tables\ProductionPlansTable;
use App\Filament\Support\PermissionResource;
use App\Models\ProductionPlan;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class ProductionPlanResource extends PermissionResource
{
    protected static ?string $navigationLabel = 'Production Plan';

    protected static ?string $model = ProductionPlan::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static ?int $navigationSort = 160;

    public static function form(Schema $schema): Schema
    {
        return ProductionPlanForm::configure($schema);
    }

    protected static function allowsEdit($record): bool
    {
        return $record?->status === 'draft';
    }

    protected static function allowsDelete($record): bool
    {
        return $record?->status === 'draft';
    }

    public static function table(Table $table): Table
    {
        return ProductionPlansTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['machines.machine', 'machines.items', 'items'])
            ->withExists('reports');
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductionPlans::route('/'),
            'create' => CreateProductionPlan::route('/create'),
            'view' => ViewProductionPlan::route('/{record}'),
            'edit' => EditProductionPlan::route('/{record}/edit'),
        ];
    }
}
