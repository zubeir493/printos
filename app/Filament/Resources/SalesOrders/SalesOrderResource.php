<?php

namespace App\Filament\Resources\SalesOrders;

use App\Filament\Resources\SalesOrders\Pages\CreateSalesOrder;
use App\Filament\Resources\SalesOrders\Pages\EditSalesOrder;
use App\Filament\Resources\SalesOrders\Pages\ListSalesOrders;
use App\Filament\Resources\SalesOrders\Pages\ViewSalesOrder;
use App\Filament\Resources\SalesOrders\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\SalesOrders\Schemas\SalesOrderForm;
use App\Filament\Resources\SalesOrders\Tables\SalesOrdersTable;
use App\Filament\Support\PermissionResource;
use App\Models\Payment;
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

    protected static ?string $navigationLabel = 'Orders';

    protected static ?string $modelLabel = 'Order';

    protected static function allowsViewAny(): bool
    {
        return auth()->user()?->can('viewAny', SalesOrder::class) ?? false;
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingCart;

    protected static ?int $navigationSort = 30;

    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny()) {
            return null;
        }
        $count = SalesOrder::query()->overdue()->count();

        return $count ? (string) $count : null;
    }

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
        return auth()->user()?->can('create', SalesOrder::class) ?? false;
    }

    protected static function allowsEdit($record): bool
    {
        return auth()->user()?->can('update', $record) && ! $record->hasSubmittedItems();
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
            ->withCount(['payments' => fn ($query) => $query->whereNull('voided_at')])
            ->withSum(['payments' => fn ($query) => $query->whereNull('voided_at')], 'amount');
    }

    public static function getRelations(): array
    {
        $relations = [RelationManagers\SalesOrderItemsRelationManager::class, RelationManagers\JobOrdersRelationManager::class];

        if (auth()->user()?->can('viewAny', Payment::class)) {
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
