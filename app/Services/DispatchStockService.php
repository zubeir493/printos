<?php

namespace App\Services;

use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

class DispatchStockService
{
    public function dispatchIssue(
        int|string|null $jobOrderId,
        int|string|null $warehouseId,
        int|float|string|null $quantity,
        int|float|string|null $currentQuantity = 0,
    ): ?string {
        if (! $jobOrderId || ! $warehouseId) {
            return 'Select a job order and warehouse.';
        }

        $targetWarehouseId = (int) $warehouseId;
        $requestedQty = $this->decimal($quantity);
        $currentQty = $this->decimal($currentQuantity);

        return DB::transaction(function () use ($jobOrderId, $targetWarehouseId, $requestedQty, $currentQty): ?string {
            $job = JobOrder::query()->lockForUpdate()->find($jobOrderId);
            if (! $job || $job->requiresCostedStockReceipt() || ! in_array((string) $job->status, ['production', 'completed'], true)) {
                return 'Select a job with production output available for dispatch.';
            }

            $remainingQty = $this->remainingProducedQuantity($job)->plus($currentQty);
            if ($requestedQty->isNegative() || $requestedQty->isGreaterThan($remainingQty)) {
                return 'Dispatch quantity exceeds the remaining produced quantity.';
            }

            $item = $this->inventoryItemForJobOrder($job);
            if (! $item) {
                return 'No dispatchable output inventory item was found.';
            }

            $balance = InventoryBalance::query()
                ->where('warehouse_id', $targetWarehouseId)
                ->where('inventory_item_id', $item->id)
                ->lockForUpdate()
                ->first();

            $availableQty = $this->decimal($balance?->quantity_on_hand);
            $netRequired = $requestedQty->minus($currentQty);

            if ($netRequired->isGreaterThan($availableQty)) {
                return 'Insufficient output stock in the selected warehouse.';
            }

            return null;
        }, attempts: 3);
    }

    public function inventoryItemForJobOrder(JobOrder $jobOrder): ?InventoryItem
    {
        return $jobOrder->outputInventoryItem;
    }

    public function availableQuantity(InventoryItem $inventoryItem, int $warehouseId): float
    {
        return $this->availableDecimal($inventoryItem, $warehouseId)
            ->toScale(2, RoundingMode::HALF_UP)
            ->toFloat();
    }

    private function availableDecimal(InventoryItem $inventoryItem, int $warehouseId): BigDecimal
    {
        $value = InventoryBalance::query()
            ->where('warehouse_id', $warehouseId)
            ->where('inventory_item_id', $inventoryItem->id)
            ->value('quantity_on_hand');

        return $this->decimal($value);
    }

    private function remainingProducedQuantity(JobOrder $job): BigDecimal
    {
        $produced = $this->sumDecimals(
            $job->productionMovements()->lockForUpdate()->pluck('quantity')
        );
        $dispatched = $this->sumDecimals(
            $job->dispatchItems()->lockForUpdate()->pluck('quantity')
        );
        $remaining = $produced->minus($dispatched);

        return $remaining->isNegative() ? BigDecimal::zero() : $remaining;
    }

    /** @param iterable<int|float|string|BigDecimal|null> $values */
    private function sumDecimals(iterable $values): BigDecimal
    {
        $sum = BigDecimal::zero();
        foreach ($values as $value) {
            $sum = $sum->plus($this->decimal($value));
        }

        return $sum;
    }

    private function decimal(int|float|string|BigDecimal|null $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }

        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }

        return BigDecimal::of((string) $value);
    }
}
