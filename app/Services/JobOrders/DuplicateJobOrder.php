<?php

namespace App\Services\JobOrders;

use App\Models\JobOrder;
use Illuminate\Support\Facades\DB;

class DuplicateJobOrder
{
    public function handle(JobOrder $jobOrder): JobOrder
    {
        return DB::transaction(function () use ($jobOrder): JobOrder {
            $duplicate = new JobOrder;
            $duplicate->fill(array_filter($jobOrder->only($jobOrder->getFillable()), fn (mixed $value): bool => $value !== null));
            $duplicate->forceFill([
                'job_order_number' => null,
                'is_repeat' => false,
                'reuse_tooling' => false,
                'status' => 'draft',
                'sales_order_id' => null,
                'sales_order_item_id' => null,
                'cost_estimate_id' => null,
                'submission_date' => today(), 'due_date' => null,
                'uses_production_ticket' => true, 'production_due_date' => today()->addWeek(), 'proof_due_date' => null,
                'recorded_output_quantity' => 0,
                'stock_received_at' => null,
                'proforma_id' => null, 'proforma_task_id' => null,
                'designer_id' => null, 'typist_id' => null,
                'output_inventory_item_id' => $jobOrder->isInternal() ? $jobOrder->output_inventory_item_id : null,
                'production_started_at' => null, 'materials_fully_issued_at' => null,
                'design_completed_at' => null, 'production_completed_at' => null, 'completed_at' => null, 'notified_late_at' => null,
            ]);
            $duplicate->save();

            $duplicate->components()->delete();
            foreach ($jobOrder->components as $part) {
                $duplicate->components()->create($part->only($part->getFillable()));
            }

            return $duplicate->refresh();
        });
    }
}
