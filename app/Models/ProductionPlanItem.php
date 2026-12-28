<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ProductionPlanItem extends Model
{
    public const array OPERATION_TYPES = [
        'prepress' => 'Prepress',
        'cutting' => 'Cutting',
        'printing' => 'Printing',
        'lamination' => 'Lamination',
        'die_cutting' => 'Die Cutting',
        'folding' => 'Folding',
        'binding' => 'Binding',
        'gluing' => 'Gluing',
        'finishing' => 'Finishing',
    ];

    protected $fillable = [
        'production_plan_id',
        'production_plan_machine_id',
        'machine_id',
        'job_order_id',
        'job_order_component_id',
        'operation_type',
        'scheduled_date',
        'planned_quantity',
        'planned_waste_sheets',
        'planned_plates',
        'planned_rounds',
        'planned_setup_minutes',
        'planned_run_minutes',
        'planned_minutes',
        'planned_machine_cost',
    ];

    protected function casts(): array
    {
        return [
            'scheduled_date' => 'date',
            'planned_quantity' => 'decimal:2',
            'planned_waste_sheets' => 'decimal:2',
            'planned_plates' => 'integer',
            'planned_rounds' => 'integer',
            'planned_setup_minutes' => 'integer',
            'planned_run_minutes' => 'integer',
            'planned_minutes' => 'integer',
            'planned_machine_cost' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $item): void {
            if ($item->production_plan_machine_id && (! $item->production_plan_id || ! $item->machine_id || $item->isDirty('production_plan_machine_id'))) {
                $planMachine = $item->relationLoaded('productionPlanMachine')
                    ? $item->productionPlanMachine
                    : ProductionPlanMachine::query()->find($item->production_plan_machine_id);

                if ($planMachine) {
                    $item->production_plan_id ??= $planMachine->production_plan_id;
                    $item->machine_id = $item->machine_id ?: $planMachine->machine_id;
                }
            }

            $setupMinutes = max(0, (int) $item->planned_setup_minutes);
            $runMinutes = max(0, (int) $item->planned_run_minutes);
            $componentTotal = $setupMinutes + $runMinutes;
            $shouldRecalculateMinutes = ($item->isDirty(['planned_setup_minutes', 'planned_run_minutes']) && ! $item->isDirty('planned_minutes'))
                || (($item->planned_minutes === null || (int) $item->planned_minutes === 0) && $componentTotal > 0);
            if ($shouldRecalculateMinutes) {
                $item->planned_minutes = $componentTotal;
            }

            if ($item->machine_id && (! $item->exists || $item->isDirty(['planned_minutes', 'machine_id']))) {
                $machine = $item->relationLoaded('machine') ? $item->machine : Machine::query()->find($item->machine_id);
                if ($machine) {
                    $hourlyRate = max(0.0, (float) $machine->hourly_cost) + max(0.0, (float) $machine->electricity_cost);
                    $item->planned_machine_cost = round(((int) $item->planned_minutes / 60) * $hourlyRate, 2);
                }
            }
        });
    }

    public function productionPlan(): BelongsTo
    {
        return $this->belongsTo(ProductionPlan::class);
    }

    public function productionPlanMachine(): BelongsTo
    {
        return $this->belongsTo(ProductionPlanMachine::class);
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    public function jobOrderComponent(): BelongsTo
    {
        return $this->belongsTo(JobOrderComponent::class);
    }

    public function reportItems(): HasMany
    {
        return $this->hasMany(ProductionReportItem::class);
    }

    public function isLateRisk(): bool
    {
        if (! $this->scheduled_date || ! $this->jobOrder) {
            return false;
        }

        $dueDate = $this->jobOrder->production_due_date ?? $this->jobOrder->due_date;
        if (! $dueDate) {
            return false;
        }

        return $this->scheduled_date->copy()->startOfDay()->gt($dueDate->copy()->startOfDay());
    }
}
