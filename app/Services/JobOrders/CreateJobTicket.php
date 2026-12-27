<?php

namespace App\Services\JobOrders;

use App\Models\JobOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CreateJobTicket
{
    /** @param array{job_type?:string, size?:string, priority?:string, production_due_date?:string, components?:array, finishing_summary?:array} $spec */
    public function handle(SalesOrderItem $item, array $spec = []): JobOrder
    {
        return DB::transaction(function () use ($item, $spec): JobOrder {
            $order = SalesOrder::query()->lockForUpdate()->findOrFail($item->sales_order_id);
            $line = $order->salesOrderItems()->lockForUpdate()->findOrFail($item->id);
            if ($line->jobOrder) {
                return $line->jobOrder;
            }
            if (! $order->partner_id || $line->inventory_item_id || $line->quantity < 1 || (int) $line->quantity != $line->quantity || in_array($order->status, ['void', 'cancelled', 'completed'], true)) {
                throw ValidationException::withMessages(['description' => 'Choose an open custom print line with a customer and a whole quantity.']);
            }
            if (! $line->cost_estimate_id && ! $order->proforma_id && in_array($order->status, ['draft', 'deposit_received'], true)) {
                $order->recalculateTotals();
                $order->update(['status' => 'confirmed']);
            }
            $components = $spec['components'] ?? [];
            $job = $order->jobOrders()->create([
                'proforma_id' => $order->proforma_id,
                'sales_order_item_id' => $line->id,
                'cost_estimate_id' => $line->cost_estimate_id,
                'parent_job_order_id' => $spec['parent_job_order_id'] ?? null,
                'is_repeat' => (bool) ($spec['is_repeat'] ?? false),
                'reuse_tooling' => (bool) ($spec['reuse_tooling'] ?? false),
                'artwork_id' => $spec['artwork_id'] ?? null,
                'dieline_id' => $spec['dieline_id'] ?? null,
                'proof_status' => $spec['proof_status'] ?? 'not_required',
                'partner_id' => $order->partner_id,
                'name' => $line->description,
                'quantity' => (int) $line->quantity,
                'job_type' => $spec['job_type'] ?? 'packages',
                'priority' => $spec['priority'] ?? 'normal',
                'production_mode' => 'make_to_order',
                'uses_production_ticket' => true,
                'production_due_date' => $spec['production_due_date'] ?? $order->promised_delivery_date ?? today()->addWeek(),
                'submission_date' => today(),
                'size' => $spec['size'] ?? null,
                'finishing_summary' => $spec['finishing_summary'] ?? [],
                'spec_snapshot' => Arr::only($spec, ['job_type', 'size', 'finishing_summary']),
                'paper' => $spec['paper'] ?? [], 'services' => $spec['services'] ?? [],
                'deliverables' => $spec['deliverables'] ?? [], 'instructions' => $spec['instructions'] ?? null,
                'status' => 'draft',
            ]);
            if ($components !== []) {
                $job->components()->delete();
                foreach (array_values($components) as $index => $part) {
                    if (blank($part['name'] ?? null) || ($part['ups'] ?? 1) < 1 || ($part['net_sheets'] ?? 0) < 1) {
                        throw ValidationException::withMessages(['components' => 'Each part needs a name, positive ups and net sheets.']);
                    }
                    $job->components()->create(['sort' => $index + 1, ...Arr::except($part, ['sort'])]);
                }
            }

            return $job->load('components');
        }, attempts: 3);
    }
}
