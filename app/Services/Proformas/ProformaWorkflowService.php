<?php

namespace App\Services\Proformas;

use App\Models\JobOrder;
use App\Models\Proforma;
use App\Models\SalesOrder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProformaWorkflowService
{
    /** @return Collection<int, JobOrder> */
    public function createJobOrders(Proforma $proforma): Collection
    {
        return DB::transaction(function () use ($proforma): Collection {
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
            if (! $locked->canCreateJobOrder() || $locked->tasks->isEmpty() || $lineTotals->sum() !== $subtotal
                || $tax < 0 || (int) round((float) $locked->total * 100) !== $subtotal + $tax || ($subtotal === 0 && $tax !== 0)) {
                throw ValidationException::withMessages(['proforma' => 'Approve a nonempty quotation with consistent line prices, tax and total before conversion.']);
            }
            $order = SalesOrder::create([
                'partner_id' => $locked->partner_id, 'proforma_id' => $locked->id, 'order_date' => today(),
                'warehouse_id' => null,
                'payment_mode' => 'credit', 'status' => 'draft', 'promised_delivery_date' => $locked->costEstimate?->deadline,
            ]);
            $jobs = new Collection;
            foreach ($locked->tasks as $index => $task) {
                if ($task->quantity < 1 || blank($task->name) || $lineTotals[$index] < 0) {
                    throw ValidationException::withMessages(['proforma' => 'Each quotation line needs a name, positive quantity and nonnegative price.']);
                }
                $estimate = $locked->tasks->count() === 1 && $locked->costEstimate?->quantity === $task->quantity ? $locked->costEstimate : null;
                $line = $order->salesOrderItems()->create(['cost_estimate_id' => $estimate?->id, 'description' => $task->name, 'quantity' => $task->quantity, 'unit_price' => $task->unit_price]);
                $jobs->push(JobOrder::create([
                    'sales_order_id' => $order->id, 'sales_order_item_id' => $line->id,
                    'proforma_id' => $locked->id, 'proforma_task_id' => $task->id,
                    'uses_production_ticket' => true, 'production_due_date' => $locked->costEstimate?->deadline,
                    'cost_estimate_id' => $estimate?->id,
                    'name' => $task->name, 'quantity' => $task->quantity, 'size' => $task->size,
                    'paper' => $task->paper, 'deliverables' => $task->deliverables, 'instructions' => $task->instructions,
                    'partner_id' => $locked->partner_id, 'job_type' => $locked->job_type,
                    'production_mode' => 'make_to_order',
                    'services' => $locked->services ?? [], 'submission_date' => today(), 'due_date' => null,

                    'status' => 'draft',
                ]));
            }
            $order->update(['subtotal' => $subtotal / 100, 'tax_amount' => $tax / 100, 'total' => ($subtotal + $tax) / 100, 'status' => 'confirmed']);
            $locked->update(['status' => 'job_order_created']);

            return $jobs;
        });
    }
}
