<?php

namespace App\Filament\Resources\Warehouses;

use App\Filament\Resources\Warehouses\Pages\CreateWarehouse;
use App\Filament\Resources\Warehouses\Pages\EditWarehouse;
use App\Filament\Resources\Warehouses\Pages\ListWarehouses;
use App\Filament\Resources\Warehouses\Pages\ViewWarehouse;
use App\Filament\Resources\Warehouses\RelationManagers\StockMovementsRelationManager;
use App\Filament\Resources\Warehouses\Schemas\WarehouseForm;
use App\Filament\Resources\Warehouses\Tables\WarehousesTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\Warehouse;
use App\Support\WarehouseAccess;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class WarehouseResource extends PermissionResource
{
    protected static ?string $model = Warehouse::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHomeModern;

    protected static ?int $navigationSort = 60;

    public static function form(Schema $schema): Schema
    {
        return WarehouseForm::configure($schema);
    }

    public static function getEloquentQuery(): Builder
    {
        return WarehouseAccess::scope(parent::getEloquentQuery(), 'warehouses.id');
    }

    protected static function allowsCreate(): bool
    {
        return static::permits('create', PanelAccess::legacyRoleIs('admin', 'operations'));
    }

    protected static function allowsEdit(Model $record): bool
    {
        return static::permits('update', PanelAccess::legacyRoleIs('admin', 'operations'));
    }

    protected static function allowsDelete(Model $record): bool
    {
        return static::permits('delete', PanelAccess::legacyRoleIs('admin', 'operations'));
    }

    protected static function allowsDeleteAny(): bool
    {
        return static::permits('deleteAny', PanelAccess::legacyRoleIs('admin', 'operations'));
    }

    public static function table(Table $table): Table
    {
        return WarehousesTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getRelations(): array
    {
        return [
            StockMovementsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWarehouses::route('/'),
            'create' => CreateWarehouse::route('/create'),
            'view' => ViewWarehouse::route('/{record}'),
            'edit' => EditWarehouse::route('/{record}/edit'),
        ];
    }
}
