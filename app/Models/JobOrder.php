<?php

namespace App\Models;

use App\Observers\JobOrderObserver;
use App\Services\JobOrders\JobOrderWorkflow;
use App\States\JobOrder\JobOrderState;
use App\Support\WarehouseAccess;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\ModelStates\HasStates;

#[ObservedBy(JobOrderObserver::class)]
class JobOrder extends Model
{
    use HasFactory;
    use HasStates;
    use LogsActivity;
    use SoftDeletes;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['name', 'quantity', 'priority', 'production_due_date', 'status', 'designer_id', 'typist_id', 'production_completed_at'])
            ->logOnlyDirty()
            ->useLogName('job_order');
    }

    private const LEGACY_FINANCIAL_COLUMNS = ['selling_price', 'cost_sheet', 'estimated_cost', 'margin',
        'unit_price', 'total_price', 'vat_amount', 'discount_amount', 'subtotal', 'total', 'advance_amount', 'advance_paid', 'tax_amount', 'paid_amount', 'balance', 'payments', 'payment_status', 'payments_sum_amount',
        'estimated_production_costs', 'actual_production_costs', 'cost_reviewed_at', 'cost_reviewed_by', 'cost_calc_file',
    ];

    private const SPEC_FIELDS = ['paper', 'services', 'deliverables', 'spec_snapshot'];

    protected $hidden = [
        ...self::LEGACY_FINANCIAL_COLUMNS,
        'partner', 'outputInventoryItem', 'productionMovements', 'materialMovements',
        'proforma_id', 'proforma_task_id', 'cost_estimate_id', 'salesOrder', 'salesOrderItem', 'costEstimate', 'proforma', 'proformaTask', 'legacyGroup',
    ];

    /** Legacy billing and stock valuation columns belong to accounting only. */
    public function setRawAttributes(array $attributes, $sync = false): static
    {
        foreach (self::SPEC_FIELDS as $key) {
            if (isset($attributes[$key]) && is_string($attributes[$key])) {
                $spec = json_decode($attributes[$key], true);
                if (is_array($spec)) {
                    $attributes[$key] = json_encode(self::technicalData($spec), JSON_THROW_ON_ERROR);
                }
            }
        }

        return parent::setRawAttributes(array_diff_key($attributes, array_flip(self::LEGACY_FINANCIAL_COLUMNS)), $sync);
    }

    public function setAttribute($key, $value): mixed
    {
        if (in_array($key, self::LEGACY_FINANCIAL_COLUMNS, true)) {
            return $this;
        }

        if (in_array($key, self::SPEC_FIELDS, true) && is_array($value)) {
            $value = self::technicalData($value);
        }

        return parent::setAttribute($key, $value);
    }

    /** @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    private static function technicalData(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/(?:^|_)(?:price|prices|cost|costs|amount|margin|markup|payment|discount|subtotal|vat|tax)(?:_|$)|^(?:rate|total)$|_rate$/i', $key)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = self::technicalData($value);
            }
        }

        return $data;
    }

    protected $fillable = [
        'sales_order_id', 'sales_order_item_id', 'parent_job_order_id', 'is_repeat', 'reuse_tooling', 'priority', 'finishing_summary', 'spec_snapshot', 'artwork_id', 'dieline_id', 'proof_status',
        'name', 'quantity', 'size', 'paper', 'deliverables', 'instructions',
        'designer_id', 'typist_id', 'proforma_id', 'proforma_task_id', 'output_inventory_item_id',
        'design_completed_at', 'production_completed_at', 'completed_at',
        'job_order_number',
        'partner_id',
        'job_type',
        'production_mode',
        'uses_production_ticket', 'production_due_date', 'proof_due_date', 'production_warehouse_id',
        'cost_estimate_id',
        'services',
        'submission_date',
        'due_date',
        'remarks',
        'status',
        'notified_late_at',
    ];

    protected function casts(): array
    {
        return [
            'finishing_summary' => 'array', 'spec_snapshot' => 'array', 'is_repeat' => 'boolean', 'reuse_tooling' => 'boolean', 'quantity' => 'integer', 'paper' => 'array', 'deliverables' => 'array',
            'design_completed_at' => 'datetime', 'production_completed_at' => 'datetime', 'completed_at' => 'datetime',
            'designer_id' => 'integer', 'typist_id' => 'integer', 'proforma_id' => 'integer', 'proforma_task_id' => 'integer', 'output_inventory_item_id' => 'integer',
            'id' => 'integer',
            'partner_id' => 'integer',
            'submission_date' => 'date',
            'due_date' => 'date',
            'uses_production_ticket' => 'boolean',
            'production_due_date' => 'date', 'proof_due_date' => 'date',
            'cost_estimate_id' => 'integer', 'production_warehouse_id' => 'integer',
            'parent_job_order_id' => 'integer', 'artwork_id' => 'integer', 'dieline_id' => 'integer',
            'recorded_output_quantity' => 'integer',
            'stock_received_at' => 'datetime',
            'services' => 'json',
            'status' => JobOrderState::class,
            'notified_late_at' => 'datetime',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function proforma(): BelongsTo
    {
        return $this->belongsTo(Proforma::class);
    }

    public function proformaTask(): BelongsTo
    {
        return $this->belongsTo(ProformaTask::class);
    }

    public function legacyGroup(): BelongsTo
    {
        return $this->belongsTo(LegacyJobOrderGroup::class, 'legacy_job_order_group_id');
    }

    public function designer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'designer_id');
    }

    public function typist(): BelongsTo
    {
        return $this->belongsTo(User::class, 'typist_id');
    }

    public function outputInventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'output_inventory_item_id');
    }

    public function costEstimate(): BelongsTo
    {
        return $this->belongsTo(CostEstimate::class);
    }

    public function productionWarehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class, 'production_warehouse_id');
    }

    public function isInternal(): bool
    {
        return $this->production_mode === 'make_to_stock';
    }

    public function requiresCostedStockReceipt(): bool
    {
        return $this->uses_production_ticket && $this->isInternal();
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function salesOrderItem(): BelongsTo
    {
        return $this->belongsTo(SalesOrderItem::class);
    }

    public function parentJobOrder(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_job_order_id');
    }

    public function reorders(): HasMany
    {
        return $this->hasMany(self::class, 'parent_job_order_id');
    }

    public function artwork(): BelongsTo
    {
        return $this->belongsTo(Artwork::class);
    }

    public function dieline(): BelongsTo
    {
        return $this->belongsTo(Dieline::class);
    }

    public function components(): HasMany
    {
        return $this->hasMany(JobOrderComponent::class)->orderBy('sort')->orderBy('id');
    }

    public function dispatchItems(): HasMany
    {
        return $this->hasMany(DispatchItem::class);
    }

    public function productionPlanItems(): HasMany
    {
        return $this->hasMany(ProductionPlanItem::class);
    }

    public function textFiles(): HasMany
    {
        return $this->hasMany(TextFile::class);
    }

    public function dielines(): HasMany
    {
        return $this->hasMany(Dieline::class);
    }

    public function productionMovements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'reference')->where('type', 'production_output');
    }

    public function scopeInProgress(Builder $query): Builder
    {
        return $query->whereIn('status', ['design', 'production']);
    }

    public function dispatches(): HasMany
    {
        return $this->hasMany(Dispatch::class);
    }

    public function materialMovements(): MorphMany
    {
        return $this->morphMany(StockMovement::class, 'reference');
    }

    public function materialRequests(): HasMany
    {
        return $this->hasMany(MaterialRequest::class);
    }

    public function artworks(): HasMany
    {
        return $this->hasMany(Artwork::class);
    }

    public function scopeLate($query, CarbonInterface|string|null $date = null)
    {
        $date ??= today();

        return $query
            ->whereDate(DB::raw('COALESCE(production_due_date, CASE WHEN uses_production_ticket = 0 THEN submission_date END)'), '<', $date)
            ->whereNotIn('status', ['completed', 'cancelled']);
    }

    public function issuedQuantityFor($itemId): float
    {
        $sum = (float) StockMovement::where(function ($query) {
            $query->where('type', 'consumption')
                ->orWhere('type', 'material_return');
        })
            ->where('reference_type', self::class)
            ->where('reference_id', $this->id)
            ->where('inventory_item_id', $itemId)
            ->sum('quantity');

        return round(abs($sum), 4);
    }

    public function issuedBalanceByWarehouse(): Collection
    {
        return StockMovement::where(function ($query) {
            $query->where('type', 'consumption')
                ->orWhere('type', 'material_return');
        })
            ->where('reference_type', self::class)
            ->where('reference_id', $this->id)
            ->select('warehouse_id', 'inventory_item_id')
            ->selectRaw('SUM(quantity) as net_quantity')
            ->groupBy('warehouse_id', 'inventory_item_id')
            ->get()
            ->groupBy('warehouse_id');
    }

    public function overConsumedQuantity($itemId): float
    {
        $required = collect();

        foreach ($this->paper ?? [] as $material) {
            if ($material['inventory_item_id'] == $itemId) {
                $required->push(($material['required_quantity'] ?? 0) + ($material['reserve_quantity'] ?? 0));
            }
        }

        $issued = $this->issuedQuantityFor($itemId);

        return max(0, $issued - $required->sum());
    }

    public function materialsCompletionPercentage(): float
    {
        $summary = $this->materials_summary;

        if (empty($summary)) {
            return 0;
        }

        $totalRequired = collect($summary)->sum('required');
        $totalIssued = collect($summary)->sum('issued');

        if ($totalRequired == 0) {
            return 0;
        }

        return ($totalIssued / $totalRequired) * 100;
    }

    public function syncCompletionStatus(): bool
    {
        return app(JobOrderWorkflow::class)->sync($this);
    }

    public function updateStatus(): void
    {
        $this->syncCompletionStatus();
    }

    public function productionIsComplete(): bool
    {
        return $this->quantity > 0 && $this->produced_quantity >= $this->quantity
            && (empty($this->deliverables) || $this->isReadyForProduction());
    }

    public function canComplete(): bool
    {
        return $this->productionIsComplete() && (! $this->requiresCostedStockReceipt() || filled($this->stock_received_at));
    }

    public function getProducedQuantityAttribute(): float
    {
        if ($this->requiresCostedStockReceipt()) {
            return (float) $this->recorded_output_quantity;
        }

        if ($this->relationLoaded('productionMovements')) {
            return (float) $this->productionMovements->sum('quantity');
        }

        if (array_key_exists('production_movements_sum_quantity', $this->getAttributes())) {
            return (float) $this->getAttribute('production_movements_sum_quantity');
        }

        return (float) $this->productionMovements()->sum('quantity');
    }

    public function getRemainingProductionQuantityAttribute(): float
    {
        return max(0, (float) $this->quantity - $this->produced_quantity);
    }

    public function getRemainingQuantityAttribute(): float
    {
        return max(0, $this->produced_quantity - (float) $this->dispatchItems()->sum('quantity'));
    }

    /** @return array<string, string> */
    public function deliverableOptionsForType(string $type): array
    {
        return collect($this->deliverables ?? [])->filter(fn ($item): bool => is_array($item)
            && ($item['type'] ?? null) === $type && filled($item['label'] ?? null))
            ->mapWithKeys(fn (array $item): array => [$item['label'] => $item['label']])->all();
    }

    public function isReadyForProduction(): bool
    {
        if (empty($this->deliverables)) {
            return $this->artworks()->where('is_approved', true)->exists()
                || $this->textFiles()->where('is_approved', true)->exists();
        }

        foreach ($this->deliverables as $deliverable) {
            $type = $deliverable['type'] ?? null;
            $label = trim((string) ($deliverable['label'] ?? ''));
            if (! in_array($type, ['artwork', 'text_file'], true) || $label === '') {
                return false;
            }
            $files = $type === 'artwork' ? $this->artworks() : $this->textFiles();
            if (! $files->where('is_approved', true)->where('deliverable', $label)->exists()) {
                return false;
            }
        }

        return true;
    }

    public function canStartProduction(): bool
    {
        return (string) $this->status === 'design' && $this->isReadyForProduction();
    }

    /** @return list<string> */
    public function productionReleaseIssues(): array
    {
        $issues = [];
        if (filled($this->deliverables) && ! $this->isReadyForProduction()) {
            $issues[] = 'Approve all required artwork and text files.';
        }
        if (! $this->uses_production_ticket) {
            return $issues;
        }
        if (blank($this->production_due_date)) {
            $issues[] = 'Set the production due date.';
        }
        if (blank($this->size)) {
            $issues[] = 'Enter the finished size in Specifications.';
        }
        if ($this->job_type === 'books' && (blank(data_get($this->services, 'binding_type')) || (int) data_get($this->services, 'page_no') < 1)) {
            $issues[] = 'Enter the page count and binding type in Specifications.';
        }
        if (! $this->isInternal() && ! $this->proforma_task_id) {
            if (! $this->partner_id) {
                $issues[] = 'Select the customer.';
            }
        }

        return $issues;
    }

    public function cancel(): void
    {
        app(JobOrderWorkflow::class)->transition($this, 'cancelled');
    }

    public function getMaterialsSummaryAttribute(): array
    {
        $allPaper = collect($this->paper ?? []);
        $uniqueMaterialIds = $allPaper->pluck('inventory_item_id')->unique()->filter()->toArray();

        if (empty($uniqueMaterialIds)) {
            return [];
        }

        // 1. Bulk fetch all relevant Inventory Items
        $items = InventoryItem::whereIn('id', $uniqueMaterialIds)->get()->keyBy('id');
        $stock = InventoryBalance::query()->whereIn('inventory_item_id', $uniqueMaterialIds)
            ->whereIn('warehouse_id', WarehouseAccess::warehouses()->select('warehouses.id'))
            ->selectRaw('inventory_item_id, SUM(quantity_on_hand) as available')
            ->groupBy('inventory_item_id')->pluck('available', 'inventory_item_id');

        // 2. Bulk fetch all relevant Stock Movements for this JO
        $movements = StockMovement::where(function ($query) {
            $query->where('type', 'consumption')
                ->orWhere('type', 'material_return');
        })
            ->where('reference_type', self::class)
            ->where('reference_id', $this->id)
            ->whereIn('inventory_item_id', $uniqueMaterialIds)
            ->get()
            ->groupBy('inventory_item_id');

        $summary = [];

        foreach ($uniqueMaterialIds as $itemId) {
            $item = $items->get($itemId);
            if (! $item) {
                continue;
            }

            $required = (float) $allPaper->where('inventory_item_id', $itemId)
                ->sum(fn ($p) => ($p['required_quantity'] ?? 0) + ($p['reserve_quantity'] ?? 0));

            // Calculate issued quantity from bulk movements
            $itemMovements = $movements->get($itemId, collect());
            $issued = round(abs((float) $itemMovements->sum('quantity')), 4);

            $overconsumed = max(0, $issued - $required);
            $remaining = max(0, $required - $issued);
            $completion = $required > 0 ? min(100, ($issued / $required) * 100) : 0;

            $summary[] = [
                'material_name' => $item->name,
                'unit' => $item->unit,
                'planned' => (float) $allPaper->where('inventory_item_id', $itemId)->sum('required_quantity'),
                'reserved' => (float) $allPaper->where('inventory_item_id', $itemId)->sum('reserve_quantity'),
                'required' => $required,
                'issued' => $issued,
                'remaining' => $remaining,
                'available' => (float) ($stock[$itemId] ?? 0),
                'shortage' => max(0, $required - $issued - (float) ($stock[$itemId] ?? 0)),
                'overconsumed' => $overconsumed,
                'completion' => round($completion, 2),
                // Purchase-unit display fields
                'purchase_unit' => $item->hasPurchaseUnit() ? $item->purchase_unit : $item->unit,
                'remaining_purchase_qty' => $item->hasPurchaseUnit()
                    ? round($item->toPurchaseUnits($remaining), 4)
                    : $remaining,
                'inventory_item_id' => $itemId,
            ];
        }

        return $summary;
    }
}
