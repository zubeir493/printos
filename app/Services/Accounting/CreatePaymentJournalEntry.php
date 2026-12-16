<?php

namespace App\Services\Accounting;

use App\Enums\PaymentTransactionType;
use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Support\PaymentMethod;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CreatePaymentJournalEntry
{
    public function handle(Payment $payment): void
    {
        DB::transaction(function () use ($payment): void {
            $lockedPayment = Payment::query()->lockForUpdate()->find($payment->id);

            if (! $lockedPayment) {
                return;
            }

            $amount = PostBalancedJournalEntry::decimal($lockedPayment->amount);
            if ($amount->isNegative()) {
                throw new RuntimeException('Payment journal amount cannot be negative.');
            }

            if ($amount->isZero()) {
                return;
            }

            if ($this->hasPostedJournalEntry($lockedPayment)) {
                return;
            }

            $transactionType = $lockedPayment->transaction_type
                ? PaymentTransactionType::tryFrom($lockedPayment->transaction_type) ?? $this->legacyTransactionType($lockedPayment->payment_type, $lockedPayment->direction)
                : $this->legacyTransactionType($lockedPayment->payment_type, $lockedPayment->direction);

            if ($transactionType === PaymentTransactionType::CASH_SALE_RECEIPT) {
                return;
            }

            $cashAccount = $this->resolveCashAccount($lockedPayment);
            $bankAccount = $this->resolveBankAccount();
            $arAccount = Account::getSystemAccount(Account::CODE_AR, 'Accounts Receivable', 'Asset');
            $apAccount = Account::getSystemAccount(Account::CODE_AP, 'Accounts Payable', 'Liability');
            $withholdingAccount = Account::getSystemAccount(Account::CODE_WITHHOLDING_RECEIVABLE, 'Withholding Receivable', 'Asset');
            $withholdingPayableAccount = Account::getSystemAccount(Account::CODE_WITHHOLDING_PAYABLE, 'Withholding Payable', 'Liability');
            $sourceAccountId = $this->resolveSourceAccountId($lockedPayment, $cashAccount, $bankAccount);
            $expenseAccountId = $this->resolveExpenseAccountId($lockedPayment);
            $pettyCashAccountId = $this->resolvePettyCashAccountId($lockedPayment);
            $withholdingAmount = PostBalancedJournalEntry::decimal($lockedPayment->withholding_amount);

            $lines = match ($transactionType) {
                PaymentTransactionType::CUSTOMER_RECEIPT => $this->buildCustomerReceiptLines(
                    $sourceAccountId,
                    $withholdingAccount->id,
                    $arAccount->id,
                    $amount,
                    $withholdingAmount,
                ),
                PaymentTransactionType::SUPPLIER_PAYMENT => $this->buildSupplierPaymentLines(
                    $apAccount->id,
                    $sourceAccountId,
                    $withholdingPayableAccount->id,
                    $amount,
                    $withholdingAmount,
                ),
                PaymentTransactionType::DIRECT_EXPENSE => $this->buildPairLines($expenseAccountId, $sourceAccountId, $amount),
                PaymentTransactionType::PETTY_CASH_FUNDING => $this->buildPairLines($pettyCashAccountId, $sourceAccountId, $amount),
                PaymentTransactionType::PETTY_CASH_EXPENSE => $this->buildPairLines($expenseAccountId, $pettyCashAccountId, $amount),
                PaymentTransactionType::CASH_SALE_RECEIPT => [],
                PaymentTransactionType::PAYROLL_TAX_REMITTANCE => $this->buildPairLines(
                    Account::getSystemAccount('2160', 'PAYE Tax Payable', 'Liability')->id,
                    $sourceAccountId,
                    $amount,
                ),
                PaymentTransactionType::PAYROLL_PENSION_REMITTANCE => $this->buildPairLines(
                    Account::getSystemAccount('2170', 'Pension Payable', 'Liability')->id,
                    $sourceAccountId,
                    $amount,
                ),
                PaymentTransactionType::PAYROLL_UNION_REMITTANCE => $this->buildPairLines(
                    Account::getSystemAccount('2190', 'Workers Union Payable', 'Liability')->id,
                    $sourceAccountId,
                    $amount,
                ),
                PaymentTransactionType::PAYROLL_PAYMENT => $this->buildPairLines(
                    Account::getSystemAccount('2150', 'Payroll Payable', 'Liability')->id,
                    $sourceAccountId,
                    $amount,
                ),
                PaymentTransactionType::EMPLOYEE_LOAN_DISBURSEMENT => $this->buildPairLines(
                    Account::getSystemAccount('1230', 'Employee Loans Receivable', 'Asset')->id,
                    $sourceAccountId,
                    $amount,
                ),
                PaymentTransactionType::EMPLOYEE_LOAN_REPAYMENT => $this->buildPairLines(
                    $sourceAccountId,
                    Account::getSystemAccount('1230', 'Employee Loans Receivable', 'Asset')->id,
                    $amount,
                ),
                PaymentTransactionType::BID_BOND_ISSUE => $this->buildPairLines(
                    $this->resolveBidBondReceivableAccountId(),
                    $sourceAccountId,
                    $amount,
                ),
                PaymentTransactionType::BID_BOND_RECOVERY => $this->buildPairLines(
                    $sourceAccountId,
                    $this->resolveBidBondReceivableAccountId(),
                    $amount,
                ),
                PaymentTransactionType::PERFORMANCE_BOND_ISSUE => $this->buildPairLines(
                    $this->resolvePerformanceBondReceivableAccountId(),
                    $sourceAccountId,
                    $amount,
                ),
                PaymentTransactionType::PERFORMANCE_BOND_RECOVERY => $this->buildPairLines(
                    $sourceAccountId,
                    $this->resolvePerformanceBondReceivableAccountId(),
                    $amount,
                ),
            };

            app(PostBalancedJournalEntry::class)->post([
                'date' => $lockedPayment->payment_date ?? now(),
                'reference' => 'Payment #'.$lockedPayment->payment_number,
                'source_type' => Payment::class,
                'source_id' => $lockedPayment->id,
                'narration' => $lockedPayment->reference ?? 'Payment #'.$lockedPayment->payment_number.' ('.$transactionType->label().')',
            ], $lines);
        }, attempts: 3);
    }

    protected function legacyTransactionType(?string $paymentType, ?string $direction): PaymentTransactionType
    {
        return match ($paymentType) {
            'expense' => PaymentTransactionType::DIRECT_EXPENSE,
            'petty_cash' => $direction === 'inbound'
                ? PaymentTransactionType::PETTY_CASH_FUNDING
                : PaymentTransactionType::PETTY_CASH_EXPENSE,
            default => $direction === 'outbound'
                ? PaymentTransactionType::SUPPLIER_PAYMENT
                : PaymentTransactionType::CUSTOMER_RECEIPT,
        };
    }

    private function hasPostedJournalEntry(Payment $payment): bool
    {
        return JournalEntry::query()
            ->where('source_type', Payment::class)
            ->where('source_id', $payment->id)
            ->whereNull('reversal_of_journal_entry_id')
            ->lockForUpdate()
            ->exists();
    }

    private function resolveSourceAccountId(Payment $payment, Account $cashAccount, Account $bankAccount): int
    {
        if ($payment->account_id) {
            return $payment->account_id;
        }

        if ($payment->method === 'petty_cash') {
            return $this->resolvePettyCashAccountId($payment);
        }

        return PaymentMethod::requiresBank($payment->method)
            ? $bankAccount->id
            : $cashAccount->id;
    }

    private function resolveExpenseAccountId(Payment $payment): int
    {
        if ($payment->expense_account_id) {
            return $payment->expense_account_id;
        }

        return Account::getSystemAccount('5990', 'Miscellaneous Expense', 'Expense')->id;
    }

    private function resolvePettyCashAccountId(Payment $payment): int
    {
        if ($payment->petty_cash_account_id) {
            return $payment->petty_cash_account_id;
        }

        return Account::getSystemAccount(Account::CODE_PETTY_CASH, 'Petty Cash', 'Asset')->id;
    }

    private function resolveBidBondReceivableAccountId(): int
    {
        return Account::getSystemAccount(Account::CODE_BID_BONDS_RECEIVABLE, 'Bid Bonds Receivable', 'Asset')->id;
    }

    private function resolvePerformanceBondReceivableAccountId(): int
    {
        return Account::getSystemAccount(Account::CODE_PERFORMANCE_BONDS_RECEIVABLE, 'Performance Bonds Receivable', 'Asset')->id;
    }

    private function resolveCashAccount(Payment $payment): Account
    {
        if ($payment->account_id) {
            return Account::findOrFail($payment->account_id);
        }

        return Account::getSystemAccount(Account::CODE_CASH, 'Cash in Hand', 'Asset');
    }

    private function resolveBankAccount(): Account
    {
        return Account::getSystemAccount(Account::CODE_BANK, 'Bank Current Account', 'Asset');
    }

    /**
     * @return list<array{account_id: int, debit: BigDecimal|string, credit: BigDecimal|string}>
     */
    private function buildPairLines(int $debitAccountId, int $creditAccountId, BigDecimal $amount): array
    {
        return [
            [
                'account_id' => $debitAccountId,
                'debit' => $amount,
                'credit' => '0.00',
            ],
            [
                'account_id' => $creditAccountId,
                'debit' => '0.00',
                'credit' => $amount,
            ],
        ];
    }

    /**
     * @return list<array{account_id: int, debit: BigDecimal|string, credit: BigDecimal|string}>
     */
    private function buildCustomerReceiptLines(
        int $sourceAccountId,
        int $withholdingAccountId,
        int $receivableAccountId,
        BigDecimal $amount,
        BigDecimal $withholdingAmount,
    ): array {
        if ($withholdingAmount->isNegative() || $withholdingAmount->isGreaterThan($amount)) {
            throw new RuntimeException('Customer receipt withholding amount must be between 0 and the payment amount.');
        }

        $cashAmount = $amount->minus($withholdingAmount)->toScale(2, RoundingMode::HALF_UP);
        $lines = [];

        if ($cashAmount->isPositive()) {
            $lines[] = [
                'account_id' => $sourceAccountId,
                'debit' => $cashAmount,
                'credit' => '0.00',
            ];
        }

        if ($withholdingAmount->isPositive()) {
            $lines[] = [
                'account_id' => $withholdingAccountId,
                'debit' => $withholdingAmount,
                'credit' => '0.00',
            ];
        }

        $lines[] = [
            'account_id' => $receivableAccountId,
            'debit' => '0.00',
            'credit' => $amount,
        ];

        return $lines;
    }

    /**
     * @return list<array{account_id: int, debit: BigDecimal|string, credit: BigDecimal|string}>
     */
    private function buildSupplierPaymentLines(
        int $payableAccountId,
        int $sourceAccountId,
        int $withholdingPayableAccountId,
        BigDecimal $amount,
        BigDecimal $withholdingAmount,
    ): array {
        if ($withholdingAmount->isNegative() || $withholdingAmount->isGreaterThan($amount)) {
            throw new RuntimeException('Supplier payment withholding amount must be between 0 and the payment amount.');
        }

        $cashAmount = $amount->minus($withholdingAmount)->toScale(2, RoundingMode::HALF_UP);
        $lines = [
            [
                'account_id' => $payableAccountId,
                'debit' => $amount,
                'credit' => '0.00',
            ],
        ];

        if ($cashAmount->isPositive()) {
            $lines[] = [
                'account_id' => $sourceAccountId,
                'debit' => '0.00',
                'credit' => $cashAmount,
            ];
        }

        if ($withholdingAmount->isPositive()) {
            $lines[] = [
                'account_id' => $withholdingPayableAccountId,
                'debit' => '0.00',
                'credit' => $withholdingAmount,
            ];
        }

        return $lines;
    }
}
