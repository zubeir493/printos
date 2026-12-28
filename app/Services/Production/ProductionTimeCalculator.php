<?php

namespace App\Services\Production;

use App\Models\JobOrder;
use App\Models\JobOrderComponent;
use App\Models\Machine;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ProductionTimeCalculator
{
    /**
     * @return array{
     *     operation_type: string,
     *     planned_rounds: int,
     *     planned_plates: int,
     *     planned_waste_sheets: float,
     *     planned_quantity: float,
     *     planned_setup_minutes: int,
     *     planned_run_minutes: int,
     *     planned_minutes: int,
     *     planned_machine_cost: float,
     *     duration_label: string,
     * }
     */
    public function calculate(
        Machine $machine,
        JobOrder $jobOrder,
        ?JobOrderComponent $component = null,
        ?string $operationType = null,
    ): array {
        $resolvedOperation = $operationType ?: $this->operationTypeForMachine($machine);
        $isPrinting = $resolvedOperation === 'printing';
        $isAssembly = in_array($resolvedOperation, ['binding', 'gluing'], true);

        $netSheets = ($component && (int) $component->net_sheets > 0 && ! $isAssembly)
            ? (float) $component->net_sheets
            : (float) max(0, (int) $jobOrder->quantity);

        $colorsFront = ($component && ! $isAssembly) ? max(0, (int) $component->colors_front) : 0;
        $colorsBack = ($component && ! $isAssembly) ? max(0, (int) $component->colors_back) : 0;
        $pages = ($component && ! $isAssembly) ? max(0, (int) $component->pages) : 0;

        $signatures = $this->calculateSignatures($isPrinting, $pages, $jobOrder, $component);
        $passesPerSignature = $this->calculatePasses($machine, $isPrinting, $colorsFront, $colorsBack, 1);
        $passes = $this->calculatePasses($machine, $isPrinting, $colorsFront, $colorsBack, $signatures);
        $plates = $this->calculatePlates($jobOrder, $component, $isPrinting, $colorsFront, $colorsBack, $pages);

        $setupWaste = max(0.0, (float) $machine->setup_waste);
        $runWasteRate = max(0.0, (float) $machine->run_waste_percent) / 100.0;

        if ($isAssembly) {
            $plannedWaste = 0.0;
            $plannedQuantity = round((float) max(0, (int) $jobOrder->quantity), 2);
        } else {
            $plannedWaste = round(($setupWaste * $passes) + ($netSheets * $runWasteRate), 2);
            $plannedQuantity = round($netSheets + $plannedWaste, 2);
        }

        $setupMinutes = (int) ceil(max(0.0, (float) $machine->setup_time_minutes) * $passes);
        $runMinutes = $this->calculateRunMinutes($machine, $component, $plannedQuantity, $passesPerSignature, $signatures);
        $totalMinutes = $setupMinutes + $runMinutes;

        $hourlyRate = max(0.0, (float) $machine->hourly_cost) + max(0.0, (float) $machine->electricity_cost);
        $plannedMachineCost = round(($totalMinutes / 60) * $hourlyRate, 2);

        return [
            'operation_type' => $resolvedOperation,
            'planned_rounds' => $passes,
            'planned_plates' => $plates,
            'planned_waste_sheets' => $plannedWaste,
            'planned_quantity' => $plannedQuantity,
            'planned_setup_minutes' => $setupMinutes,
            'planned_run_minutes' => $runMinutes,
            'planned_minutes' => $totalMinutes,
            'planned_machine_cost' => $plannedMachineCost,
            'duration_label' => self::formatMinutes($totalMinutes),
        ];
    }

    /**
     * @param  Collection<int, Machine>|null  $machines
     * @return Collection<int, Machine>
     */
    public function compatibleMachines(
        ?JobOrderComponent $component = null,
        ?string $operationType = null,
        ?Collection $machines = null,
    ): Collection {
        $pool = ($machines ?? Machine::query()->where('is_active', true)->orderBy('name')->get());

        return $pool->filter(fn (Machine $machine): bool => $this->isMachineCompatible($machine, $component, $operationType))->values();
    }

    public function isMachineCompatible(
        Machine $machine,
        ?JobOrderComponent $component = null,
        ?string $operationType = null,
    ): bool {
        if (! $machine->is_active) {
            return false;
        }

        if ($operationType !== null && $operationType !== '' && $this->operationTypeForMachine($machine) !== $operationType) {
            return false;
        }

        if (! $component) {
            return true;
        }

        $supported = array_values(array_filter(array_map(
            static fn (mixed $value): string => strtolower(trim((string) $value)),
            is_array($machine->supported_materials) ? $machine->supported_materials : [],
        )));

        if ($supported !== []) {
            $component->loadMissing('inventoryItem');
            $category = strtolower(trim((string) ($component->inventoryItem?->category ?? '')));
            $itemId = (string) ($component->inventory_item_id ?? '');

            if (! in_array($category, $supported, true) && ($itemId === '' || ! in_array($itemId, $supported, true))) {
                return false;
            }
        }

        $sheetWidth = (float) ($component->flat_width ?? 0);
        $sheetHeight = (float) ($component->flat_height ?? 0);
        $maxWidth = (float) ($machine->max_sheet_width_mm ?? 0);
        $maxHeight = (float) ($machine->max_sheet_height_mm ?? 0);

        if ($sheetWidth > 0 && $sheetHeight > 0 && $maxWidth > 0 && $maxHeight > 0) {
            $fitsNormal = $sheetWidth <= $maxWidth && $sheetHeight <= $maxHeight;
            $fitsRotated = $sheetHeight <= $maxWidth && $sheetWidth <= $maxHeight;

            if (! $fitsNormal && ! $fitsRotated) {
                return false;
            }
        }

        return true;
    }

    public function operationTypeForMachine(?Machine $machine): string
    {
        return match ($machine?->operation_type) {
            'printing' => 'printing',
            'cutting' => 'cutting',
            'laminating' => 'lamination',
            'die_cutting', 'kiss_cutting' => 'die_cutting',
            'folding' => 'folding',
            'stitching', 'perfect_binding', 'collating', 'case_making', 'sewing' => 'binding',
            'folder_gluer', 'hard_cover_gluing' => 'gluing',
            default => 'finishing',
        };
    }

    /**
     * @param  iterable<int, Machine>  $machines
     * @param  iterable<int, array{machine_id: int|null, planned_minutes: int|float, job_order_id?: int|null, scheduled_date?: string|CarbonInterface|null}>  $items
     * @return list<array{
     *     machine_id: int,
     *     machine_name: string,
     *     booked_minutes: int,
     *     capacity_minutes: int,
     *     booked_hours: float,
     *     capacity_hours: float,
     *     percent: float,
     *     is_overbooked: bool,
     *     late_risk_count: int,
     *     duration_label: string,
     *     capacity_label: string,
     * }>
     */
    public function capacitySummary(iterable $machines, iterable $items): array
    {
        $itemsByMachine = [];
        $jobOrderIds = [];

        foreach ($items as $item) {
            $machineId = (int) ($item['machine_id'] ?? 0);
            if ($machineId < 1) {
                continue;
            }
            $itemsByMachine[$machineId][] = $item;
            if (! empty($item['job_order_id'])) {
                $jobOrderIds[] = (int) $item['job_order_id'];
            }
        }

        $dueDates = $jobOrderIds === []
            ? collect()
            : JobOrder::query()
                ->whereIn('id', array_values(array_unique($jobOrderIds)))
                ->get(['id', 'production_due_date', 'due_date'])
                ->mapWithKeys(fn (JobOrder $job): array => [$job->id => $job->production_due_date ?? $job->due_date]);

        $summaries = [];
        foreach ($machines as $machine) {
            $machineItems = $itemsByMachine[$machine->id] ?? [];
            $bookedMinutes = (int) round(array_sum(array_map(
                static fn (array $row): float => max(0.0, (float) ($row['planned_minutes'] ?? 0)),
                $machineItems,
            )));
            $capacityMinutes = max(1, (int) ($machine->weekly_capacity_minutes ?: 2640));
            $percent = round(($bookedMinutes / $capacityMinutes) * 100, 1);

            $lateRiskCount = 0;
            foreach ($machineItems as $row) {
                $scheduled = $row['scheduled_date'] ?? null;
                $due = isset($row['job_order_id']) ? $dueDates->get((int) $row['job_order_id']) : null;
                if ($scheduled && $due && Carbon::parse($scheduled)->startOfDay()->gt($due->copy()->startOfDay())) {
                    $lateRiskCount++;
                }
            }

            $summaries[] = [
                'machine_id' => $machine->id,
                'machine_name' => $machine->name,
                'booked_minutes' => $bookedMinutes,
                'capacity_minutes' => $capacityMinutes,
                'booked_hours' => round($bookedMinutes / 60, 2),
                'capacity_hours' => round($capacityMinutes / 60, 2),
                'percent' => $percent,
                'is_overbooked' => $bookedMinutes > $capacityMinutes,
                'late_risk_count' => $lateRiskCount,
                'duration_label' => self::formatMinutes($bookedMinutes),
                'capacity_label' => self::formatMinutes($capacityMinutes),
            ];
        }

        return $summaries;
    }

    public static function formatMinutes(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $hours = intdiv($minutes, 60);
        $remaining = $minutes % 60;

        if ($hours === 0) {
            return "{$remaining}m";
        }

        if ($remaining === 0) {
            return "{$hours}h";
        }

        return "{$hours}h {$remaining}m";
    }

    private function calculateSignatures(bool $isPrinting, int $pages, JobOrder $jobOrder, ?JobOrderComponent $component): int
    {
        if (! $isPrinting || $pages <= 0) {
            return 1;
        }

        $signaturePages = $this->resolveSignaturePages($jobOrder, $component);

        return max(1, (int) ceil($pages / $signaturePages));
    }

    private function calculatePasses(Machine $machine, bool $isPrinting, int $colorsFront, int $colorsBack, int $signatures = 1): int
    {
        $colorUnits = (int) ($machine->color_units ?? 0);
        if (! $isPrinting || $colorUnits < 1) {
            return 1;
        }

        $perfecting = max(0, (int) ($machine->perfecting_colors_per_side ?? 0));
        if ($colorsBack > 0 && $perfecting > 0 && max($colorsFront, $colorsBack) <= $perfecting) {
            $passesPerSignature = 1;
        } else {
            $frontPasses = $colorsFront > 0 ? (int) ceil($colorsFront / $colorUnits) : 0;
            $backPasses = $colorsBack > 0 ? (int) ceil($colorsBack / $colorUnits) : 0;
            $passesPerSignature = max(1, $frontPasses + $backPasses);
        }

        return $passesPerSignature * max(1, $signatures);
    }

    private function calculateRunMinutes(
        Machine $machine,
        ?JobOrderComponent $component,
        float $plannedQuantity,
        int $passesPerSignature,
        int $signatures,
    ): int {
        $speed = (float) $machine->production_speed;
        if ($speed <= 0) {
            return 0;
        }

        $speedUnit = (string) ($machine->speed_unit ?? 'sheets_per_hour');
        $runQuantity = $plannedQuantity * max(1, $passesPerSignature);
        if ($speedUnit === 'm2_per_hour' && $component && (float) $component->flat_width > 0 && (float) $component->flat_height > 0) {
            $runQuantity *= ((float) $component->flat_width * (float) $component->flat_height) / 1_000_000;
        } elseif ($speedUnit === 'm2_per_minute' && $component && (float) $component->flat_width > 0 && (float) $component->flat_height > 0) {
            $runQuantity *= ((float) $component->flat_width * (float) $component->flat_height) / 1_000_000;
        }

        $rawMinutes = match ($speedUnit) {
            'sheets_per_minute', 'products_per_minute', 'm2_per_minute' => $runQuantity / $speed,
            default => ($runQuantity / $speed) * 60,
        };

        $runMinutes = (int) ceil(round($rawMinutes, 6));
        $minimumRunMinutes = (int) ceil(max(0.0, (float) ($machine->minimum_run_minutes ?? 0)));
        if ($minimumRunMinutes > 0 && $runQuantity > 0) {
            $runMinutes = max($runMinutes, $minimumRunMinutes * max(1, $signatures));
        }

        return $runMinutes;
    }

    private function calculatePlates(
        JobOrder $jobOrder,
        ?JobOrderComponent $component,
        bool $isPrinting,
        int $colorsFront,
        int $colorsBack,
        int $pages,
    ): int {
        if (! $isPrinting || $jobOrder->reuse_tooling) {
            return 0;
        }

        $basePlates = $colorsFront + $colorsBack;
        if ($basePlates === 0) {
            return 0;
        }

        if ($pages > 0) {
            $signaturePages = $this->resolveSignaturePages($jobOrder, $component);
            $signatures = max(1, (int) ceil($pages / $signaturePages));

            return $basePlates * $signatures;
        }

        return $basePlates;
    }

    private function resolveSignaturePages(JobOrder $jobOrder, ?JobOrderComponent $component): int
    {
        if ($jobOrder->cost_estimate_id) {
            $services = $jobOrder->relationLoaded('costEstimate')
                ? $jobOrder->costEstimate?->services
                : $jobOrder->costEstimate()->first(['id', 'services'])?->services;
            $estimateComponents = is_array($services) ? ($services['components'] ?? []) : [];
            $isTextComponent = $component && str_contains(strtolower($component->name), 'text');

            foreach (array_values(is_array($estimateComponents) ? $estimateComponents : []) as $row) {
                if (! is_array($row) || (int) ($row['signature_pages'] ?? 0) < 1) {
                    continue;
                }
                if ($component && isset($row['name']) && strcasecmp((string) $row['name'], $component->name) === 0) {
                    return (int) $row['signature_pages'];
                }
            }

            if ($isTextComponent) {
                foreach (array_values(is_array($estimateComponents) ? $estimateComponents : []) as $row) {
                    if (is_array($row) && ($row['role'] ?? null) === 'text' && (int) ($row['signature_pages'] ?? 0) > 0) {
                        return (int) $row['signature_pages'];
                    }
                }
            }
        }

        return 16;
    }
}
