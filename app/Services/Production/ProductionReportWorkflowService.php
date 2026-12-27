<?php

namespace App\Services\Production;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Models\JobOrder;
use App\Models\ProductionPlan;
use App\Models\ProductionPlanItem;
use App\Models\ProductionPlanMachine;
use App\Models\ProductionReport;
use App\Models\ProductionReportItem;
use App\Models\ProductionReportMachine;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductionReportWorkflowService
{
    public function generateFromPlan(ProductionPlan $plan): ProductionReport
    {
        return DB::transaction(function () use ($plan): ProductionReport {
            $lockedPlan = ProductionPlan::query()
                ->with(['machines.items'])
                ->lockForUpdate()
                ->findOrFail($plan->id);

            $existing = ProductionReport::query()
                ->where('production_plan_id', $lockedPlan->id)
                ->first();

            if ($existing) {
                return $existing->load(['machines.productionPlanMachine.machine', 'machines.items.productionPlanItem.jobOrder', 'machines.items.productionPlanItem.jobOrderComponent']);
            }

            $report = ProductionReport::create([
                'production_plan_id' => $lockedPlan->id,
                'status' => 'draft',
            ]);

            foreach ($lockedPlan->machines as $planMachine) {
                $reportMachine = $report->machines()->create([
                    'production_plan_machine_id' => $planMachine->id,
                ]);

                foreach ($planMachine->items as $item) {
                    $reportMachine->items()->create([
                        'production_plan_item_id' => $item->id,
                        'date' => $item->scheduled_date ?? $lockedPlan->week_start ?? today(),
                        'actual_quantity' => 0,
                        'actual_waste_sheets' => 0,
                        'plates_used' => 0,
                        'rounds' => 0,
                        'actual_minutes' => 0,
                        'downtime_minutes' => 0,
                        'downtime_reason' => null,
                        'is_completed' => false,
                    ]);
                }
            }

            return $report->load(['machines.productionPlanMachine.machine', 'machines.items.productionPlanItem.jobOrder', 'machines.items.productionPlanItem.jobOrderComponent']);
        }, attempts: 3);
    }

    public function submit(ProductionReport $report): ProductionReport
    {
        return DB::transaction(function () use ($report): ProductionReport {
            $locked = ProductionReport::query()
                ->with(['items.productionPlanItem'])
                ->lockForUpdate()
                ->findOrFail($report->id);

            if ($locked->status !== 'submitted') {
                $locked->update(['status' => 'submitted']);
            }

            $jobOrderIds = $locked->items
                ->pluck('productionPlanItem.job_order_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            $this->syncJobStatuses($jobOrderIds);

            return $locked->refresh();
        }, attempts: 3);
    }

    public function carryOverToNextWeek(ProductionReport $report): ProductionPlan
    {
        return DB::transaction(function () use ($report): ProductionPlan {
            $locked = ProductionReport::query()
                ->with(['productionPlan', 'machines.productionPlanMachine.machine', 'machines.items.productionPlanItem.jobOrder', 'machines.items.productionPlanItem.jobOrderComponent'])
                ->lockForUpdate()
                ->findOrFail($report->id);

            $carryOverItems = $this->summary($locked)['carry_over_items'];
            if ($carryOverItems === []) {
                throw ValidationException::withMessages(['report' => 'There are no unfinished items to carry over.']);
            }

            $plan = $locked->productionPlan;
            $durationDays = max(0, (int) $plan->week_start->diffInDays($plan->week_end));
            $nextStart = $plan->week_end->copy()->addDay()->startOfDay();
            $nextEnd = $nextStart->copy()->addDays($durationDays);

            $nextPlan = ProductionPlan::query()
                ->whereDate('week_start', $nextStart->toDateString())
                ->whereDate('week_end', $nextEnd->toDateString())
                ->where('status', 'draft')
                ->first();

            if (! $nextPlan) {
                $nextPlan = ProductionPlan::create([
                    'week_start' => $nextStart->toDateString(),
                    'week_end' => $nextEnd->toDateString(),
                    'status' => 'draft',
                ]);
            }

            foreach ($carryOverItems as $item) {
                $planMachine = ProductionPlanMachine::firstOrCreate([
                    'production_plan_id' => $nextPlan->id,
                    'machine_id' => $item['machine_id'],
                ]);

                $alreadyExists = ProductionPlanItem::query()
                    ->where('production_plan_id', $nextPlan->id)
                    ->where('machine_id', $item['machine_id'])
                    ->where('job_order_id', $item['job_order_id'])
                    ->where('job_order_component_id', $item['job_order_component_id'])
                    ->where('operation_type', $item['operation_type'])
                    ->exists();

                if ($alreadyExists) {
                    continue;
                }

                $ratio = $item['planned_quantity'] > 0
                    ? min(1.0, max(0.01, $item['remaining_quantity'] / $item['planned_quantity']))
                    : 1.0;

                ProductionPlanItem::create([
                    'production_plan_id' => $nextPlan->id,
                    'production_plan_machine_id' => $planMachine->id,
                    'machine_id' => $item['machine_id'],
                    'job_order_id' => $item['job_order_id'],
                    'job_order_component_id' => $item['job_order_component_id'],
                    'operation_type' => $item['operation_type'],
                    'scheduled_date' => $nextStart->toDateString(),
                    'planned_quantity' => $item['remaining_quantity'],
                    'planned_waste_sheets' => round($item['planned_waste_sheets'] * $ratio, 2),
                    'planned_plates' => 0,
                    'planned_rounds' => max(1, (int) $item['planned_rounds']),
                    'planned_setup_minutes' => (int) $item['planned_setup_minutes'],
                    'planned_run_minutes' => (int) ceil($item['planned_run_minutes'] * $ratio),
                    'planned_minutes' => (int) $item['planned_setup_minutes'] + (int) ceil($item['planned_run_minutes'] * $ratio),
                ]);
            }

            return $nextPlan->refresh()->load('machines.items');
        }, attempts: 3);
    }

    /**
     * @return array{
     *     adherence: array{total_items: int, completed_items: int, adherence_percent: float, planned_sheets: float, actual_sheets: float, sheet_variance: float},
     *     machine_efficiency: list<array{machine_id: int, machine_name: string, planned_minutes: int, actual_minutes: int, downtime_minutes: int, planned_hours: float, actual_hours: float, downtime_hours: float, efficiency_percent: float, planned_waste: float, actual_waste: float, waste_variance: float}>,
     *     downtime_breakdown: list<array{reason: string, label: string, minutes: int, hours: float, percent: float}>,
     *     waste_summary: array{planned_waste: float, actual_waste: float, variance: float},
     *     carry_over_items: list<array{production_plan_item_id: int, machine_id: int, machine_name: string, job_order_id: int, job_order_number: string, job_order_component_id: int|null, component_name: string|null, operation_type: string|null, planned_quantity: float, actual_quantity: float, remaining_quantity: float, planned_waste_sheets: float, planned_rounds: int, planned_setup_minutes: int, planned_run_minutes: int}>,
     * }
     */
    public function summary(ProductionReport $report): array
    {
        $report->loadMissing([
            'machines.productionPlanMachine.machine',
            'machines.items.productionPlanItem.jobOrder',
            'machines.items.productionPlanItem.jobOrderComponent',
        ]);

        return $this->computeMetrics($report->machines);
    }

    /**
     * @param  array<int, array<string, mixed>>  $machinesState
     * @return array<string, mixed>
     */
    public function summaryFromFormState(ProductionReport $report, array $machinesState): array
    {
        $report->loadMissing([
            'machines.productionPlanMachine.machine',
            'machines.items.productionPlanItem.jobOrder',
            'machines.items.productionPlanItem.jobOrderComponent',
        ]);

        $overrides = [];
        foreach ($machinesState as $machineRow) {
            if (! is_array($machineRow)) {
                continue;
            }
            foreach ($machineRow['items'] ?? [] as $itemRow) {
                if (! is_array($itemRow) || empty($itemRow['production_plan_item_id'])) {
                    continue;
                }
                $key = (int) $itemRow['production_plan_item_id'];
                $overrides[$key][] = $itemRow;
            }
        }

        if ($overrides === []) {
            return $this->computeMetrics($report->machines);
        }

        foreach ($report->machines as $reportMachine) {
            $grouped = $reportMachine->items->groupBy('production_plan_item_id');
            foreach ($grouped as $planItemId => $items) {
                $rows = $overrides[(int) $planItemId] ?? [];
                foreach ($items->values() as $index => $item) {
                    if (isset($rows[$index])) {
                        $row = $rows[$index];
                        $item->actual_quantity = (float) ($row['actual_quantity'] ?? 0);
                        $item->actual_waste_sheets = (float) ($row['actual_waste_sheets'] ?? 0);
                        $item->plates_used = (int) ($row['plates_used'] ?? 0);
                        $item->rounds = (int) ($row['rounds'] ?? 0);
                        $item->actual_minutes = (int) ($row['actual_minutes'] ?? 0);
                        $item->downtime_minutes = (int) ($row['downtime_minutes'] ?? 0);
                        $item->downtime_reason = $row['downtime_reason'] ?? null;
                        $item->is_completed = (bool) ($row['is_completed'] ?? false);
                    }
                }
            }
        }

        return $this->computeMetrics($report->machines);
    }

    /**
     * @param  iterable<int, ProductionReportMachine>  $reportMachines
     * @return array<string, mixed>
     */
    private function computeMetrics(iterable $reportMachines): array
    {
        $planItemsSeen = [];
        $planItemActuals = [];
        $planItemCompleted = [];
        $machineStats = [];
        $downtimeByReason = [];
        $totalDowntimeMinutes = 0;
        $totalPlannedSheets = 0.0;
        $totalActualSheets = 0.0;
        $totalPlannedWaste = 0.0;
        $totalActualWaste = 0.0;

        foreach ($reportMachines as $reportMachine) {
            $machine = $reportMachine->productionPlanMachine?->machine;
            $machineId = (int) ($machine?->id ?? $reportMachine->productionPlanMachine?->machine_id ?? 0);
            $machineName = (string) ($machine?->name ?? 'Machine');

            $machineStats[$machineId] ??= [
                'machine_id' => $machineId,
                'machine_name' => $machineName,
                'planned_minutes' => 0,
                'actual_minutes' => 0,
                'downtime_minutes' => 0,
                'planned_waste' => 0.0,
                'actual_waste' => 0.0,
            ];

            foreach ($reportMachine->items as $item) {
                $planItem = $item->productionPlanItem;
                if (! $planItem) {
                    continue;
                }

                $planItemId = $planItem->id;
                if (! isset($planItemsSeen[$planItemId])) {
                    $planItemsSeen[$planItemId] = [
                        'plan_item' => $planItem,
                        'machine_id' => $machineId,
                        'machine_name' => $machineName,
                    ];
                    $totalPlannedSheets += (float) $planItem->planned_quantity;
                    $totalPlannedWaste += (float) $planItem->planned_waste_sheets;
                    $machineStats[$machineId]['planned_minutes'] += (int) $planItem->planned_minutes;
                    $machineStats[$machineId]['planned_waste'] += (float) $planItem->planned_waste_sheets;
                }

                $actualQty = (float) $item->actual_quantity;
                $actualWaste = (float) $item->actual_waste_sheets;
                $actualMinutes = (int) $item->actual_minutes;
                $downtimeMinutes = (int) $item->downtime_minutes;

                $planItemActuals[$planItemId] = ($planItemActuals[$planItemId] ?? 0.0) + $actualQty;
                $planItemCompleted[$planItemId] = ($planItemCompleted[$planItemId] ?? false) || (bool) $item->is_completed;

                $totalActualSheets += $actualQty;
                $totalActualWaste += $actualWaste;

                $machineStats[$machineId]['actual_minutes'] += $actualMinutes;
                $machineStats[$machineId]['downtime_minutes'] += $downtimeMinutes;
                $machineStats[$machineId]['actual_waste'] += $actualWaste;

                if ($downtimeMinutes > 0) {
                    $reason = filled($item->downtime_reason) ? (string) $item->downtime_reason : 'other';
                    $downtimeByReason[$reason] = ($downtimeByReason[$reason] ?? 0) + $downtimeMinutes;
                    $totalDowntimeMinutes += $downtimeMinutes;
                }
            }
        }

        $totalItems = count($planItemsSeen);
        $completedItems = 0;
        $carryOverItems = [];

        foreach ($planItemsSeen as $planItemId => $entry) {
            /** @var ProductionPlanItem $planItem */
            $planItem = $entry['plan_item'];
            $isCompleted = (bool) ($planItemCompleted[$planItemId] ?? false);
            $actualQty = round((float) ($planItemActuals[$planItemId] ?? 0.0), 2);
            $plannedQty = round((float) $planItem->planned_quantity, 2);

            if ($isCompleted) {
                $completedItems++;

                continue;
            }

            $remaining = round(max(0.0, $plannedQty - $actualQty), 2);
            if ($remaining <= 0 && $plannedQty > 0) {
                continue;
            }

            $carryOverItems[] = [
                'production_plan_item_id' => $planItemId,
                'machine_id' => $entry['machine_id'],
                'machine_name' => $entry['machine_name'],
                'job_order_id' => (int) $planItem->job_order_id,
                'job_order_number' => (string) ($planItem->jobOrder?->job_order_number ?? '#'.$planItem->job_order_id),
                'job_order_component_id' => $planItem->job_order_component_id ? (int) $planItem->job_order_component_id : null,
                'component_name' => $planItem->jobOrderComponent?->name,
                'operation_type' => $planItem->operation_type,
                'planned_quantity' => $plannedQty,
                'actual_quantity' => $actualQty,
                'remaining_quantity' => $remaining,
                'planned_waste_sheets' => (float) $planItem->planned_waste_sheets,
                'planned_rounds' => (int) $planItem->planned_rounds,
                'planned_setup_minutes' => (int) $planItem->planned_setup_minutes,
                'planned_run_minutes' => (int) $planItem->planned_run_minutes,
            ];
        }

        $machineEfficiency = array_values(array_map(static function (array $row): array {
            $planned = $row['planned_minutes'];
            $actual = $row['actual_minutes'];
            $efficiency = ($planned > 0 && $actual > 0) ? round(($planned / $actual) * 100, 1) : 0.0;

            return [
                ...$row,
                'planned_hours' => round($planned / 60, 2),
                'actual_hours' => round($actual / 60, 2),
                'downtime_hours' => round($row['downtime_minutes'] / 60, 2),
                'efficiency_percent' => $efficiency,
                'planned_waste' => round($row['planned_waste'], 2),
                'actual_waste' => round($row['actual_waste'], 2),
                'waste_variance' => round($row['actual_waste'] - $row['planned_waste'], 2),
            ];
        }, $machineStats));

        arsort($downtimeByReason);
        $downtimeBreakdown = [];
        foreach ($downtimeByReason as $reason => $minutes) {
            $downtimeBreakdown[] = [
                'reason' => $reason,
                'label' => ProductionReportItem::DOWNTIME_REASONS[$reason] ?? str($reason)->headline()->value(),
                'minutes' => $minutes,
                'hours' => round($minutes / 60, 2),
                'percent' => $totalDowntimeMinutes > 0 ? round(($minutes / $totalDowntimeMinutes) * 100, 1) : 0.0,
            ];
        }

        return [
            'adherence' => [
                'total_items' => $totalItems,
                'completed_items' => $completedItems,
                'adherence_percent' => $totalItems > 0 ? round(($completedItems / $totalItems) * 100, 1) : 0.0,
                'planned_sheets' => round($totalPlannedSheets, 2),
                'actual_sheets' => round($totalActualSheets, 2),
                'sheet_variance' => round($totalActualSheets - $totalPlannedSheets, 2),
            ],
            'machine_efficiency' => $machineEfficiency,
            'downtime_breakdown' => $downtimeBreakdown,
            'waste_summary' => [
                'planned_waste' => round($totalPlannedWaste, 2),
                'actual_waste' => round($totalActualWaste, 2),
                'variance' => round($totalActualWaste - $totalPlannedWaste, 2),
            ],
            'carry_over_items' => $carryOverItems,
        ];
    }

    /** @param list<int> $jobOrderIds */
    private function syncJobStatuses(array $jobOrderIds): void
    {
        if ($jobOrderIds === []) {
            return;
        }

        $salesOrderIds = [];

        foreach ($jobOrderIds as $jobOrderId) {
            $job = JobOrder::query()->lockForUpdate()->find($jobOrderId);
            if (! $job || (string) $job->status !== 'production') {
                continue;
            }

            $planItemIds = ProductionPlanItem::query()
                ->where('job_order_id', $job->id)
                ->pluck('id');

            if ($planItemIds->isEmpty()) {
                continue;
            }

            $completedPlanItemIds = ProductionReportItem::query()
                ->whereIn('production_plan_item_id', $planItemIds)
                ->where('is_completed', true)
                ->distinct()
                ->pluck('production_plan_item_id');

            if ($completedPlanItemIds->count() !== $planItemIds->count()) {
                continue;
            }

            $job->production_completed_at ??= now();
            $job->status->transitionTo('ready_for_dispatch');
            JobOrderResource::forgetNavigationBadgeCache($job);

            if ($job->sales_order_id) {
                $salesOrderIds[] = (int) $job->sales_order_id;
            }
        }

        foreach (array_values(array_unique($salesOrderIds)) as $salesOrderId) {
            $order = SalesOrder::query()->lockForUpdate()->find($salesOrderId);
            if (! $order || ! in_array($order->status, ['confirmed', 'in_production'], true)) {
                continue;
            }

            $childStatuses = $order->jobOrders()
                ->where('status', '!=', 'cancelled')
                ->pluck('status')
                ->map(static fn (mixed $status): string => (string) $status);

            if ($childStatuses->isNotEmpty() && $childStatuses->every(static fn (string $status): bool => in_array($status, ['ready_for_dispatch', 'completed'], true))) {
                $order->update(['status' => 'ready']);
            }
        }
    }
}
