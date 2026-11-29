<?php

namespace App\Filament\Resources\BankTransfers;

use App\Filament\Resources\BankTransfers\Pages\CreateBankTransfer;
use App\Filament\Resources\BankTransfers\Pages\EditBankTransfer;
use App\Filament\Resources\BankTransfers\Pages\ListBankTransfers;
use App\Filament\Resources\BankTransfers\Schemas\BankTransferForm;
use App\Filament\Resources\BankTransfers\Tables\BankTransfersTable;
use App\Filament\Support\PanelAccess;
use App\Filament\Support\PermissionResource;
use App\Models\BankTransfer;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BankTransferResource extends PermissionResource
{
    protected static ?string $model = BankTransfer::class;

    protected static ?string $navigationParentItem = 'Banks';

    protected static ?string $navigationLabel = 'Transfers';

    protected static ?int $navigationSort = 260;

    protected static function allowsEdit($record): bool
    {
        return static::permits('update', PanelAccess::canAccessFinanceSection()) && $record->status === 'pending';
    }

    protected static function allowsDelete($record): bool
    {
        return static::permits('delete', PanelAccess::canAccessFinanceSection()) && $record->status === 'pending';
    }

    protected static function allowsDeleteAny(): bool
    {
        return static::permits('deleteAny', PanelAccess::canAccessFinanceSection());
    }

    public static function form(Schema $schema): Schema
    {
        return BankTransferForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BankTransfersTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['fromBank', 'toBank']);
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
            'index' => ListBankTransfers::route('/'),
            'create' => CreateBankTransfer::route('/create'),
            'edit' => EditBankTransfer::route('/{record}/edit'),
        ];
    }
}
