<?php

namespace App\Services\JobOrders;

use App\Models\JobOrder;
use App\Services\Costing\SheetfedCostCalculator;
use App\Support\Permissions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;

class DuplicateJobOrder
{
    public function handle(JobOrder $jobOrder): JobOrder
    {
        Gate::authorize('create', JobOrder::class);
        Gate::authorize('view', $jobOrder);
        abort_unless(Permissions::allows('job-orders', 'reorder') && in_array((string) $jobOrder->status, ['completed', 'cancelled'], true), 403);

        $services = app(JobSpecificationNormalizer::class)->forForm($jobOrder->job_type, $jobOrder->services);
        $spec = Arr::only($services, [
            'spec_version', 'costing_version', 'printing_ups', 'diecutting_ups', 'numbering_ups', 'pieces_per_sheet',
            ...JobSpecificationNormalizer::BOOK_ONLY_KEYS,
        ]);
        $spec['product'] = Arr::only($services['product'] ?? [], [
            'width_mm', 'height_mm', 'length_mm', 'shape', 'binding', 'page_count', 'artwork_source', 'artwork_revision',
            'dieline_id', 'dieline_source', 'dieline_imposition_id', 'measured_blank_width_mm', 'measured_blank_height_mm',
            'blank_dimensions_confirmed', 'requires_gluing', 'consumables_confirmed', 'finish',
        ]);
        $spec['product']['repeat_of'] = $jobOrder->id;
        $spec['product']['finished_size'] = $jobOrder->size;
        foreach ([
            'components' => ['name', 'role', 'material_id', 'machine_id', 'precut_machine_id', 'width_mm', 'height_mm',
                'bleed_mm', 'gap_mm', 'page_gap_mm', 'grain_axis', 'print_sides', 'printing_method', 'front', 'back',
                'front_colors', 'back_colors', 'back_same_as_front', 'ink_item_id', 'plate_item_id', 'ink_coverage_percent',
                'blank_dimensions_confirmed', 'layout_confirmed', 'layout_key', 'units_per_product', 'dieline_imposition_id', 'signature_pages'],
            'finishing' => ['name', 'machine_id', 'basis', 'component_role'],
            'consumables' => ['name', 'material_id', 'basis', 'component_role', 'operation_machine_id', 'quantity_per_basis'],
        ] as $group => $keys) {
            $spec[$group] = collect($services[$group] ?? [])->map(fn (array $row): array => Arr::only($row, $keys))->values()->all();
        }
        foreach ($jobOrder->calculation_snapshot['layouts'] ?? [] as $index => $layout) {
            if ($jobOrder->job_type === 'packages' && isset($spec['components'][$index], $layout['key']) && ($layout['verified'] ?? true)) {
                $spec['components'][$index]['layout_key'] = $layout['key'];
                $spec['components'][$index]['confirmed_geometry'] = SheetfedCostCalculator::layoutGeometry($layout);
            }
        }

        return new JobOrder([
            ...$jobOrder->only(['name', 'production_mode', 'partner_id', 'job_type', 'quantity', 'size', 'instructions']),
            'output_inventory_item_id' => $jobOrder->isInternal() ? $jobOrder->output_inventory_item_id : null,
            'status' => 'draft', 'uses_production_ticket' => true, 'submission_date' => today(),
            'services' => $spec, 'advance_paid' => false, 'advance_amount' => 0,
        ]);
    }
}
