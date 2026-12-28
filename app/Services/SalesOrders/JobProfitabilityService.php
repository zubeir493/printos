<?php

namespace App\Services\SalesOrders;

use App\Models\CostEstimate;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\MaterialRequest;
use App\Models\ProductionReportItem;
use App\Models\SalesOrder;
use App\Models\StockMovement;

class JobProfitabilityService
{
    /**
     * @return array{
     *     agreed_revenue: float,
     *     is_direct_order: bool,
     *     estimated_cost: float|null,
     *     actual_material_cost: float,
     *     actual_machine_cost: float,
     *     actual_extra_cost: float,
     *     actual_cost: float,
     *     actual_gross_margin: float,
     *     actual_gross_margin_percent: float,
     *     variance_vs_estimate: float|null,
     *     jobs: list<array{job_order_number: string, name: string, material_cost: float, machine_cost: float, extra_cost: float, total_cost: float, extra_waste_sheets: float, extra_plates: int}>,
     * }
     */
    public function forSalesOrder(SalesOrder $order): array
    {
        $order->loadMissing([
            'salesOrderItems.costEstimate.lines',
            'jobOrders.costEstimate.lines',
            'jobOrders.materialRequests.inventoryItem',
        ]);

        $agreedRevenue = round((float) $order->subtotal, 2);
        $estimates = collect();

        foreach ($order->salesOrderItems as $item) {
            if ($item->costEstimate) {
                $estimates->put($item->costEstimate->id, $item->costEstimate);
            }
        }
        foreach ($order->jobOrders as $job) {
            if ($job->costEstimate) {
                $estimates->put($job->costEstimate->id, $job->costEstimate);
            }
        }

        $isDirectOrder = $estimates->isEmpty();
        $estimatedCost = $isDirectOrder
            ? null
            : round((float) $estimates->sum(fn (CostEstimate $estimate): float => (float) $estimate->subtotal + (float) $estimate->overhead_amount), 2);

        $totalMaterialCost = 0.0;
        $totalMachineCost = 0.0;
        $totalExtraCost = 0.0;
        $jobBreakdowns = [];

        foreach ($order->jobOrders as $job) {
            $materialCost = $this->materialCostForJob($job);
            [$machineCost, $extraCost, $extraWaste, $extraPlates] = $this->productionCostsForJob($job);
            $jobTotal = round($materialCost + $machineCost + $extraCost, 2);

            $totalMaterialCost += $materialCost;
            $totalMachineCost += $machineCost;
            $totalExtraCost += $extraCost;

            $jobBreakdowns[] = [
                'job_order_number' => $job->job_order_number,
                'name' => $job->name,
                'material_cost' => round($materialCost, 2),
                'machine_cost' => round($machineCost, 2),
                'extra_cost' => round($extraCost, 2),
                'total_cost' => $jobTotal,
                'extra_waste_sheets' => round($extraWaste, 2),
                'extra_plates' => $extraPlates,
            ];
        }

        $actualCost = round($totalMaterialCost + $totalMachineCost + $totalExtraCost, 2);
        $grossMargin = round($agreedRevenue - $actualCost, 2);
        $grossMarginPercent = $agreedRevenue > 0 ? round(($grossMargin / $agreedRevenue) * 100, 2) : 0.0;
        $variance = $estimatedCost !== null ? round($actualCost - $estimatedCost, 2) : null;

        return [
            'agreed_revenue' => $agreedRevenue,
            'is_direct_order' => $isDirectOrder,
            'estimated_cost' => $estimatedCost,
            'actual_material_cost' => round($totalMaterialCost, 2),
            'actual_machine_cost' => round($totalMachineCost, 2),
            'actual_extra_cost' => round($totalExtraCost, 2),
            'actual_cost' => $actualCost,
            'actual_gross_margin' => $grossMargin,
            'actual_gross_margin_percent' => $grossMarginPercent,
            'variance_vs_estimate' => $variance,
            'jobs' => $jobBreakdowns,
        ];
    }

    private function materialCostForJob(JobOrder $job): float
    {
        $movements = StockMovement::query()
            ->with('inventoryItem:id,average_cost')
            ->where('reference_type', JobOrder::class)
            ->where('reference_id', $job->id)
            ->whereIn('type', ['consumption', 'material_return'])
            ->get();

        if ($movements->isNotEmpty()) {
            $cost = 0.0;
            foreach ($movements as $movement) {
                if ($movement->total_cost !== null) {
                    $cost += -1 * (float) $movement->total_cost;
                } else {
                    $unitCost = (float) ($movement->unit_cost ?? $movement->inventoryItem?->average_cost ?? 0);
                    $cost += -1 * (float) $movement->quantity * $unitCost;
                }
            }

            return max(0.0, round($cost, 2));
        }

        return round((float) $job->materialRequests->sum(function (MaterialRequest $request): float {
            $issued = (float) $request->issued_quantity;
            $unitCost = (float) ($request->inventoryItem?->average_cost ?? 0);

            return $issued > 0 ? $issued * $unitCost : 0.0;
        }), 2);
    }

    /**
     * @return array{0: float, 1: float, 2: float, 3: int}
     */
    private function productionCostsForJob(JobOrder $job): array
    {
        $reportItems = ProductionReportItem::query()
            ->with(['productionPlanItem.machine', 'productionPlanItem.jobOrderComponent'])
            ->whereHas('productionPlanItem', fn ($query) => $query->where('job_order_id', $job->id))
            ->get();

        $componentItemIds = $reportItems
            ->pluck('productionPlanItem.jobOrderComponent.inventory_item_id')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $componentUnitCosts = $componentItemIds === []
            ? collect()
            : InventoryItem::query()->whereIn('id', $componentItemIds)->pluck('average_cost', 'id');

        $machineCost = 0.0;
        $extraCost = 0.0;
        $extraWasteTotal = 0.0;
        $extraPlatesTotal = 0;

        $plateUnitCost = $this->estimatePlateUnitCost($job);

        foreach ($reportItems as $item) {
            $planItem = $item->productionPlanItem;
            $machine = $planItem?->machine;

            if ($machine && (int) $item->actual_minutes > 0) {
                $hourlyRate = max(0.0, (float) $machine->hourly_cost) + max(0.0, (float) $machine->electricity_cost);
                $machineCost += ((int) $item->actual_minutes / 60) * $hourlyRate;
            }

            if ($planItem) {
                $extraWaste = max(0.0, (float) $item->actual_waste_sheets - (float) $planItem->planned_waste_sheets);
                if ($extraWaste > 0) {
                    $extraWasteTotal += $extraWaste;
                    $itemId = $planItem->jobOrderComponent?->inventory_item_id;
                    $sheetUnitCost = $itemId ? (float) ($componentUnitCosts->get($itemId) ?? 0) : 0.0;
                    $extraCost += $extraWaste * $sheetUnitCost;
                }

                $extraPlates = max(0, (int) $item->plates_used - (int) $planItem->planned_plates);
                if ($extraPlates > 0) {
                    $extraPlatesTotal += $extraPlates;
                    $extraCost += $extraPlates * $plateUnitCost;
                }
            }
        }

        return [round($machineCost, 2), round($extraCost, 2), round($extraWasteTotal, 2), $extraPlatesTotal];
    }

    private function estimatePlateUnitCost(JobOrder $job): float
    {
        $lines = $job->costEstimate?->lines ?? collect();
        $plateLine = $lines->first(fn ($line): bool => $line->category === 'Plate'
            || ($line->snapshot['inventory']['category'] ?? null) === 'plate'
            || str_ends_with((string) $line->label, ' · plates'));

        return (float) ($plateLine?->unit_cost ?? 0);
    }
}
