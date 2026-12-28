<?php

namespace App\Models;

use App\Enums\ExpenseTrackingType;
use App\Enums\PaymentTransactionType;
use App\Support\SequentialNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Payment extends Model
{
    use HasFactory;
    use LogsActivity;
    use SoftDeletes;

    public function save(array $options = []): bool
    {
        return DB::transaction(fn (): bool => parent::save($options));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logAll()
            ->logOnlyDirty()
            ->useLogName('finance');
    }

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = ['sales_order_id', 'notes',
        'payment_number',
        'partner_id',
        'bank_id',
        'payment_date',
        'amount',
        'withholding_amount',
        'direction',
        'method',
        'reference',
        'payable_type',
        'payable_id',
        'transaction_type',
        'payment_type',
        'account_id',
        'expense_account_id',
        'petty_cash_account_id',
        'expense_tracking_type',
        'expense_tracking_item_id',
        'expense_tracking_employee_id',
        'expense_tracking_bid_id',
        'voided_at',
        'voided_by',
        'void_reason',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'sales_order_id' => 'integer',
            'partner_id' => 'integer',
            'bank_id' => 'integer',
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'withholding_amount' => 'decimal:2',
            'account_id' => 'integer',
            'payable_id' => 'integer',
            'expense_account_id' => 'integer',
            'petty_cash_account_id' => 'integer',
            'expense_tracking_item_id' => 'integer',
            'expense_tracking_employee_id' => 'integer',
            'expense_tracking_bid_id' => 'integer',
            'voided_at' => 'datetime',
            'voided_by' => 'integer',
        ];
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(Partner::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function bank(): BelongsTo
    {
        return $this->belongsTo(Bank::class);
    }

    public function expenseAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'expense_account_id');
    }

    public function pettyCashAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'petty_cash_account_id');
    }

    public function expenseTrackingItem(): BelongsTo
    {
        return $this->belongsTo(ExpenseTrackingItem::class);
    }

    public function expenseTrackingEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'expense_tracking_employee_id');
    }

    public function expenseTrackingBid(): BelongsTo
    {
        return $this->belongsTo(Bid::class, 'expense_tracking_bid_id');
    }

    public function journalEntries(): MorphMany
    {
        return $this->morphMany(JournalEntry::class, 'source');
    }

    public function loanInstallments(): BelongsToMany
    {
        return $this->belongsToMany(EmployeeLoanInstallment::class)->withPivot('amount');
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function scopeEffectiveOn(Builder $query, string $asOfDate): Builder
    {
        $afterDate = CarbonImmutable::parse($asOfDate)->startOfDay()->addDay();

        return $query->whereDate('payment_date', '<=', $asOfDate)
            ->where(fn (Builder $query) => $query->whereNull('voided_at')->orWhere('voided_at', '>=', $afterDate));
    }

    public function setCustomerPartnerIdAttribute($value)
    {
        $this->attributes['partner_id'] = $value;
    }

    public function setSupplierPartnerIdAttribute($value)
    {
        $this->attributes['partner_id'] = $value;
    }

    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            if (! $payment->getOriginal('sales_order_id') && $payment->isDirty(['sales_order_id', 'payable_id', 'payable_type'])
                && ($payment->sales_order_id || in_array($payment->payable_type, [SalesOrder::class, JobOrder::class, Invoice::class, SalesInvoice::class], true))) {
                throw ValidationException::withMessages(['sales_order_id' => 'Void and reissue the receipt to change the commercial document.']);
            }

            if ($payment->getOriginal('sales_order_id') && $payment->isDirty(['sales_order_id', 'payable_type', 'payable_id', 'partner_id', 'amount', 'direction', 'transaction_type'])) {
                throw ValidationException::withMessages(['sales_order_id' => 'Reverse the original receipt before changing an order allocation.']);
            }
        });
        static::creating(function (self $payment): void {
            if (in_array($payment->payable_type, [JobOrder::class, Invoice::class, SalesInvoice::class], true)) {
                throw ValidationException::withMessages(['sales_order_id' => 'Record customer receipts on an order.']);
            }
            if ($payment->sales_order_id || $payment->payable_type === SalesOrder::class) {
                if (! $payment->sales_order_id && ! $payment->payable_id) {
                    throw ValidationException::withMessages(['sales_order_id' => 'Choose an order.']);
                }
                $order = SalesOrder::query()->lockForUpdate()->findOrFail($payment->sales_order_id ?? $payment->payable_id);
                $payment->withholding_amount ??= 0;
                $grossAmount = round((float) $payment->amount, 2);
                $withholdingAmount = round((float) $payment->withholding_amount, 2);
                if ($withholdingAmount < 0 || $withholdingAmount > $grossAmount) {
                    throw ValidationException::withMessages(['withholding_amount' => 'Withholding cannot be negative or greater than the settled payment amount.']);
                }
                if (($payment->payable_type && $payment->payable_type !== SalesOrder::class)
                || ($payment->payable_id && (int) $payment->payable_id !== $order->id)
                || ($payment->partner_id && $order->partner_id && (int) $payment->partner_id !== (int) $order->partner_id)
                || in_array($order->status, ['void', 'cancelled'], true)
                || ($payment->direction ?? 'inbound') !== 'inbound'
                || ! in_array($payment->transaction_type ?? PaymentTransactionType::CUSTOMER_RECEIPT->value, [PaymentTransactionType::CUSTOMER_RECEIPT->value, PaymentTransactionType::CASH_SALE_RECEIPT->value], true)
                || $grossAmount > round($order->balance, 2)) {
                    throw ValidationException::withMessages(['amount' => 'Check the order, customer and outstanding balance.']);
                }
                $payment->sales_order_id = $order->id;
                $payment->partner_id = $order->partner_id ?? $payment->partner_id;
                $payment->payable()->associate($order);
                $payment->direction = 'inbound';
                $payment->transaction_type ??= PaymentTransactionType::CUSTOMER_RECEIPT->value;
            }
            if (! empty($payment->payment_number)) {
                return;
            }

            $payment->payment_number = SequentialNumber::next(
                lockName: 'payments',
                modelClass: self::class,
                column: 'payment_number',
                prefix: 'PAY-',
                padding: 6,
                likePattern: 'PAY-%',
            );
        });

        static::saved(function (self $payment): void {
            $payment->syncRelatedDocumentPaymentState();
        });

        static::deleted(function (self $payment): void {
            $payment->syncRelatedDocumentPaymentState();
        });
    }

    public function syncRelatedDocumentPaymentState(): void
    {
        $payable = $this->payable;

        if ($payable instanceof SalesOrder) {
            $salesOrder = SalesOrder::query()->lockForUpdate()->findOrFail($payable->id);

            if (
                $salesOrder->status === SalesOrder::STATUS_SUBMITTED &&
                $salesOrder->isPaidInFull()
            ) {
                $salesOrder->updateQuietly(['status' => SalesOrder::STATUS_COMPLETED]);
            } elseif ($salesOrder->status === SalesOrder::STATUS_COMPLETED && ! $salesOrder->isPaidInFull()) {
                $salesOrder->updateQuietly(['status' => SalesOrder::STATUS_SUBMITTED]);
            } elseif (
                $salesOrder->payment_mode === 'credit' &&
                in_array($salesOrder->status, [SalesOrder::STATUS_DRAFT, SalesOrder::STATUS_DEPOSIT_RECEIVED], true)
            ) {
                $salesOrder->updateQuietly([
                    'status' => $salesOrder->paid_amount > 0
                        ? SalesOrder::STATUS_DEPOSIT_RECEIVED
                        : SalesOrder::STATUS_DRAFT,
                ]);
            }

            $salesOrder->refreshPaymentStatus();
        }
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function expenseTrackingLabel(): ?string
    {
        $trackingType = ExpenseTrackingType::tryFrom((string) $this->expense_tracking_type);

        if (! $trackingType || $trackingType === ExpenseTrackingType::NONE) {
            return null;
        }

        $value = match (true) {
            $trackingType->usesTrackingItem() => $this->expenseTrackingItem?->display_name,
            $trackingType->usesEmployee() => $this->expenseTrackingEmployee?->full_name,
            $trackingType->usesBid() => $this->expenseTrackingBid?->bid_number,
            default => null,
        };

        return $value ? "{$trackingType->label()}: {$value}" : $trackingType->label();
    }

    public function paymentSource(): string
    {
        if ($this->transaction_type === PaymentTransactionType::PETTY_CASH_EXPENSE->value) {
            return 'petty_cash';
        }

        return match ($this->method) {
            'bank_transfer' => 'bank',
            'check' => 'cheque',
            default => $this->method ?? 'cash',
        };
    }

    public function paymentSourceLabel(): string
    {
        return match ($this->paymentSource()) {
            'petty_cash' => 'Petty Cash',
            'bank' => 'Bank Transfer',
            'cheque' => 'Cheque',
            'cpo' => 'CPO',
            default => 'Cash',
        };
    }
}
