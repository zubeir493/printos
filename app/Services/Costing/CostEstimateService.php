<?php

namespace App\Services\Costing;

use App\Models\CostEstimate;
use App\Models\Proforma;
use App\Services\JobOrders\JobOrderCalculationService;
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
        return DB::transaction(function () use ($estimate, $data): Proforma {
            $estimate = CostEstimate::query()->lockForUpdate()->findOrFail($estimate->id)->loadMissing(['lines', 'partner']);

            if ($estimate->status === 'draft') {
                $estimate = $this->finalize($estimate);
                $estimate->loadMissing(['lines', 'partner']);
            }

            if ($estimate->proforma()->exists()) {
                return $estimate->proforma()->firstOrFail();
            }

            $partnerId = $data['partner_id'] ?? $estimate->partner_id;

            if (blank($partnerId)) {
                throw ValidationException::withMessages([
                    'partner_id' => 'Select a customer before creating a proforma.',
                ]);
            }

            $proforma = Proforma::create([
                'cost_estimate_id' => $estimate->id,
                'partner_id' => $partnerId,
                'job_type' => $estimate->job_type,
                'services' => $estimate->services,
                'issue_date' => $data['issue_date'] ?? now(),
                'expiry_date' => $data['expiry_date'] ?? $estimate->deadline ?? now()->addDays(15),
                'remarks' => $estimate->remarks,
                'subtotal' => $estimate->calculation_snapshot['commercial']['net_sell']
                    ?? ($estimate->subtotal + $estimate->overhead_amount + $estimate->profit_amount - $estimate->discount_amount),
                'tax_amount' => $estimate->tax_amount,
                'total' => $estimate->total,
                'status' => 'draft',
            ]);

            $calculation = app(JobOrderCalculationService::class);
            $services = is_array($estimate->services) ? $estimate->services : [];
            $proforma->tasks()->create([
                'name' => $estimate->description ?: str($estimate->job_type)->headline()->value(),
                'quantity' => max(1, (int) $estimate->quantity),
                'size' => $this->sizeLabel($estimate),
                'unit_price' => $estimate->unit_price,
                'task_cost' => $estimate->formula_version === 'sheetfed-v2' ? $proforma->subtotal : $estimate->total,
                'paper' => $this->paperSnapshot($estimate),
                'deliverables' => $estimate->formula_version === 'sheetfed-v2'
                    ? $calculation->suggestedDeliverables((string) $estimate->job_type, $services)
                    : [],
                'instructions' => $estimate->remarks,
                'inputs' => $estimate->services,
                'cost_breakdown' => $estimate->lines->toArray(),
                'rate_snapshot' => $estimate->settings_snapshot,
            ]);

            $estimate->update(['status' => 'converted']);

            return $proforma;
        });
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

    private function sizeLabel(CostEstimate $estimate): ?string
    {
        return app(JobOrderCalculationService::class)->sizeLabel(
            (string) $estimate->job_type,
            is_array($estimate->services) ? $estimate->services : [],
        );
    }

    private function paperSnapshot(CostEstimate $estimate): array
    {
        $materialLines = $estimate->lines
            ->filter(fn ($line): bool => $line->category === 'Material' && filled($line->inventory_item_id))
            ->map(fn ($line): array => [
                'inventory_item_id' => $line->inventory_item_id,
                'quantity' => (float) $line->quantity,
                'unit' => $line->unit,
                'name' => $line->label,
            ])
            ->values()
            ->all();

        return app(JobOrderCalculationService::class)->projectPaper($materialLines);
    }
}
