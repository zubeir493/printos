<?php

namespace App\Filament\Resources\StockMovements;

// Create and edit are intentionally disabled for stock movements.
use App\Filament\Resources\StockMovements\Pages\ListStockMovements;
use App\Filament\Resources\StockMovements\Pages\ViewStockMovement;
use App\Filament\Resources\StockMovements\Schemas\StockMovementForm;
use App\Filament\Resources\StockMovements\Schemas\StockMovementInfolist;
use App\Filament\Resources\StockMovements\Tables\StockMovementsTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\StockMovement;
use App\Support\WarehouseAccess;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class StockMovementResource extends PermissionResource
{
    protected static ?string $model = StockMovement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $navigationLabel = 'Movements';

    public static function form(Schema $schema): Schema
    {
        return StockMovementForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return StockMovementInfolist::configure($schema);
    }

    protected static function allowsViewAny(): bool
    {
        return static::permits('viewAny', PanelAccess::canAccessWarehouseSection() || PanelAccess::canAccessFinanceSection());
    }

    protected static function allowsCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return StockMovementsTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return WarehouseAccess::scope(parent::getEloquentQuery(), 'stock_movements.warehouse_id')
            ->with(['inventoryItem', 'warehouse']);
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
            'index' => ListStockMovements::route('/'),
            'view' => ViewStockMovement::route('/{record}'),
        ];
    }
}
