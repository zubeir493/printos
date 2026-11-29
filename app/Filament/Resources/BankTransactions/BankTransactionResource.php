<?php

namespace App\Filament\Resources\BankTransactions;

use App\Filament\Resources\BankTransactions\Pages\ListBankTransactions;
use App\Filament\Resources\BankTransactions\Pages\ViewBankTransaction;
use App\Filament\Resources\BankTransactions\Schemas\BankTransactionInfolist;
use App\Filament\Resources\BankTransactions\Tables\BankTransactionsTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\BankTransaction;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class BankTransactionResource extends PermissionResource
{
    protected static ?string $model = BankTransaction::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $navigationParentItem = 'Banks';

    protected static ?string $navigationLabel = 'Transactions';

    protected static ?int $navigationSort = 255;

    protected static function allowsCreate(): bool
    {
        return false;
    }

    protected static function allowsEdit(Model $record): bool
    {
        return false;
    }

    protected static function allowsDelete(Model $record): bool
    {
        return false;
    }

    protected static function allowsViewAny(): bool
    {
        return static::permits('viewAny', PanelAccess::canAccessFinanceSection());
    }

    public static function infolist(Schema $schema): Schema
    {
        return BankTransactionInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BankTransactionsTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['bank']);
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
            'index' => ListBankTransactions::route('/'),
            'view' => ViewBankTransaction::route('/{record}'),
        ];
    }
}
