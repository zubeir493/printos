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
            ->logAll()
            ->logOnlyDirty()
            ->useLogName('job_order');
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name', 'quantity', 'size', 'paper', 'deliverables', 'instructions',
        'designer_id', 'typist_id', 'proforma_id', 'proforma_task_id', 'output_inventory_item_id',
        'design_completed_at', 'production_completed_at', 'completed_at',
        'job_order_number',
        'cost_calc_file',
        'partner_id',
        'job_type',
        'production_mode',
        'uses_production_ticket', 'production_due_date', 'proof_due_date', 'production_warehouse_id',
        'cost_estimate_id', 'source_estimate_id', 'estimated_production_costs', 'actual_production_costs',
        'machine_plan', 'calculation_snapshot',
        'services',
        'submission_date',
        'due_date',
        'remarks',
        'advance_paid',
        'advance_amount',
        'subtotal',
        'tax_amount',
        'total',
        'status',
        'notified_late_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer', 'paper' => 'array', 'deliverables' => 'array',
            'design_completed_at' => 'datetime', 'production_completed_at' => 'datetime', 'completed_at' => 'datetime',
            'designer_id' => 'integer', 'typist_id' => 'integer', 'proforma_id' => 'integer', 'proforma_task_id' => 'integer', 'output_inventory_item_id' => 'integer',
            'id' => 'integer',
            'partner_id' => 'integer',
            'submission_date' => 'date',
            'due_date' => 'date',
            'uses_production_ticket' => 'boolean',
            'production_due_date' => 'date', 'proof_due_date' => 'date',
            'cost_estimate_id' => 'integer', 'source_estimate_id' => 'integer', 'production_warehouse_id' => 'integer',
            'recorded_output_quantity' => 'integer',
            'estimated_production_costs' => 'array', 'actual_production_costs' => 'array',
            'machine_plan' => 'array', 'calculation_snapshot' => 'array',
            'cost_reviewed_at' => 'datetime', 'stock_received_at' => 'datetime',
            'advance_amount' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
            'services' => 'json',
            'advance_paid' => 'boolean',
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

    public function legacyPaymentAllocations(): HasMany
    {
        return $this->hasMany(LegacyJobOrderPaymentAllocation::class, 'job_order_id');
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

    public function pricingIsLocked(): bool
    {
        $status = (string) $this->getRawOriginal('status');

        return filled($this->proforma_task_id) || ($status !== 'draft'
            && (! $this->uses_production_ticket || $status !== 'design' || $this->payments()->exists() || $this->invoices()->exists()));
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
        return $query->whereIn('status', ['design', 'production'])->whereNull('production_completed_at');
    }

    public function scopeClientReceivables(Builder $query): Builder
    {
        return $query->where('production_mode', 'make_to_order')->whereIn('status', ['design', 'production', 'completed']);
    }

    public function dispatches(): HasMany
    {
        return $this->hasMany(Dispatch::class);
    }

    public function salesInvoices(): HasMany
    {
        return $this->hasMany(SalesInvoice::class);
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

    public function payments(): MorphMany
    {
        return $this->morphMany(Payment::class, 'payable');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'order_id')
            ->where('order_type', 'job_order');
    }

    public function getPaidAmountAttribute(): float
    {
        if (! $this->legacy_job_order_group_id && array_key_exists('payments_sum_amount', $this->getAttributes())) {
            return (float) $this->getAttribute('payments_sum_amount');
        }

        $allocationTable = 'legacy_job_order_payment_allocations';
        $allocated = DB::table($allocationTable.' as allocations')
            ->join('payments', 'payments.id', '=', 'allocations.payment_id')
            ->where('allocations.job_order_id', $this->id)
            ->whereNull('payments.voided_at')
            ->whereNull('payments.deleted_at')
            ->sum('allocations.amount');

        $directPayments = $this->payments()->whereNull('voided_at')
            ->whereNotIn('payments.id', DB::table($allocationTable)->select('payment_id'))
            ->sum('payments.amount');

        return round((float) $allocated + (float) $directPayments, 2);
    }

    public function getBalanceAttribute(): float
    {
        return (float) ($this->total - $this->paid_amount);
    }

    public function scopePendingPayment($query)
    {
        return $query->whereRaw('job_orders.total > '.$this->paidAmountSql(), [self::class]);
    }

    public function scopeFullyPaid($query)
    {
        return $query->whereRaw('job_orders.total <= '.$this->paidAmountSql(), [self::class]);
    }

    private function paidAmountSql(): string
    {
        return <<<'SQL'
            (
                SELECT COALESCE(SUM(p.amount), 0)
                FROM payments p
                WHERE p.payable_id = job_orders.id
                    AND p.payable_type = ?
                    AND p.voided_at IS NULL
                    AND p.deleted_at IS NULL
                    AND NOT EXISTS (SELECT 1 FROM legacy_job_order_payment_allocations a WHERE a.payment_id = p.id)
            ) + (
                SELECT COALESCE(SUM(a.amount), 0)
                FROM legacy_job_order_payment_allocations a
                INNER JOIN payments p ON p.id = a.payment_id
                WHERE a.job_order_id = job_orders.id
                    AND p.voided_at IS NULL
                    AND p.deleted_at IS NULL
            )
            SQL;
    }

    public function scopeLate($query, CarbonInterface|string|null $date = null)
    {
        $date ??= today();

        return $query
            ->whereDate(DB::raw('COALESCE(production_due_date, CASE WHEN uses_production_ticket = 0 THEN submission_date END)'), '<', $date)
            ->whereNotIn('status', ['completed', 'cancelled'])->whereNull('production_completed_at');
    }

    public function recalculateTotals(): void
    {
        $subtotal = (float) $this->subtotal;
        $taxRate = $this->getTaxRate();
        $taxAmount = ($this->proforma_task_id || (string) $this->status !== 'draft') ? (float) $this->tax_amount : round($subtotal * $taxRate, 2);

        $this->updateQuietly([
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'total' => $subtotal + $taxAmount,
        ]);
    }

    private function getTaxRate(): float
    {
        $settings = Setting::getSettings();

        return $settings->vat_enabled ? (float) $settings->vat_rate / 100 : 0.0;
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

    public function isFullyPaid(): bool
    {
        return $this->balance <= 0.001;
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

    public function getProductionStatusAttribute(): string
    {
        return (string) $this->status === 'cancelled' ? 'cancelled'
            : ($this->production_completed_at || (string) $this->status === 'completed' ? 'completed' : (string) $this->status);
    }

    public function getDeliveredQuantityAttribute(): float
    {
        if (array_key_exists('delivered_quantity_sum', $this->getAttributes())) {
            return (float) $this->getAttribute('delivered_quantity_sum');
        }

        return (float) $this->dispatchItems()->whereHas('dispatch', fn (Builder $query) => $query->whereIn('status', ['completed', 'delivered']))->sum('quantity');
    }

    public function getFulfillmentStatusAttribute(): string
    {
        if ($this->isInternal()) {
            return $this->stock_received_at || (string) $this->status === 'completed' ? 'received' : 'pending receipt';
        }
        if ($this->delivered_quantity >= $this->quantity && $this->quantity > 0) {
            return 'delivered';
        }

        return $this->delivered_quantity > 0 ? 'partially delivered' : 'pending delivery';
    }

    public function getFinancialStatusAttribute(): string
    {
        if ($this->isInternal()) {
            return 'not applicable';
        }
        if ((string) $this->status === 'draft' && (float) $this->subtotal <= 0) {
            return 'price pending';
        }

        return $this->isFullyPaid() ? 'paid' : ($this->paid_amount > 0 ? 'partially paid' : 'payment pending');
    }

    public function getClosureStatusAttribute(): string
    {
        if ((string) $this->status === 'cancelled') {
            return 'cancelled';
        }

        return $this->production_status === 'completed'
            && ($this->isInternal() ? $this->fulfillment_status === 'received' : $this->fulfillment_status === 'delivered' && $this->isFullyPaid())
            ? 'closed' : 'open';
    }

    public function scopeManufacturingCompleted(Builder $query): Builder
    {
        return $query->where('status', '!=', 'cancelled')->where(fn (Builder $jobs) => $jobs->where('status', 'completed')->orWhereNotNull('production_completed_at'));
    }

    public function scopeGroupByProductionStatus(Builder $query): Builder
    {
        return $query->selectRaw("CASE WHEN status != 'cancelled' AND production_completed_at IS NOT NULL THEN 'completed' ELSE status END AS manufacturing_state")
            ->groupBy('manufacturing_state');
    }

    public function scopeForProductionStatus(Builder $query, string $status): Builder
    {
        if ($status === 'completed') {
            return $query->manufacturingCompleted();
        }

        return $query->where('status', $status)->when($status !== 'cancelled', fn (Builder $jobs) => $jobs->whereNull('production_completed_at'));
    }

    public function scopeRepeatable(Builder $query): Builder
    {
        return $query->where(fn (Builder $jobs) => $jobs->whereIn('status', ['completed', 'cancelled'])->orWhereNotNull('production_completed_at'));
    }

    public function isRepeatable(): bool
    {
        return in_array((string) $this->status, ['completed', 'cancelled'], true) || filled($this->production_completed_at);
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
            if (! in_array($type, ['artwork', 'text_file', 'dieline'], true) || $label === '') {
                return false;
            }
            if ($type === 'dieline') {
                if (! $this->hasLinkedDieline()) {
                    return false;
                }

                continue;
            }
            $files = $type === 'artwork' ? $this->artworks() : $this->textFiles();
            if (! $files->where('is_approved', true)->where('deliverable', $label)->exists()) {
                return false;
            }
        }

        return true;
    }

    public function hasLinkedDieline(): bool
    {
        return $this->dielines()->exists() || filled(data_get($this->services, 'product.dieline_id'));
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
            $hasMissingFile = collect($this->deliverables)->contains(function (mixed $deliverable): bool {
                if (! is_array($deliverable)) {
                    return true;
                }
                $type = $deliverable['type'] ?? null;
                $label = trim((string) ($deliverable['label'] ?? ''));
                if ($type === 'dieline') {
                    return $label === '';
                }
                if (! in_array($type, ['artwork', 'text_file'], true) || $label === '') {
                    return true;
                }
                $files = $type === 'artwork' ? $this->artworks() : $this->textFiles();

                return ! $files->where('is_approved', true)->where('deliverable', $label)->exists();
            });
            $hasMissingDieline = collect($this->deliverables)->contains(
                fn (mixed $deliverable): bool => is_array($deliverable) && ($deliverable['type'] ?? null) === 'dieline'
            ) && ! $this->hasLinkedDieline();

            if ($hasMissingFile) {
                $issues[] = 'Approve all required artwork and text files.';
            }
            if ($hasMissingDieline) {
                $issues[] = 'Link a dieline for each required dieline deliverable.';
            }
        }
        if (! $this->uses_production_ticket) {
            return $issues;
        }
        if (in_array($this->job_type, ['packages', 'books', 'labels', 'stickers'], true) && ($this->services['costing_version'] ?? null) === 'sheetfed-v2'
            && (! $this->calculation_snapshot || ! empty($this->calculation_snapshot['diagnostics'])
                || ($this->calculation_snapshot['layout_verified'] ?? true) === false)) {
            $issues[] = 'Have estimating confirm the production setup.';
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
            if ($this->estimated_production_costs === null || ! $this->cost_reviewed_at) {
                $issues[] = 'Have Finance or Admin approve the estimated production cost.';
            }
            if ((float) $this->subtotal <= 0) {
                $issues[] = 'Record the agreed customer price.';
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
        return $this->materialsSummaryFor();
    }

    /**
     * Compute material requirements, issues, authorized availability, and shortages.
     *
     * @return list<array<string, mixed>>
     */
    public function materialsSummaryFor(?int $warehouseId = null): array
    {
        if ($warehouseId !== null) {
            WarehouseAccess::authorize($warehouseId);
        }

        $allPaper = collect($this->paper ?? []);
        $uniqueMaterialIds = $allPaper->pluck('inventory_item_id')->unique()->filter()->values()->toArray();

        if (empty($uniqueMaterialIds)) {
            return [];
        }

        // 1. Bulk fetch all relevant Inventory Items
        $items = InventoryItem::whereIn('id', $uniqueMaterialIds)->get()->keyBy('id');
        $balancesQuery = InventoryBalance::query()->whereIn('inventory_item_id', $uniqueMaterialIds);

        if ($warehouseId !== null) {
            $balancesQuery->where('warehouse_id', $warehouseId);
        } else {
            $balancesQuery->whereIn('warehouse_id', WarehouseAccess::warehouses()->select('warehouses.id'));
        }

        $stock = $balancesQuery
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

            $planned = (float) $allPaper->where('inventory_item_id', $itemId)->sum('required_quantity');
            $reserved = (float) $allPaper->where('inventory_item_id', $itemId)->sum('reserve_quantity');
            $required = (float) ($planned + $reserved);

            // Calculate issued quantity from bulk movements
            $itemMovements = $movements->get($itemId, collect());
            $issued = round(abs((float) $itemMovements->sum('quantity')), 4);

            $overconsumed = (float) max(0, $issued - $required);
            $remaining = (float) max(0, $required - $issued);
            $available = (float) ($stock[$itemId] ?? 0);
            $shortage = (float) max(0, $required - $issued - $available);
            $completion = $required > 0 ? min(100, ($issued / $required) * 100) : 0.0;

            $summary[] = [
                'material_name' => $item->name,
                'unit' => $item->unit,
                'planned' => $planned,
                'reserved' => $reserved,
                'required' => $required,
                'issued' => $issued,
                'remaining' => $remaining,
                'available' => $available,
                'shortage' => $shortage,
                'overconsumed' => $overconsumed,
                'completion' => round($completion, 2),
                // Purchase-unit display fields
                'purchase_unit' => $item->hasPurchaseUnit() ? $item->purchase_unit : $item->unit,
                'remaining_purchase_qty' => $item->hasPurchaseUnit()
                    ? round($item->toPurchaseUnits($remaining), 4)
                    : $remaining,
                'shortage_purchase_qty' => $item->hasPurchaseUnit()
                    ? round($item->toPurchaseUnits($shortage), 4)
                    : $shortage,
                'price_per_purchase_unit' => $item->pricePerPurchaseUnit(),
                'inventory_item_id' => $itemId,
            ];
        }

        return $summary;
    }
}
