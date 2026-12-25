<?php

namespace App\Services\Proformas;

use App\Models\JobOrder;
use App\Models\Proforma;
use App\Services\Costing\EstimateArithmetic;
use App\Services\JobOrders\JobOrderCalculationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProformaWorkflowService
{
    /** @return Collection<int, JobOrder> */
    public function createJobOrders(Proforma $proforma, ?string $productionDue = null): Collection
    {
        return DB::transaction(function () use ($proforma, $productionDue): Collection {
            $locked = Proforma::query()->with(['tasks', 'costEstimate.lines'])->lockForUpdate()->findOrFail($proforma->id);
            $existing = $locked->jobOrders()->orderBy('id')->get();
            if ($existing->isNotEmpty()) {
                return $existing;
            }
            if (! $locked->partner_id) {
                throw ValidationException::withMessages(['proforma' => 'Select a customer before converting this quotation to a client job.']);
            }
            $subtotal = (int) round((float) $locked->subtotal * 100);
            $tax = (int) round((float) $locked->tax_amount * 100);
            $lineTotals = $locked->tasks->map(fn ($task): int => (int) round((float) $task->task_cost * 100));
            $total = (int) round((float) $locked->total * 100);
            $originalEstimate = $locked->costEstimate;
            // Early estimator conversions stored the tax-inclusive amount on a single quote line.
            if ($locked->tasks->count() === 1 && $tax > 0 && $lineTotals->sum() === $total && $originalEstimate
                && $originalEstimate->formula_version !== 'sheetfed-v2' && $originalEstimate->quantity === $locked->tasks->first()->quantity
                && (int) round((float) $originalEstimate->total * 100) === $total
                && (int) round((float) $originalEstimate->tax_amount * 100) === $tax) {
                $lineTotals = collect([$subtotal]);
            }
            if (! $locked->canCreateJobOrder() || $locked->tasks->isEmpty() || $lineTotals->sum() !== $subtotal
                || $tax < 0 || (int) round((float) $locked->total * 100) !== $subtotal + $tax || ($subtotal === 0 && $tax !== 0)) {
                throw ValidationException::withMessages(['proforma' => 'Approve a nonempty quotation with consistent line prices, tax and total before conversion.']);
            }
            $jobs = new Collection;
            $allocatedTax = 0;
            $cumulativeSubtotal = 0;
            foreach ($locked->tasks as $index => $task) {
                if ($task->quantity < 1 || blank($task->name) || $lineTotals[$index] < 0) {
                    throw ValidationException::withMessages(['proforma' => 'Each quotation line needs a name, positive quantity and nonnegative price.']);
                }
                $cumulativeSubtotal += $lineTotals[$index];
                $cumulativeTax = $subtotal > 0 ? (int) round($tax * $cumulativeSubtotal / $subtotal) : 0;
                $lineTax = $cumulativeTax - $allocatedTax;
                $allocatedTax = $cumulativeTax;
                $estimate = $locked->tasks->count() === 1 && $locked->costEstimate?->quantity === $task->quantity ? $locked->costEstimate : null;
                $projected = $estimate
                    ? app(JobOrderCalculationService::class)->projectEstimate($estimate)
                    : null;
                $services = $task->inputs ?: $locked->services ?? [];
                $net = $lineTotals[$index] / 100;
                $commercial = Arr::except($services['commercial'] ?? [], ['agreed_unit_price', 'agreed_net_total']);
                $services['commercial'] = [...$commercial, 'pricing_mode' => 'agreed', 'agreed_net_total' => $net];
                $snapshot = $projected['calculation_snapshot'] ?? null;
                if ($snapshot) {
                    $commercialSnapshot = $snapshot['commercial'] ?? [];
                    $cost = (float) ($commercialSnapshot['production_cost'] ?? array_sum($projected['estimated_production_costs'] ?? []));
                    $snapshot['commercial'] = [...$commercialSnapshot, ...$services['commercial'],
                        'suggested_net_sell' => $commercialSnapshot['suggested_net_sell'] ?? $commercialSnapshot['net_sell'] ?? null,
                        'net_sell' => $net, 'price_pending' => false, 'net_profit' => round($net - $cost, 2),
                        'margin_percent' => $net > 0 ? EstimateArithmetic::marginPercent($cost, $net) : null,
                        'margin_pending' => false, 'negative_margin' => $net < $cost];
                }
                $jobs->push(JobOrder::create([
                    'proforma_id' => $locked->id, 'proforma_task_id' => $task->id,
                    'uses_production_ticket' => true, 'production_due_date' => $productionDue ?? $estimate?->deadline,
                    'cost_estimate_id' => $estimate?->id,
                    'source_estimate_id' => $estimate?->id,
                    'estimated_production_costs' => $projected['estimated_production_costs'] ?? null,
                    'machine_plan' => $projected['machine_plan'] ?? null,
                    'calculation_snapshot' => $snapshot,
                    'name' => $task->name, 'quantity' => $task->quantity,
                    'size' => $task->size ?: ($projected['size'] ?? null),
                    'paper' => ! empty($task->paper) ? $task->paper : ($projected['paper'] ?? []),
                    'deliverables' => ! empty($task->deliverables) ? $task->deliverables : ($projected['deliverables'] ?? []),
                    'instructions' => $task->instructions,
                    'cost_calc_file' => $locked->file_path,
                    'partner_id' => $locked->partner_id, 'job_type' => $locked->job_type,
                    'production_mode' => 'make_to_order',
                    'services' => $services, 'submission_date' => today(), 'due_date' => null,
                    'remarks' => $locked->remarks, 'advance_amount' => 0, 'advance_paid' => false,
                    'subtotal' => $lineTotals[$index] / 100, 'tax_amount' => $lineTax / 100,
                    'total' => ($lineTotals[$index] + $lineTax) / 100, 'status' => 'draft',
                ]));
            }
            $locked->update(['status' => 'job_order_created']);

            return $jobs;
        });
    }
}
