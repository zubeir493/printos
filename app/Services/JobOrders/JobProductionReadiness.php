<?php

namespace App\Services\JobOrders;

use App\Models\CostEstimate;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Support\WarehouseAccess;
use Illuminate\Validation\ValidationException;

class JobProductionReadiness
{
    public function __construct(
        private JobDraft $draft,
        private JobOrderCalculationService $calculation,
    ) {}

    public function forDraft(array $data, ?JobOrder $record, ?CostEstimate $estimate, mixed $unitPrice): array
    {
        $job = $record ? clone $record : new JobOrder(['uses_production_ticket' => true, 'status' => 'draft']);
        $job->fill($data);
        if ($record?->proforma_task_id) {
            return $this->forJob($record);
        }

        $preview = null;
        if ($estimate) {
            $preview = $this->calculation->projectEstimate($estimate);
        } elseif ($job->job_type === 'packages' && (($job->services['costing_version'] ?? null) === 'sheetfed-v2' || ! $record || filled(data_get($data, 'services.components.0.material_id')))) {
            $input = $this->draft->prepareCarton($data);
            $warehouseId = $job->production_warehouse_id;
            $preview = $this->calculation->preview($input, $warehouseId && WarehouseAccess::allows($warehouseId) ? $warehouseId : null);
            $job->services = $input['services'];
        }

        $materialsConflict = false;
        if (! $preview && in_array($job->job_type, ['books', 'labels', 'stickers'], true) && ($job->services['costing_version'] ?? null) === 'sheetfed-v2' && ! empty($job->services['components'])) {
            $warehouseId = $job->production_warehouse_id;
            $preview = $this->calculation->preview($data, $warehouseId && WarehouseAccess::allows($warehouseId) ? $warehouseId : null);
        }
        if ($preview) {
            try {
                $job->paper = $this->calculation->reconcilePaper($job->paper ?? [], $preview['paper']);
            } catch (ValidationException) {
                $materialsConflict = true;
            }
            $job->deliverables = $this->calculation->mergeDeliverables($job->deliverables ?? [], $preview['deliverables']);
            $job->machine_plan = $preview['machine_plan'];
            $job->calculation_snapshot = $preview['calculation_snapshot'];
            $job->estimated_production_costs = ($preview['is_complete'] ?? true) ? $preview['estimated_production_costs'] : null;
            $job->size = $preview['size'] ?: $job->size;
            if (! $job->isInternal() && ! $record?->pricingIsLocked() && ($record?->services['commercial']['pricing_mode'] ?? null) !== 'agreed') {
                $job->subtotal = $preview['subtotal'];
            }
        }
        if ($job->isDirty(['services', 'quantity', 'paper', 'size'])) {
            $job->cost_reviewed_at = null;
        }
        if (filled($unitPrice) && ! $job->isInternal()) {
            $job->subtotal = (float) $unitPrice * (int) $job->quantity;
        }

        return $this->forJob($job, $materialsConflict);
    }

    public function forJob(JobOrder $job, bool $materialsConflict = false): array
    {
        $warehouse = $job->production_warehouse_id;
        $warehouseVisible = ! $warehouse || WarehouseAccess::allows($warehouse);
        $materials = $warehouseVisible ? $job->materialsSummaryFor($warehouse) : [];
        $layoutPending = in_array($job->job_type, ['packages', 'books', 'labels', 'stickers'], true)
            && ($job->services['costing_version'] ?? null) === 'sheetfed-v2'
            && ! ($job->calculation_snapshot['layout_verified'] ?? false);
        $board = data_get($job->services, 'components.0.material_id');
        $files = collect($job->deliverables ?? [])->filter(fn (array $file): bool => filled($file['label'] ?? null))->map(function (array $file) use ($job): array {
            $label = $file['label'];
            if (($file['type'] ?? null) === 'dieline') {
                return ['label' => $label, 'state' => $job->hasLinkedDieline() ? 'Linked' : 'Link or create dieline', 'ready' => $job->hasLinkedDieline()];
            }
            $relation = $file['type'] === 'text_file' ? $job->textFiles() : $job->artworks();
            $matching = $relation->where('deliverable', $label);
            $ready = $job->exists && (clone $matching)->where('is_approved', true)->exists();

            return ['label' => $label, 'state' => $ready ? 'Approved' : ($job->exists && $matching->exists() ? 'Proof / approval pending' : 'File required'), 'ready' => $ready];
        })->values()->all();

        $route = collect($job->machine_plan ?? [])->filter(fn (array $step): bool => filled($step['label'] ?? null) && filled($step['machine_id'] ?? null))
            ->sortBy('sequence')->pluck('label')->unique()->values()->all();
        $issues = in_array((string) $job->status, ['draft', 'design'], true) ? $job->productionReleaseIssues() : [];
        $routePending = $layoutPending || (($job->services['costing_version'] ?? null) === 'sheetfed-v2' && (! $route || ! empty($job->calculation_snapshot['diagnostics'])));
        $commercial = null;
        if (! $job->isInternal()) {
            $commercial = match (true) {
                filled($job->proforma_task_id) => 'Approved'.($job->proforma ? ' · '.$job->proforma->proforma_number : ''),
                ! $job->partner_id => 'Select customer',
                (float) $job->subtotal <= 0 => 'Customer price required',
                ($job->estimated_production_costs === null || ! $job->cost_reviewed_at) && $job->uses_production_ticket => 'Cost approval required',
                default => 'Approved for production',
            };
        }

        return [
            'materials' => $materials,
            'warehouseVisible' => $warehouseVisible,
            'boardName' => $layoutPending && $board ? InventoryItem::query()->whereKey($board)->value('name') : null,
            'layoutPending' => $layoutPending,
            'materialsConflict' => $materialsConflict,
            'files' => $files,
            'route' => $route,
            'routePending' => $routePending,
            'commercial' => $commercial,
            'commercialReady' => str_starts_with($commercial ?? '', 'Approved'),
            'issues' => $issues,
            'additionalIssues' => array_values(array_diff($issues, [
                ...(collect($files)->contains('ready', false) ? ['Approve all required artwork and text files.', 'Link a dieline for each required dieline deliverable.'] : []),
                ...($routePending ? ['Have estimating confirm the production setup.'] : []),
                ...($commercial !== null ? ['Select the customer.', 'Have Finance or Admin approve the estimated production cost.', 'Record the agreed customer price.'] : []),
            ])),
            'released' => ! in_array((string) $job->status, ['draft', 'design'], true),
        ];
    }
}
