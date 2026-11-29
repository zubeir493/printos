<?php

namespace App\Filament\Resources\CashDeposits;

use App\Filament\Resources\CashDeposits\Pages\CreateCashDeposit;
use App\Filament\Resources\CashDeposits\Pages\EditCashDeposit;
use App\Filament\Resources\CashDeposits\Pages\ListCashDeposits;
use App\Filament\Resources\CashDeposits\Pages\ViewCashDeposit;
use App\Filament\Resources\CashDeposits\Schemas\CashDepositForm;
use App\Filament\Resources\CashDeposits\Tables\CashDepositsTable;
use App\Filament\Support\PermissionResource;
use App\Models\CashDeposit;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema as DatabaseSchema;

class CashDepositResource extends PermissionResource
{
    protected static ?string $model = CashDeposit::class;

    protected static ?string $navigationParentItem = 'Banks';

    protected static ?string $navigationLabel = 'Cash Deposits';

    protected static ?int $navigationSort = 258;

    public static function form(Schema $schema): Schema
    {
        return CashDepositForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return CashDepositsTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        $with = ['bank', 'cashAccount'];

        if (DatabaseSchema::hasColumn('cash_deposits', 'income_account_id')) {
            $with[] = 'incomeAccount';
        }

        return parent::getEloquentQuery()->with($with);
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
            'index' => ListCashDeposits::route('/'),
            'create' => CreateCashDeposit::route('/create'),
            'view' => ViewCashDeposit::route('/{record}'),
            'edit' => EditCashDeposit::route('/{record}/edit'),
        ];
    }
}
