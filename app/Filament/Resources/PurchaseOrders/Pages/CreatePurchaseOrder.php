<?php

namespace App\Filament\Resources\PurchaseOrders\Pages;

use App\Filament\Resources\Pages\CreateRecord;
use App\Filament\Resources\PurchaseOrders\PurchaseOrderResource;

class CreatePurchaseOrder extends CreateRecord
{
    protected static string $resource = PurchaseOrderResource::class;

    public static function canAccess($record = null): bool
    {
        return PurchaseOrderResource::canCreate();
    }
}
