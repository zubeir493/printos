<?php

namespace App\Services\Accounting;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Support\PaymentMethod;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CreateSalesJournalEntry
{
    public function handle(SalesOrder $sale): void
    {
        DB::transaction(function () use ($sale): void {
            $lockedSale = SalesOrder::query()->with('salesOrderItems')->lockForUpdate()->findOrFail($sale->id);
            $sourceType = $lockedSale::class;
            $existingEntry = JournalEntry::query()
                ->where('source_type', $sourceType)
                ->where('source_id', $lockedSale->id)
                ->lockForUpdate()
                ->exists();

            if ($existingEntry) {
                return;
            }

            $subtotal = PostBalancedJournalEntry::decimal($lockedSale->subtotal)->minus(PostBalancedJournalEntry::decimal($lockedSale->discount_amount));
            $taxAmount = PostBalancedJournalEntry::decimal($lockedSale->tax_amount);
            $total = PostBalancedJournalEntry::decimal($lockedSale->total);

            if ($subtotal->isNegative() || $taxAmount->isNegative() || $total->isNegative()) {
                throw new RuntimeException('Sale journal amounts cannot be negative.');
            }

            if ($total->isZero() && ! (float) $lockedSale->discount_amount) {
                $rawSubtotal = BigDecimal::zero();
                foreach ($lockedSale->salesOrderItems as $item) {
                    $lineTotal = PostBalancedJournalEntry::decimal($item->quantity, 4)
                        ->multipliedBy(PostBalancedJournalEntry::decimal($item->unit_price, 4));
                    $rawSubtotal = $rawSubtotal->plus($lineTotal);
                }

                $subtotal = $rawSubtotal->toScale(2, RoundingMode::HALF_UP);
                $total = $subtotal->plus($taxAmount)->toScale(2, RoundingMode::HALF_UP);
            }

            $costOfGoods = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
            if ($lockedSale->salesOrderItems->whereNotNull('inventory_item_id')->isNotEmpty()) {
                $movementCosts = StockMovement::query()
                    ->where('reference_type', SalesOrder::class)
                    ->where('reference_id', $lockedSale->id)
                    ->where('type', 'sale')
                    ->lockForUpdate()
                    ->pluck('total_cost');

                foreach ($movementCosts as $movementCost) {
                    $costOfGoods = $costOfGoods->plus(PostBalancedJournalEntry::decimal($movementCost));
                }

                $costOfGoods = $costOfGoods->toScale(2, RoundingMode::HALF_UP);
            }

            if ($costOfGoods->isNegative()) {
                throw new RuntimeException('Cost of goods sold cannot be negative.');
            }

            if ($total->isZero() && $costOfGoods->isZero()) {
                return;
            }

            $referenceNumber = $lockedSale->order_number;
            $debitAccount = ($lockedSale->payment_mode === 'credit')
                ? Account::getSystemAccount(Account::CODE_AR, 'Accounts Receivable', 'Asset')
                : $this->resolveImmediateSaleAccount($lockedSale);
            $revenueAccount = Account::getSystemAccount('4000', 'Sales Revenue', 'Revenue');
            $taxPayableAccount = Account::getSystemAccount('2100', 'VAT Payable', 'Liability');

            $lines = [];

            if ($total->isPositive()) {
                $lines[] = [
                    'account_id' => $debitAccount->id,
                    'debit' => $total,
                    'credit' => '0.00',
                ];
            }

            if ($subtotal->isPositive()) {
                $lines[] = [
                    'account_id' => $revenueAccount->id,
                    'debit' => '0.00',
                    'credit' => $subtotal,
                ];
            }

            if ($taxAmount->isPositive()) {
                $lines[] = [
                    'account_id' => $taxPayableAccount->id,
                    'debit' => '0.00',
                    'credit' => $taxAmount,
                ];
            }

            if ($costOfGoods->isPositive()) {
                $inventory = Account::getSystemAccount('1500', 'Inventory', 'Asset');
                $cost = Account::getSystemAccount('5000', 'Cost of Goods Sold (COGS)', 'Expense');
                $lines[] = [
                    'account_id' => $cost->id,
                    'debit' => $costOfGoods,
                    'credit' => '0.00',
                ];
                $lines[] = [
                    'account_id' => $inventory->id,
                    'debit' => '0.00',
                    'credit' => $costOfGoods,
                ];
            }

            app(PostBalancedJournalEntry::class)->post([
                'date' => $lockedSale->order_date ?? now(),
                'reference' => 'Sale #'.$referenceNumber,
                'source_type' => $sourceType,
                'source_id' => $lockedSale->id,
                'narration' => 'Sale #'.$referenceNumber,
            ], $lines);
        }, attempts: 3);
    }

    private function resolveImmediateSaleAccount(SalesOrder $sale): Account
    {
        if ($sale instanceof SalesOrder && PaymentMethod::requiresBank($sale->payment_method)) {
            return Account::getSystemAccount(Account::CODE_BANK, 'Bank Current Account', 'Asset');
        }

        return Account::getSystemAccount(Account::CODE_CASH, 'Cash in Hand', 'Asset');
    }
}
