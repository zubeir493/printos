<?php

namespace App\Models;

use App\Support\SequentialNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class SalesOrder extends Model
{
    use LogsActivity;
    use SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_DEPOSIT_RECEIVED = 'deposit_received';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_VOID = 'void';

    /**
     * @return array<string, string>
     */
    public static function statusOptions(): array
    {
        return [
            'confirmed' => 'Confirmed', 'in_production' => 'In production', 'ready' => 'Ready', 'partially_delivered' => 'Partially delivered', 'cancelled' => 'Cancelled', self::STATUS_DRAFT => 'Draft',
            self::STATUS_DEPOSIT_RECEIVED => 'Deposit Received',
            self::STATUS_SUBMITTED => 'Submitted',
            self::STATUS_COMPLETED => 'Completed',
            self::STATUS_VOID => 'Void',
        ];
    }

    public static function statusLabel(?string $status): string
    {
        return self::statusOptions()[$status] ?? str((string) $status)->headline()->toString();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->useLogName('sales_order');
    }

    protected $fillable = [
        'proforma_id', 'promised_delivery_date', 'discount_amount', 'vat_rate', 'advance_required', 'fiscal_receipt_number', 'mor_irn', 'remarks', 'created_by',
        'order_number',
        'warehouse_id',
        'partner_id',
        'order_date',
        'due_date',
        'payment_mode',
        'payment_method',
        'bank_id',
        'payment_reference',
        'subtotal',
        'tax_amount',
        'total',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'proforma_id' => 'integer',
            'created_by' => 'integer',
            'warehouse_id' => 'integer',
            'partner_id' => 'integer',
            'bank_id' => 'integer',
            'order_date' => 'date', 'promised_delivery_date' => 'date', 'discount_amount' => 'decimal:2', 'vat_rate' => 'decimal:2', 'advance_required' => 'decimal:2',
            'due_date' => 'date',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'total' => 'decimal:2',
        ];
    }

    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    public function salesOrderItems(): HasMany
    {
        return $this->hasMany(SalesOrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function jobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class);
    }

    public function proforma(): BelongsTo
    {
        return $this->belongsTo(Proforma::class);
    }

    public function refreshPaymentStatus(): void
    {
        $paid = (int) round((float) $this->payments()->whereNull('voided_at')->sum('amount') * 100);
        $total = (int) round((float) $this->total * 100);
        $this->forceFill(['payment_status' => match (true) {
            $paid <= 0 => 'unpaid',
            $paid < $total => 'partial',
            default => 'paid',
        }])->saveQuietly();
    }

    public function scopeOverdue(Builder $query): Builder
    {
        $effective = Payment::query()->select('sales_order_id')->selectRaw('SUM(amount) as received')
            ->whereNotNull('sales_order_id')->whereNull('voided_at')->groupBy('sales_order_id');

        return $query->leftJoinSub($effective, 'receipts', 'receipts.sales_order_id', '=', 'sales_orders.id')
            ->select('sales_orders.*')->selectRaw('sales_orders.total - COALESCE(receipts.received,0) as outstanding')
            ->whereDate('due_date', '<', today())->whereNotIn('sales_orders.status', ['draft', 'void', 'cancelled'])
            ->whereRaw('sales_orders.total > COALESCE(receipts.received,0)');
    }

    public function getPaidAmountAttribute(): float
    {
        if (array_key_exists('payments_sum_amount', $this->getAttributes())) {
            return (float) $this->getAttribute('payments_sum_amount');
        }

        return (float) $this->payments()->whereNull('voided_at')->sum('amount');
    }

    public function getBalanceAttribute(): float
    {
        if (array_key_exists('balance', $this->getAttributes())) {
            return (float) $this->getRawOriginal('balance');
        }

        return (float) ($this->total - $this->paid_amount);
    }

    public function recalculateTotals(): void
    {
        $this->updateQuietly(self::calculateLineTotals($this->salesOrderItems()->get(['total', 'sales_tax_code']), (float) $this->discount_amount, (float) $this->vat_rate));
    }

    /** @param iterable<array|SalesOrderItem> $lines @return array{subtotal: float, tax_amount: float, total: float} */
    public static function calculateLineTotals(iterable $lines, float $discount = 0, ?float $rate = null): array
    {
        $settings = Setting::getSettings();
        $subtotal = 0.0;
        $taxable = 0.0;
        foreach ($lines as $line) {
            $amount = (float) ($line['total'] ?? 0);
            $subtotal += $amount;
            if (($line['sales_tax_code'] ?? 'standard') === 'standard') {
                $taxable += $amount;
            }
        }
        $discount = min($subtotal, max(0, $discount));
        $taxable = $subtotal > 0 ? $taxable * ($subtotal - $discount) / $subtotal : 0;

        $tax = $settings->vat_enabled ? round($taxable * ($rate ?? (float) $settings->vat_rate) / 100, 2) : 0.0;

        return ['subtotal' => round($subtotal, 2), 'tax_amount' => $tax, 'total' => round($subtotal - $discount + $tax, 2)];
    }

    public function isCashSale(): bool
    {
        return $this->payment_mode === 'cash';
    }

    public function hasSubmittedItems(): bool
    {
        return in_array($this->status, ['confirmed', 'in_production', 'ready', 'partially_delivered', self::STATUS_SUBMITTED, self::STATUS_COMPLETED], true);
    }

    public function isPaidInFull(): bool
    {
        return $this->balance <= 0.00001;
    }

    private function remainingBalanceForCompletion(): float
    {
        $total = (float) ($this->getAttribute('total') ?: $this->getOriginal('total') ?: $this->fresh()?->total ?: 0);
        $paid = (float) $this->payments()->whereNull('voided_at')->sum('amount');

        return $total - $paid;
    }

    public function save(array $options = []): bool
    {
        return DB::transaction(function () use ($options): bool {
            if ($this->exists) {
                $changes = $this->getDirty();
                $current = self::query()->lockForUpdate()->findOrFail($this->id);
                $this->setRawAttributes($current->getAttributes(), true);
                $this->setRawAttributes(array_replace($this->getAttributes(), $changes));
                $this->unsetRelations();
            }

            return parent::save($options);
        });
    }

    protected static function booted(): void
    {
        static::creating(function ($salesOrder): void {
            $salesOrder->created_by ??= auth()->id();
            $salesOrder->payment_status ??= 'unpaid';
            $salesOrder->vat_rate ??= Setting::getSettings()->vat_enabled ? Setting::getSettings()->vat_rate : 0;
            if (! empty($salesOrder->order_number)) {
                return;
            }

            $salesOrder->order_number = SequentialNumber::next(
                lockName: 'sales_orders',
                modelClass: self::class,
                column: 'order_number',
                prefix: 'SO-',
                padding: 6,
                likePattern: 'SO-%',
            );
        });

        static::updating(function ($salesOrder) {
            if (
                $salesOrder->isDirty('status') &&
                in_array($salesOrder->status, ['confirmed', 'in_production', 'ready', 'partially_delivered', self::STATUS_SUBMITTED, self::STATUS_COMPLETED], true)
            ) {
                if (
                    $salesOrder->status === self::STATUS_COMPLETED &&
                    ! $salesOrder->isCashSale() &&
                    $salesOrder->remainingBalanceForCompletion() > 0.00001
                ) {
                    throw new \Exception('Credit sales can only be completed after full payment is received.');
                }

                if (in_array($salesOrder->getOriginal('status'), ['confirmed', 'in_production', 'ready', 'partially_delivered', self::STATUS_SUBMITTED, self::STATUS_COMPLETED], true)) {
                    return;
                }
                $salesOrder->load('salesOrderItems.inventoryItem');
                $requirements = $salesOrder->salesOrderItems->whereNotNull('inventory_item_id')->groupBy('inventory_item_id');
                $inventory = InventoryItem::query()->whereKey($requirements->keys()->all())->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach ($salesOrder->salesOrderItems as $line) {
                    $line->setRelation('inventoryItem', $inventory->get($line->inventory_item_id));
                }
                $requirements = $requirements->sortKeys();
                foreach ($requirements as $inventoryItemId => $items) {
                    $requiredBase = $items->sum(fn (SalesOrderItem $item): float => $item->baseQuantityForStockMovement());
                    $balance = InventoryBalance::where('inventory_item_id', $inventoryItemId)
                        ->where('warehouse_id', $salesOrder->warehouse_id)->lockForUpdate()->first();
                    $available = $balance ? (float) $balance->quantity_on_hand : 0;
                    if ($requiredBase <= 0 || $available < $requiredBase) {
                        throw new \RuntimeException('Insufficient stock for item '.($items->first()->inventoryItem?->name ?? $inventoryItemId).'. Available: '.$available.', Required: '.$requiredBase.'.');
                    }
                }
            }
        });

        static::updated(function ($salesOrder) {
            if (
                $salesOrder->wasChanged('status') &&
                in_array($salesOrder->status, ['confirmed', 'in_production', 'ready', 'partially_delivered', self::STATUS_SUBMITTED, self::STATUS_COMPLETED], true)
            ) {
                DB::transaction(function () use ($salesOrder) {
                    $salesOrder->loadMissing('salesOrderItems.inventoryItem');

                    $existingItemIds = StockMovement::where('reference_type', self::class)
                        ->where('reference_id', $salesOrder->id)
                        ->pluck('inventory_item_id')
                        ->toArray();

                    foreach ($salesOrder->salesOrderItems->whereNotNull('inventory_item_id')->groupBy('inventory_item_id') as $inventoryItemId => $items) {
                        if (in_array((int) $inventoryItemId, $existingItemIds, true)) {
                            continue;
                        }
                        $baseQty = $items->sum(fn (SalesOrderItem $item): float => $item->baseQuantityForStockMovement());
                        $product = $items->first()->inventoryItem;
                        $unitCost = $product?->production_valued ? (float) $product->average_cost : null;
                        StockMovement::create([
                            'inventory_item_id' => $inventoryItemId,
                            'warehouse_id' => $salesOrder->warehouse_id,
                            'type' => 'sale',
                            'reference_type' => self::class,
                            'reference_id' => $salesOrder->id,
                            'quantity' => -abs($baseQty),
                            'unit_cost' => $unitCost,
                            'total_cost' => $unitCost !== null ? round($baseQty * $unitCost, 2) : null,
                            'movement_date' => now(),
                        ]);
                    }
                });
            }
        });
    }
}
