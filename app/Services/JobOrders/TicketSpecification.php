<?php

namespace App\Services\JobOrders;

use App\Models\CostEstimate;
use App\Models\DielineImposition;
use App\Models\ProformaItem;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class TicketSpecification
{
    /** @return array<string, mixed> */
    public function forLine(ProformaItem $line, string $jobType): array
    {
        $spec = ['job_type' => $jobType, 'size' => $line->size, 'paper' => $line->paper ?? [], 'deliverables' => $line->deliverables ?? [], 'instructions' => $line->instructions];
        if (! $line->cost_estimate_id) {
            return $spec;
        }
        $estimate = $line->costEstimate;
        if (! $estimate || (int) $estimate->quantity !== (int) $line->quantity || ! in_array($estimate->status, ['finalized', 'converted'], true)) {
            throw ValidationException::withMessages(['items' => 'Choose a finalized estimate with the quoted quantity.']);
        }

        return $this->fromEstimate($estimate);
    }

    /** @return array<string, mixed> */
    public function fromEstimate(CostEstimate $estimate): array
    {
        $services = $estimate->services ?? [];
        $product = $services['product'] ?? [];
        $layouts = collect($estimate->calculation_snapshot['layouts'] ?? []);
        $finishes = collect($services['finishing'] ?? []);
        $parts = [];
        $paper = [];
        foreach (array_values(array_filter($services['components'] ?? [], 'is_array')) as $index => $part) {
            $role = $part['role'] ?? 'stock';
            $name = $part['name'] ?? str($role)->headline()->value();
            $sheets = $layouts->filter(fn (array $layout): bool => isset($layout['component_index'])
                ? $layout['component_index'] === $index
                : ($layout['role'] ?? null) === $role);
            if ($sheets->isEmpty() || empty($part['material_id'])) {
                throw ValidationException::withMessages(['items' => "Missing stock or imposition for {$name}."]);
            }
            $layout = $sheets->first();
            $componentDielineId = $part['dieline_id'] ?? null;
            if (! $componentDielineId && filled($part['dieline_imposition_id'] ?? null)) {
                $componentDielineId = DielineImposition::query()->whereKey($part['dieline_imposition_id'])->value('dieline_id');
            }
            $parts[] = [
                'name' => $name, 'inventory_item_id' => $part['material_id'],
                'flat_width' => $layout['flat_width_mm'] ?? $part['width_mm'] ?? $product['width_mm'] ?? $layout['sheet_width_mm'] ?? null,
                'flat_height' => $layout['flat_height_mm'] ?? $part['height_mm'] ?? $product['height_mm'] ?? $layout['sheet_height_mm'] ?? null,
                'pages' => $role === 'text' ? ($product['page_count'] ?? null) : ($part['pages'] ?? null),
                'ups' => $layout['ups'] ?? 1, 'net_sheets' => $sheets->sum('net_press_sheets'),
                'waste_sheets' => $sheets->sum('waste_sheets'),
                'colors_front' => $part['front_colors'] ?? 0, 'colors_back' => $part['back_colors'] ?? 0,
                'finishing_steps' => $finishes->filter(fn (array $row): bool => ($row['basis'] ?? 'products') === 'sheets' && ($row['component_role'] ?? 'stock') === $role)->pluck('name')->filter()->values()->all(),
                'plate_reference' => $part['plate_reference'] ?? null,
                'dieline_id' => $componentDielineId,
                'remarks' => $layout['machine_name'] ?? null,
            ];
            $paper[] = ['inventory_item_id' => $part['material_id'], 'required_quantity' => $sheets->sum('parent_sheets'), 'reserve_quantity' => 0];
        }
        $steps = $finishes->filter(fn (array $row): bool => ($row['basis'] ?? 'products') === 'products')->pluck('name');
        if (filled($product['binding'] ?? null) && $estimate->job_type === 'books') {
            $steps->push(str($product['binding'])->headline()->value().' binding');
        }

        $isRepeat = filled($estimate->parent_job_order_id);

        return [
            'job_type' => $estimate->job_type, 'quantity' => $estimate->quantity,
            'size' => isset($product['width_mm'],$product['height_mm']) ? $product['width_mm'].' x '.$product['height_mm'].' mm' : null,
            'components' => $parts, 'paper' => $paper, 'production_due_date' => $estimate->deadline ?? today()->addWeek(),
            'finishing_summary' => $steps->filter()->unique()->values()->all(),
            'services' => Arr::only($product, ['page_count', 'binding', 'shape', 'width_mm', 'height_mm']),
            'parent_job_order_id' => $estimate->parent_job_order_id,
            'is_repeat' => $isRepeat,
            'reuse_tooling' => (bool) $estimate->reuse_tooling,
            'artwork_id' => $estimate->artwork_id,
            'dieline_id' => $estimate->dieline_id,
            'proof_status' => $isRepeat && filled($estimate->artwork_id) ? 'approved' : ($isRepeat ? 'pending' : 'not_required'),
        ];
    }
}
