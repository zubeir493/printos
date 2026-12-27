<?php

namespace App\Observers;

use App\Models\InventoryItem;
use App\Models\ProformaItem;
use App\Models\SalesOrderItem;
use Illuminate\Validation\ValidationException;

class SalesOrderItemObserver
{
    public function saving(SalesOrderItem $item): void
    {
        if ($item->proforma_item_id) {
            $quoteLine = $item->proformaItem()->firstOrFail();
            if ((int) $item->quantity !== (int) $quoteLine->quantity || (float) $item->unit_price !== (float) $quoteLine->unit_price
                || $item->salesOrder->proforma_id !== $quoteLine->proforma_id) {
                throw ValidationException::withMessages(['items' => 'Order lines must match the accepted quotation.']);
            }
            $item->total = $quoteLine->total;
        } elseif ($item->cost_estimate_id && ! $item->inventory_item_id) {
            $source = ProformaItem::fromEstimate($item->costEstimate);
            if ((float) $item->quantity !== (float) $source->quantity || (float) $item->unit_price !== (float) $source->unit_price) {
                throw ValidationException::withMessages(['items' => 'Order lines must match the confirmed estimate.']);
            }
            $item->total = $source->total;
        } else {
            $item->total = round((float) $item->quantity * (float) $item->unit_price, 2);
        }
        if (! $item->exists || $item->isDirty('inventory_item_id')) {
            $item->sales_tax_code = InventoryItem::query()->whereKey($item->inventory_item_id)->value('sales_tax_code') ?? 'standard';
        }
    }

    public function saved(SalesOrderItem $item): void
    {
        $item->salesOrder?->recalculateTotals();
    }

    public function deleted(SalesOrderItem $item): void
    {
        $item->salesOrder?->recalculateTotals();
    }
}
