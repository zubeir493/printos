<?php

namespace App\Observers;

use App\Models\InventoryItem;
use App\Support\InventoryItemMedia;

class InventoryItemObserver
{
    /**
     * Handle the InventoryItem "updated" event.
     */
    public function updated(InventoryItem $inventoryItem): void
    {
        if ($inventoryItem->wasChanged('image') && $inventoryItem->getOriginal('image')) {
            InventoryItemMedia::delete($inventoryItem->getOriginal('image'));
        }
    }

    /**
     * Handle the InventoryItem "deleted" event.
     */
    public function deleted(InventoryItem $inventoryItem): void
    {
        if ($inventoryItem->image) {
            InventoryItemMedia::delete($inventoryItem->image);
        }
    }
}
