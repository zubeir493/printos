<?php

namespace App\Filament\Resources\BankTransactions\Pages;

use App\Filament\Exports\BankTransactionExporter;
use App\Filament\Imports\BankTransactionImporter;
use App\Filament\Resources\BankTransactions\BankTransactionResource;
use App\Filament\Resources\CashDeposits\CashDepositResource;
use App\Filament\Resources\Pages\ListRecords;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ExportAction;
use Filament\Actions\ImportAction;

class ListBankTransactions extends ListRecords
{
    protected static string $resource = BankTransactionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('deposit_cash')
                ->label('New deposit')
                ->icon('heroicon-o-banknotes')
                ->url(CashDepositResource::getUrl('create')),
            ActionGroup::make([
                ImportAction::make()
                    ->importer(BankTransactionImporter::class),
                ExportAction::make()
                    ->exporter(BankTransactionExporter::class),
            ]),
        ];
    }
}
