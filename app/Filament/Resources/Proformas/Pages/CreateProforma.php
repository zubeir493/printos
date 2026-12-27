<?php

namespace App\Filament\Resources\Proformas\Pages;

use App\Filament\Resources\Pages\CreateRecord;
use App\Filament\Resources\Proformas\ProformaResource;

class CreateProforma extends CreateRecord
{
    protected ?bool $hasDatabaseTransactions = true;

    protected static string $resource = ProformaResource::class;

    protected static bool $canCreateAnother = false;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['status'] = 'draft';
        $data['payment_terms'] ??= 'Payment due on delivery';

        unset($data['items'],$data['subtotal'],$data['tax_amount'],$data['total']);

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->record->recalculateTotals();
    }
}
