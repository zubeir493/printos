<?php

namespace App\Models;

use App\Observers\SalesOrderItemObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[ObservedBy(SalesOrderItemObserver::class)]
class SalesOrderItem extends Model
{
    public function proformaItem(): BelongsTo
    {
        return $this->belongsTo(ProformaItem::class);
    }

    protected $fillable = ['description', 'cost_estimate_id', 'proforma_item_id',
        'sales_order_id',
        'inventory_item_id',
        'quantity',
        'unit_label',
        'unit_price',
        'total',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'sales_order_id' => 'integer',
            'inventory_item_id' => 'integer',
            'quantity' => 'decimal:2',
            'unit_price' => 'decimal:6',
            'total' => 'decimal:2',
        ];
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function jobOrder(): HasOne
    {
        return $this->hasOne(JobOrder::class);
    }

    public function costEstimate(): BelongsTo
    {
        return $this->belongsTo(CostEstimate::class);
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class);
    }

    public function baseQuantityForStockMovement(): float
    {
        $inventoryItem = $this->inventoryItem;
        $quantity = (float) $this->quantity;

        if (
            $inventoryItem
            && $inventoryItem->hasPurchaseUnit()
            && $this->usesPurchaseUnit()
        ) {
            return $inventoryItem->toBaseUnits($quantity);
        }

        return $quantity;
    }

    public function usesPurchaseUnit(): bool
    {
        $inventoryItem = $this->inventoryItem;

        if (! $inventoryItem || ! $inventoryItem->hasPurchaseUnit()) {
            return false;
        }

        return mb_strtolower(trim((string) $this->unit_label)) === mb_strtolower(trim((string) $inventoryItem->purchase_unit));
    }
}
