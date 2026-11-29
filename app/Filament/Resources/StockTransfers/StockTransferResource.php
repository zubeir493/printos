<?php

namespace App\Filament\Resources\StockTransfers;

use App\Filament\Resources\StockTransfers\Pages\CreateStockTransfer;
use App\Filament\Resources\StockTransfers\Pages\EditStockTransfer;
use App\Filament\Resources\StockTransfers\Pages\ListStockTransfers;
use App\Filament\Resources\StockTransfers\Schemas\StockTransferForm;
use App\Filament\Resources\StockTransfers\Tables\StockTransfersTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\StockTransfer;
use App\Support\WarehouseAccess;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class StockTransferResource extends PermissionResource
{
    protected static ?string $model = StockTransfer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 100;

    public static function getNavigationBadge(): ?string
    {
        $count = static::getEloquentQuery()->whereNotIn('status', ['completed', 'cancelled'])->count();

        return $count > 0 ? (string) $count : null;
    }

    protected static function allowsEdit($record): bool
    {
        return static::permits('update', PanelAccess::canAccessWarehouseSection())
            && $record->status === 'draft'
            && WarehouseAccess::allows($record->from_warehouse_id)
            && WarehouseAccess::allows($record->to_warehouse_id);
    }

    protected static function allowsDelete($record): bool
    {
        return static::permits('delete', PanelAccess::canAccessWarehouseSection())
            && $record->status === 'draft'
            && WarehouseAccess::allows($record->from_warehouse_id)
            && WarehouseAccess::allows($record->to_warehouse_id);
    }

    protected static function allowsDeleteAny(): bool
    {
        return static::permits('deleteAny', PanelAccess::canAccessWarehouseSection());
    }

    public static function form(Schema $schema): Schema
    {
        return StockTransferForm::configure($schema);
    }

    protected static function allowsViewAny(): bool
    {
        return static::permits('viewAny', PanelAccess::canAccessWarehouseSection());
    }

    public static function table(Table $table): Table
    {
        return StockTransfersTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return WarehouseAccess::scope(parent::getEloquentQuery(), 'stock_transfers.from_warehouse_id', 'stock_transfers.to_warehouse_id')
            ->with(['fromWarehouse', 'toWarehouse', 'items.inventoryItem'])
            ->withCount('items');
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
            'index' => ListStockTransfers::route('/'),
            'create' => CreateStockTransfer::route('/create'),
            'edit' => EditStockTransfer::route('/{record}/edit'),
        ];
    }
}
