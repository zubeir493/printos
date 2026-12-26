<?php

namespace App\Services\Accounting;

use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\SalesOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class ReceivablesQuery
{
    public function documents(?string $asOfDate = null): Builder
    {
        $asOfDate ??= today()->toDateString();
        $age = match (DB::getDriverName()) {
            'sqlite' => 'CAST(julianday(?) - julianday(order_date) AS INTEGER)',
            'pgsql' => '(CAST(? AS date) - CAST(order_date AS date))',
            default => 'DATEDIFF(?, order_date)',
        };
        $sales = $this->source($asOfDate)
            ->where(function (QueryBuilder $query) use ($asOfDate): void {
                $afterDate = CarbonImmutable::parse($asOfDate)->startOfDay()->addDay();
                $reversedLater = JournalEntry::query()->select('source_id')
                    ->where('source_type', SalesOrder::class)
                    ->where('status', 'posted')
                    ->whereNull('reversal_of_journal_entry_id')
                    ->whereDate('date', '<=', $asOfDate)
                    ->where('voided_at', '>=', $afterDate);

                $query->whereIn('sales_orders.status', [SalesOrder::STATUS_DEPOSIT_RECEIVED, 'confirmed', 'in_production', 'ready', 'partially_delivered', SalesOrder::STATUS_SUBMITTED, SalesOrder::STATUS_COMPLETED])
                    ->orWhere(fn (QueryBuilder $query) => $query->where('sales_orders.status', SalesOrder::STATUS_VOID)
                        ->whereIn('sales_orders.id', $reversedLater));
            });

        return SalesOrder::query()->withoutGlobalScopes()->fromSub($sales, 'sales_orders')
            ->select('sales_orders.*')
            ->selectRaw($age.' as age_days', [$asOfDate])
            ->selectRaw("CASE WHEN {$age} <= 30 THEN 'Current' WHEN {$age} <= 60 THEN '31-60' WHEN {$age} <= 90 THEN '61-90' ELSE '90+' END as bucket", [$asOfDate, $asOfDate, $asOfDate])
            ->with('partner')->where('balance', '>', 0)->orderByDesc('order_date');
    }

    public function total(?string $asOfDate = null): float
    {
        return (float) $this->documents($asOfDate)->toBase()->sum('balance');
    }

    public function customerBalances(?string $asOfDate = null): QueryBuilder
    {
        return DB::query()->fromSub($this->documents($asOfDate)->reorder()->toBase(), 'receivables')
            ->select('partner_id')->selectRaw('SUM(balance) as total_balance')->groupBy('partner_id');
    }

    private function source(string $asOfDate): QueryBuilder
    {
        $table = 'sales_orders';
        $number = 'order_number';
        $date = 'order_date';
        $payments = Payment::query()->select('sales_order_id as payable_id')->selectRaw('SUM(amount) as paid_amount')
            ->whereNotNull('sales_order_id')->where('direction', 'inbound')
            ->effectiveOn($asOfDate)->groupBy('sales_order_id');

        $query = SalesOrder::query()->leftJoinSub($payments, 'received_payments', fn ($join) => $join->on('received_payments.payable_id', '=', $table.'.id'))
            ->select([$table.'.partner_id', $table.'.due_date', $table.'.subtotal', $table.'.tax_amount', $table.'.total', $table.'.status', $table.'.created_at', $table.'.updated_at'])
            ->selectRaw("({$table}.id) as id, {$table}.id as source_id")
            ->selectRaw("{$table}.{$number} as order_number, {$table}.{$date} as order_date")
            ->selectRaw("({$table}.total - COALESCE(received_payments.paid_amount, 0)) as balance")
            ->selectRaw('COALESCE(received_payments.paid_amount, 0) as payments_sum_amount')
            ->selectRaw('? as document_type', ['sales_order'])
            ->whereDate($table.'.'.$date, '<=', $asOfDate);

        return $query->toBase();
    }
}
