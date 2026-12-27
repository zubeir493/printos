<?php

namespace App\Services\Costing;

use App\Models\CostEstimate;
use App\Models\Partner;
use App\Models\Proforma;
use App\Models\ProformaItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CostEstimateService
{
    public function __construct(private CostingRegistry $registry) {}

    public function recalculate(CostEstimate $estimate): CostEstimate
    {
        return DB::transaction(function () use ($estimate): CostEstimate {
            $estimate = CostEstimate::query()->lockForUpdate()->findOrFail($estimate->id);
            if (! $estimate->isEditable()) {
                throw ValidationException::withMessages(['status' => 'Finalized estimates are frozen. Create a new estimate to reprice.']);
            }
            $result = $this->registry->calculator($estimate->job_type)->calculate($estimate->toArray());
            $estimate->updateQuietly([
                ...$result->totals(),
                'calculation_snapshot' => $result->calculationSnapshot(),
                'currency_code' => $result->settingsSnapshot['currency_code'] ?? $estimate->currency_code,
            ]);

            $estimate->lines()->delete();
            foreach ($result->lines as $index => $line) {
                $estimate->lines()->create([
                    ...$line,
                    'sort' => $index + 1,
                ]);
            }

            $this->syncInputs($estimate);

            return $estimate->refresh();
        });
    }

    public function finalize(CostEstimate $estimate): CostEstimate
    {
        return DB::transaction(function () use ($estimate): CostEstimate {
            $estimate = CostEstimate::query()->lockForUpdate()->findOrFail($estimate->id);
            if (! $estimate->isEditable()) {
                return $estimate;
            }
            $estimate = $this->recalculate($estimate);
            $diagnostics = $estimate->calculation_snapshot['diagnostics'] ?? [];
            if ($diagnostics !== []) {
                throw ValidationException::withMessages(['services' => implode(' ', $diagnostics)]);
            }
            $estimate->update(['status' => 'finalized', 'finalized_at' => now()]);

            return $estimate->refresh();
        });
    }

    /**
     * @param  array{partner_id?: int, issue_date?: mixed, expiry_date?: mixed}  $data
     */
    public function createProforma(CostEstimate $estimate, array $data = []): Proforma
    {
        return $this->bundle([$estimate->id], $data);
    }

    /** @param list<int> $ids
     * @param  array<string,mixed>  $data
     */
    public function bundle(array $ids, array $data = []): Proforma
    {
        return DB::transaction(function () use ($ids, $data): Proforma {
            $ids = array_values(array_unique($ids));
            $records = CostEstimate::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($records->isEmpty() || $records->count() !== count($ids)) {
                throw ValidationException::withMessages(['items' => 'Select at least one valid estimate.']);
            }
            $existing = ProformaItem::query()->whereIn('cost_estimate_id', $ids)->get();
            if ($existing->isNotEmpty()) {
                $prior = $existing->first()->proforma;
                if (! empty($data['partner_id']) && (int) $prior->partner_id !== (int) $data['partner_id']) {
                    throw ValidationException::withMessages(['partner_id' => 'The estimate is already quoted for a different customer.']);
                }
                if ($existing->count() === count($ids) && $existing->pluck('proforma_id')->unique()->count() === 1 && $prior->items()->count() === count($ids)) {
                    return $prior;
                }
                throw ValidationException::withMessages(['items' => 'An estimate already belongs to a quotation.']);
            }
            $customer = $data['partner_id'] ?? $records->pluck('partner_id')->filter()->first();
            if (! $customer || ! Partner::whereKey($customer)->where('is_customer', true)->exists()) {
                throw ValidationException::withMessages(['partner_id' => 'Select a customer before creating a proforma.']);
            }
            $estimates = collect($ids)->map(function ($id) use ($records, $customer): CostEstimate {
                $estimate = $records->get($id);
                if (($records->count() > 1 && $estimate->partner_id && (int) $estimate->partner_id !== (int) $customer) || ! in_array($estimate->status, ['draft', 'finalized'], true)) {
                    throw ValidationException::withMessages(['items' => 'Select available estimates for the same customer.']);
                }

                return $this->finalize($estimate);
            });
            $first = $estimates->first();
            if ($estimates->pluck('currency_code')->unique()->count() > 1 || $estimates->pluck('vat_rate')->unique()->count() > 1) {
                throw ValidationException::withMessages(['items' => 'Choose estimates with the same currency and VAT rate.']);
            }
            $subtotal = $estimates->sum(fn (CostEstimate $estimate): int => (int) round(((float) $estimate->total - (float) $estimate->tax_amount) * 100));
            $tax = $estimates->sum(fn (CostEstimate $estimate): int => (int) round((float) $estimate->tax_amount * 100));
            $date = $data['issue_date'] ?? today();
            $expires = $data['expiry_date'] ?? Carbon::parse($date)->addDays(15);
            if (Carbon::parse($expires)->lt(Carbon::parse($date)->startOfDay())) {
                throw ValidationException::withMessages(['expiry_date' => 'Choose a validity date on or after issue.']);
            }
            $quote = Proforma::create([
                'cost_estimate_id' => $first->id, 'partner_id' => $customer, 'job_type' => $first->job_type,
                'issue_date' => $date, 'expiry_date' => $expires, 'remarks' => $data['remarks'] ?? null,
                'payment_terms' => $data['payment_terms'] ?? 'Payment due on delivery', 'vat_rate' => $first->vat_rate,
                'subtotal' => $subtotal / 100, 'tax_amount' => $tax / 100, 'total' => ($subtotal + $tax) / 100, 'status' => 'draft',
            ]);
            foreach ($estimates as $estimate) {
                $quote->items()->save(ProformaItem::fromEstimate($estimate));
                $estimate->update(['partner_id' => $customer, 'status' => 'converted']);
            }

            return $quote->load(['partner', 'items']);
        }, attempts: 3);
    }

    private function syncInputs(CostEstimate $estimate): void
    {
        $estimate->inputs()->whereNotIn('step', array_keys($estimate->services ?? []))->delete();
        foreach (($estimate->services ?? []) as $step => $payload) {
            $estimate->inputs()->updateOrCreate(
                ['step' => (string) $step],
                ['payload' => is_array($payload) ? $payload : ['value' => $payload]],
            );
        }
    }
}
