<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionReportItem extends Model
{
    public const array DOWNTIME_REASONS = [
        'power_outage' => 'Power Outage',
        'paper_jam' => 'Paper Jam',
        'plate_remake' => 'Plate Remake',
        'waiting_for_stock' => 'Waiting for Stock',
        'machine_maintenance' => 'Machine Maintenance',
        'color_adjustment' => 'Color Adjustment',
        'other' => 'Other',
    ];

    protected $fillable = [
        'production_report_machine_id',
        'production_plan_item_id',
        'date',
        'actual_quantity',
        'actual_waste_sheets',
        'plates_used',
        'rounds',
        'actual_minutes',
        'downtime_minutes',
        'downtime_reason',
        'is_completed',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'actual_quantity' => 'decimal:2',
            'actual_waste_sheets' => 'decimal:2',
            'plates_used' => 'integer',
            'rounds' => 'integer',
            'actual_minutes' => 'integer',
            'downtime_minutes' => 'integer',
            'is_completed' => 'boolean',
        ];
    }

    public function productionReportMachine(): BelongsTo
    {
        return $this->belongsTo(ProductionReportMachine::class);
    }

    public function productionPlanItem(): BelongsTo
    {
        return $this->belongsTo(ProductionPlanItem::class);
    }
}
