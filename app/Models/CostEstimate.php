<?php

namespace App\Models;

use App\Services\Costing\CostingResult;
use App\Support\SequentialNumber;
use Database\Factories\CostEstimateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class CostEstimate extends Model
{
    /** @use HasFactory<CostEstimateFactory> */
    use HasFactory;

    protected $fillable = [
        'estimate_number',
        'job_type',
        'partner_id',
        'parent_job_order_id',
        'reuse_tooling',
        'artwork_id',
        'dieline_id',
        'description',
        'quantity',
        'deadline',
        'services',
        'remarks',
        'subtotal',
        'overhead_amount',
        'profit_amount',
        'discount_amount',
        'vat_rate',
        'tax_amount',
        'total',
        'unit_price',
        'margin_percent',
        'formula_version',
        'settings_snapshot',
        'status',
        'finalized_at',
        'calculation_snapshot',
        'price_comparison',
        'currency_code',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'partner_id' => 'integer',
            'parent_job_order_id' => 'integer',
            'reuse_tooling' => 'boolean',
            'artwork_id' => 'integer',
            'dieline_id' => 'integer',
            'quantity' => 'integer',
            'deadline' => 'date',
            'services' => 'array',
            'subtotal' => 'decimal:2',
            'overhead_amount' => 'decimal:2',
            'profit_amount' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'vat_rate' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'unit_price' => 'decimal:6',
            'margin_percent' => 'decimal:2',
            'settings_snapshot' => 'array',
            'finalized_at' => 'datetime',
            'calculation_snapshot' => 'array',
            'price_comparison' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (CostEstimate $costEstimate): void {
            if (blank($costEstimate->estimate_number)) {
                $year = now()->format('Y');
                $costEstimate->estimate_number = SequentialNumber::next(
                    lockName: "cost_estimates:{$year}",
                    modelClass: self::class,
                    column: 'estimate_number',
                    prefix: "CE-{$year}-",
                    padding: 6,
                    likePattern: "CE-{$year}-%",
                );
            }
        });
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function parentJobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class, 'parent_job_order_id');
    }

    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class);
    }

    public function dieline(): BelongsTo
    {
        return $this->belongsTo(Dieline::class);
    }

    public function inputs(): HasMany
    {
        return $this->hasMany(CostEstimateInput::class);
    }

    public function lines(): HasMany
    {
        return $this->hasMany(CostEstimateLine::class)->orderBy('sort');
    }

    public function proformaItem(): HasOne
    {
        return $this->hasOne(ProformaItem::class);
    }

    public function proforma(): HasOne
    {
        return $this->hasOne(Proforma::class);
    }

    public function isEditable(): bool
    {
        return $this->status === 'draft';
    }

    /**
     * @param  array<string, mixed>  $line
     */
    public static function isToolingLine(array $line): bool
    {
        if (in_array($line['category'] ?? null, ['Plate', 'Die', 'Tooling'], true)) {
            return true;
        }

        $inventoryCategory = $line['snapshot']['inventory']['category'] ?? null;
        $lineType = $line['snapshot']['line_type'] ?? null;

        return in_array($inventoryCategory, ['plate', 'die'], true)
            || in_array($lineType, ['plate', 'die'], true)
            || ($line['snapshot']['cost_source'] ?? null) === 'reuse_tooling';
    }

    /**
     * @return array{
     *     previous_job_order_number: string,
     *     previous_unit_price: float|null,
     *     current_unit_price: float|null,
     *     material_delta_percent: float|null,
     *     currency_code: string|null,
     * }|null
     */
    public function priceComparisonSummary(?CostingResult $current = null, ?int $currentQuantity = null): ?array
    {
        $comparison = $this->price_comparison;

        if (! $this->parent_job_order_id || ! is_array($comparison)) {
            return null;
        }

        $quantity = max(1, $currentQuantity ?? (int) $this->quantity);
        $previousUnitPrice = isset($comparison['previous_unit_price']) && $comparison['previous_unit_price'] !== null
            ? (float) $comparison['previous_unit_price']
            : null;
        $currentUnitPrice = $current
            ? ($current->isComplete() ? $current->unitPrice : null)
            : ((float) $this->unit_price > 0 ? (float) $this->unit_price : null);

        $previousMaterialPerUnit = isset($comparison['previous_material_cost_per_unit'])
            ? (float) $comparison['previous_material_cost_per_unit']
            : null;

        $currentLines = $current ? $current->lines : $this->lines->toArray();
        $materialTotal = 0.0;
        foreach ($currentLines as $line) {
            if (($line['category'] ?? null) !== 'Material' || self::isToolingLine($line)) {
                continue;
            }
            $materialTotal += (float) ($line['total'] ?? 0);
        }
        $currentMaterialPerUnit = $quantity > 0 ? $materialTotal / $quantity : 0.0;

        $materialDeltaPercent = null;
        $estimateReady = $current ? $current->isComplete() : (float) $this->unit_price > 0;
        if ($estimateReady && $previousMaterialPerUnit !== null && $previousMaterialPerUnit > 0) {
            $materialDeltaPercent = round((($currentMaterialPerUnit - $previousMaterialPerUnit) / $previousMaterialPerUnit) * 100, 2);
        }

        return [
            'previous_job_order_number' => (string) ($comparison['previous_job_order_number'] ?? ''),
            'previous_unit_price' => $previousUnitPrice,
            'current_unit_price' => $currentUnitPrice,
            'material_delta_percent' => $materialDeltaPercent,
            'currency_code' => $current?->settingsSnapshot['currency_code'] ?? $comparison['currency_code'] ?? $this->currency_code,
        ];
    }
}
