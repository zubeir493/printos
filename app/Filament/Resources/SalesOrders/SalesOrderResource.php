<?php

namespace App\Filament\Resources\SalesOrders;

use App\Filament\Resources\SalesOrders\Pages\CreateSalesOrder;
use App\Filament\Resources\SalesOrders\Pages\EditSalesOrder;
use App\Filament\Resources\SalesOrders\Pages\ListSalesOrders;
use App\Filament\Resources\SalesOrders\Pages\ViewSalesOrder;
use App\Filament\Resources\SalesOrders\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\SalesOrders\Schemas\SalesOrderForm;
use App\Filament\Resources\SalesOrders\Tables\SalesOrdersTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\SalesOrder;
use BackedEnum;
use Filament\GlobalSearch\Actions\Action;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SalesOrderResource extends PermissionResource
{
    protected static ?string $model = SalesOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?int $navigationSort = 30;

    public static function getGlobalSearchActions(Model $record): array
    {
        return [
            Action::make('view')
                ->label('View')
                ->url(static::getUrl('view', ['record' => $record])),
            Action::make('edit')
                ->label('Edit')
                ->url(static::getUrl('edit', ['record' => $record])),
        ];
    }

    protected static function allowsCreate(): bool
    {
        return static::permits('create', PanelAccess::canManageSalesOrders());
    }

    protected static function allowsEdit($record): bool
    {
        return static::permits('update', PanelAccess::canManageSalesOrders());
    }

    public static function form(Schema $schema): Schema
    {
        return SalesOrderForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SalesOrdersTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->with(['partner', 'bank'])
            ->withCount('payments');
    }

    public static function getRelations(): array
    {
        $relations = [];

        if (PanelAccess::canAccessFinanceSection()) {
            $relations[] = PaymentsRelationManager::class;
        }

        return $relations;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSalesOrders::route('/'),
            'create' => CreateSalesOrder::route('/create'),
            'view' => ViewSalesOrder::route('/{record}'),
            'edit' => EditSalesOrder::route('/{record}/edit'),
        ];
    }
}
