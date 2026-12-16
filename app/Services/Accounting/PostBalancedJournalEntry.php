<?php

namespace App\Services\Accounting;

use App\Models\JournalEntry;
use App\Models\JournalItem;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PostBalancedJournalEntry
{
    public static function decimal(int|float|string|BigDecimal|null $value, int $scale = 2): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value->toScale($scale, RoundingMode::HALF_UP);
        }

        if ($value === null || $value === '') {
            return BigDecimal::zero()->toScale($scale, RoundingMode::HALF_UP);
        }

        return BigDecimal::of((string) $value)->toScale($scale, RoundingMode::HALF_UP);
    }

    /**
     * Validate lines, persist against a draft header, verify persisted debits equal credits, and mark as posted.
     *
     * @param  array<string, mixed>  $attributes
     * @param  list<array{account_id: int, debit: int|float|string|BigDecimal, credit: int|float|string|BigDecimal}>  $lines
     */
    public function post(array $attributes, array $lines): JournalEntry
    {
        if ($lines === []) {
            throw new RuntimeException('Cannot post a journal entry without journal items.');
        }

        $normalizedLines = [];
        $totalDebit = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
        $totalCredit = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);

        foreach ($lines as $line) {
            $debit = self::decimal($line['debit'] ?? 0);
            $credit = self::decimal($line['credit'] ?? 0);

            if ($debit->isNegative() || $credit->isNegative()) {
                throw new RuntimeException('Journal item debit and credit amounts cannot be negative.');
            }

            if ($debit->isPositive() && $credit->isPositive()) {
                throw new RuntimeException('A journal item cannot contain both debit and credit amounts.');
            }

            if ($debit->isZero() && $credit->isZero()) {
                throw new RuntimeException('A journal item must have a positive debit or credit amount.');
            }

            $totalDebit = $totalDebit->plus($debit)->toScale(2, RoundingMode::HALF_UP);
            $totalCredit = $totalCredit->plus($credit)->toScale(2, RoundingMode::HALF_UP);

            $normalizedLines[] = [
                'account_id' => (int) $line['account_id'],
                'debit' => (string) $debit,
                'credit' => (string) $credit,
            ];
        }

        if (! $totalDebit->isPositive() || ! $totalDebit->isEqualTo($totalCredit)) {
            throw new RuntimeException(sprintf(
                'Unbalanced journal entry [%s]: debits (%s) do not equal credits (%s).',
                (string) ($attributes['reference'] ?? ''),
                (string) $totalDebit,
                (string) $totalCredit,
            ));
        }

        return DB::transaction(function () use ($attributes, $normalizedLines, $totalDebit): JournalEntry {
            $journalEntry = JournalEntry::create(array_merge($attributes, [
                'total_debit' => '0.00',
                'total_credit' => '0.00',
                'status' => 'draft',
                'posted_at' => null,
            ]));

            foreach ($normalizedLines as $line) {
                JournalItem::create([
                    'journal_entry_id' => $journalEntry->id,
                    'account_id' => $line['account_id'],
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                ]);
            }

            $persistedItems = $journalEntry->journalItems()->get(['debit', 'credit']);
            $persistedDebit = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);
            $persistedCredit = BigDecimal::zero()->toScale(2, RoundingMode::HALF_UP);

            foreach ($persistedItems as $item) {
                $persistedDebit = $persistedDebit->plus(self::decimal($item->debit))->toScale(2, RoundingMode::HALF_UP);
                $persistedCredit = $persistedCredit->plus(self::decimal($item->credit))->toScale(2, RoundingMode::HALF_UP);
            }

            if (! $persistedDebit->isPositive() || ! $persistedDebit->isEqualTo($persistedCredit) || ! $persistedDebit->isEqualTo($totalDebit)) {
                throw new RuntimeException(sprintf(
                    'Persisted journal lines failed balance verification for [%s]: debits (%s), credits (%s), expected (%s).',
                    (string) ($attributes['reference'] ?? ''),
                    (string) $persistedDebit,
                    (string) $persistedCredit,
                    (string) $totalDebit,
                ));
            }

            $journalEntry->update([
                'total_debit' => (string) $persistedDebit,
                'total_credit' => (string) $persistedCredit,
                'status' => 'posted',
                'posted_at' => now(),
            ]);

            return $journalEntry->fresh(['journalItems']) ?? $journalEntry;
        }, attempts: 3);
    }
}
