<?php

namespace App\Filament\Resources\Expenses;

use App\Enums\PaymentTransactionType;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Resources\Expenses\Pages\ViewExpense;
use App\Filament\Resources\Expenses\Schemas\ExpenseInfolist;
use App\Filament\Resources\Expenses\Tables\ExpensesTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\Payment;
use BackedEnum;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ExpenseResource extends PermissionResource
{
    protected static ?string $model = Payment::class;

    protected static ?string $modelLabel = 'Expense';

    protected static ?string $navigationLabel = 'Expenses';

    protected static ?string $navigationParentItem = 'Payments';

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $ability = $action instanceof BackedEnum ? $action->value : $action;

        if (in_array($ability, ['viewAny', 'view'], true)) {
            return static::permits($ability, PanelAccess::canAccessFinanceSection()) ? Response::allow() : Response::deny();
        }

        return parent::getAuthorizationResponse($action, $record);
    }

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

    public static function infolist(Schema $schema): Schema
    {
        return ExpenseInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ExpensesTable::configure($table)
            ->recordUrl(static::recordViewUrl(...));
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()
            ->whereIn('transaction_type', [
                PaymentTransactionType::DIRECT_EXPENSE->value,
                PaymentTransactionType::PETTY_CASH_EXPENSE->value,
            ])
            ->with([
                'expenseAccount',
                'expenseTrackingBid',
                'expenseTrackingEmployee',
                'expenseTrackingItem',
                'partner',
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExpenses::route('/'),
            'view' => ViewExpense::route('/{record}'),
        ];
    }
}
