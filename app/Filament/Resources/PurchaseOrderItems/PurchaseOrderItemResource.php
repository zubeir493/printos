<?php

namespace App\Filament\Resources\PurchaseOrderItems;

use App\Filament\Resources\PurchaseOrderItems\Pages\EditPurchaseOrderItem;
use App\Filament\Resources\PurchaseOrderItems\Pages\ListPurchaseOrderItems;
use App\Filament\Resources\PurchaseOrderItems\Pages\ViewPurchaseOrderItem;
use App\Filament\Resources\PurchaseOrderItems\Schemas\PurchaseOrderItemForm;
use App\Filament\Resources\PurchaseOrderItems\Tables\PurchaseOrderItemsTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\PurchaseOrderItem;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PurchaseOrderItemResource extends PermissionResource
{
    protected static ?string $model = PurchaseOrderItem::class;

    protected static ?string $navigationLabel = 'Items';

    protected static ?int $navigationSort = 190;

    protected static ?string $navigationParentItem = 'Purchase Orders';

    protected static function allowsCreate(): bool
    {
        return false;
    }

    protected static function allowsEdit($record): bool
    {
        return static::permits('update', PanelAccess::canManagePurchaseOrders()) && $record->purchaseOrder?->status === 'draft';
    }

    protected static function allowsDelete($record): bool
    {
        return static::permits('delete', PanelAccess::canManagePurchaseOrders()) && $record->purchaseOrder?->status === 'draft';
    }

    protected static function allowsDeleteAny(): bool
    {
        return static::permits('deleteAny', PanelAccess::canManagePurchaseOrders());
    }

    public static function form(Schema $schema): Schema
    {
        return PurchaseOrderItemForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return PurchaseOrderItemsTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['inventoryItem', 'purchaseOrder.partner']);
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
            'index' => ListPurchaseOrderItems::route('/'),
            'view' => ViewPurchaseOrderItem::route('/{record}'),
            'edit' => EditPurchaseOrderItem::route('/{record}/edit'),
        ];
    }
}
