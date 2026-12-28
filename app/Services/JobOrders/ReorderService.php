<?php

namespace App\Services\JobOrders;

use App\Models\CostEstimate;
use App\Models\JobOrder;
use App\Models\JobOrderComponent;
use App\Models\ProformaItem;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Services\Costing\CostEstimateService;
use App\Services\Costing\EstimatorRecipe;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ReorderService
{
    public function __construct(
        private CostEstimateService $estimateService,
        private CreateJobTicket $tickets,
        private TicketSpecification $specifications,
    ) {}

    /**
     * @param  array{
     *     quantity?: int|null,
     *     reuse_tooling?: bool,
     *     partner_id?: int|null,
     *     deadline?: mixed,
     * }  $options
     */
    public function createRequoteEstimate(JobOrder $jobOrder, array $options = []): CostEstimate
    {
        return DB::transaction(function () use ($jobOrder, $options): CostEstimate {
            $locked = JobOrder::query()
                ->with(['components', 'costEstimate.lines', 'salesOrderItem', 'artworks', 'dielines'])
                ->lockForUpdate()
                ->findOrFail($jobOrder->id);

            $quantity = (int) ($options['quantity'] ?? $locked->quantity);
            if ($quantity < 1) {
                throw ValidationException::withMessages(['quantity' => 'Quantity must be at least 1.']);
            }

            $source = $locked->costEstimate;
            $reuseTooling = (bool) ($options['reuse_tooling'] ?? false);
            $artworkId = $this->resolveArtworkId($locked);
            $dielineId = $this->resolveDielineId($locked);
            $services = $this->cloneServicesForRequote($locked, $source);

            $estimate = CostEstimate::create([
                'job_type' => $source?->job_type ?? $locked->job_type,
                'partner_id' => $options['partner_id'] ?? $locked->partner_id,
                'parent_job_order_id' => $locked->id,
                'reuse_tooling' => $reuseTooling,
                'artwork_id' => $artworkId,
                'dieline_id' => $dielineId,
                'description' => $source?->description ?? $locked->name,
                'quantity' => $quantity,
                'deadline' => $options['deadline'] ?? today()->addWeek(),
                'services' => $services,
                'remarks' => $source?->remarks ?? $locked->remarks,
                'formula_version' => $source?->formula_version ?? 'sheetfed-v2',
                'status' => 'draft',
                'price_comparison' => $this->buildPriceComparison($locked, $source),
            ]);

            return $this->estimateService->recalculate($estimate);
        }, attempts: 3);
    }

    /**
     * @param  array{
     *     pricing_mode?: string,
     *     quantity?: int|null,
     *     reuse_tooling?: bool,
     *     promised_delivery_date?: mixed,
     *     artwork_unchanged?: bool,
     *     advance_required?: float|int|string|null,
     *     remarks?: string|null,
     * }  $options
     */
    public function createDirectRepeatOrder(JobOrder $jobOrder, array $options = []): SalesOrder
    {
        return DB::transaction(function () use ($jobOrder, $options): SalesOrder {
            $locked = JobOrder::query()
                ->with(['components', 'costEstimate.lines', 'salesOrder', 'salesOrderItem', 'artworks', 'dielines'])
                ->lockForUpdate()
                ->findOrFail($jobOrder->id);

            if (! $locked->partner_id) {
                throw ValidationException::withMessages(['partner_id' => 'Only customer job orders can be reordered directly into a sales order.']);
            }

            $quantity = (int) ($options['quantity'] ?? $locked->quantity);
            if ($quantity < 1) {
                throw ValidationException::withMessages(['quantity' => 'Quantity must be at least 1.']);
            }

            $pricingMode = $options['pricing_mode'] ?? ($locked->cost_estimate_id ? 'recalculated' : 'last_agreed');
            if (! in_array($pricingMode, ['last_agreed', 'recalculated'], true)) {
                throw ValidationException::withMessages(['pricing_mode' => 'Choose either last agreed or recalculated pricing.']);
            }

            $reuseTooling = (bool) ($options['reuse_tooling'] ?? $this->hasReusableTooling($locked));
            $artworkId = $this->resolveArtworkId($locked);
            $dielineId = $this->resolveDielineId($locked);
            $artworkUnchanged = (bool) ($options['artwork_unchanged'] ?? true);
            $dueDate = $options['promised_delivery_date'] ?? today()->addWeek();
            $proofStatus = $artworkUnchanged ? 'approved' : 'pending';
            $advanceRequired = max(0, (float) ($options['advance_required'] ?? 0));

            if ($pricingMode === 'recalculated') {
                return $this->repeatWithRecalculatedPrice(
                    $locked,
                    $quantity,
                    $reuseTooling,
                    $artworkId,
                    $dielineId,
                    $proofStatus,
                    $dueDate,
                    $advanceRequired,
                    $options['remarks'] ?? $locked->remarks,
                );
            }

            return $this->repeatWithLastAgreedPrice(
                $locked,
                $quantity,
                $reuseTooling,
                $artworkId,
                $dielineId,
                $proofStatus,
                $dueDate,
                $advanceRequired,
                $options['remarks'] ?? $locked->remarks,
            );
        }, attempts: 3);
    }

    public function hasReusableTooling(JobOrder $jobOrder): bool
    {
        if (filled($jobOrder->dieline_id) || filled($jobOrder->artwork_id)) {
            return true;
        }

        if ($jobOrder->relationLoaded('components')) {
            return $jobOrder->components->contains(fn (JobOrderComponent $part): bool => filled($part->plate_reference) || filled($part->dieline_id));
        }

        return $jobOrder->components()
            ->where(fn ($query) => $query->whereNotNull('plate_reference')->orWhereNotNull('dieline_id'))
            ->exists();
    }

    private function repeatWithRecalculatedPrice(
        JobOrder $jobOrder,
        int $quantity,
        bool $reuseTooling,
        ?int $artworkId,
        ?int $dielineId,
        string $proofStatus,
        mixed $dueDate,
        float $advanceRequired,
        ?string $remarks,
    ): SalesOrder {
        if (! $jobOrder->cost_estimate_id) {
            throw ValidationException::withMessages(['pricing_mode' => 'No linked cost estimate was found. Use Re-Quote or choose the last agreed price.']);
        }

        $estimate = $this->createRequoteEstimate($jobOrder, [
            'quantity' => $quantity,
            'reuse_tooling' => $reuseTooling,
            'partner_id' => $jobOrder->partner_id,
            'deadline' => $dueDate,
        ]);

        $estimate = $this->estimateService->finalize($estimate);
        $line = ProformaItem::fromEstimate($estimate);
        $subtotal = (int) round((float) $line->total * 100);
        $tax = (int) round((float) $estimate->tax_amount * 100);

        $order = SalesOrder::create([
            'partner_id' => $jobOrder->partner_id,
            'order_date' => today(),
            'promised_delivery_date' => $dueDate,
            'payment_mode' => 'credit',
            'status' => 'draft',
            'warehouse_id' => null,
            'vat_rate' => $estimate->vat_rate,
            'advance_required' => $advanceRequired,
            'remarks' => $remarks,
        ]);

        $orderItem = $order->salesOrderItems()->create([
            'cost_estimate_id' => $estimate->id,
            'description' => $line->description,
            'quantity' => $line->quantity,
            'unit_price' => $line->unit_price,
        ]);

        $spec = $this->specifications->fromEstimate($estimate);
        $spec = $this->mergePreservedJobTooling($spec, $jobOrder, $artworkId, $dielineId, $reuseTooling, $proofStatus, $dueDate);

        $this->tickets->handle($orderItem, $spec);
        $estimate->update(['status' => 'converted']);
        $order->refresh()->update([
            'subtotal' => $subtotal / 100,
            'tax_amount' => $tax / 100,
            'total' => ($subtotal + $tax) / 100,
            'status' => 'confirmed',
        ]);

        return $order->refresh()->load(['salesOrderItems', 'jobOrders.components']);
    }

    private function repeatWithLastAgreedPrice(
        JobOrder $jobOrder,
        int $quantity,
        bool $reuseTooling,
        ?int $artworkId,
        ?int $dielineId,
        string $proofStatus,
        mixed $dueDate,
        float $advanceRequired,
        ?string $remarks,
    ): SalesOrder {
        $unitPrice = $jobOrder->salesOrderItem?->unit_price ?? $jobOrder->costEstimate?->unit_price;
        if ($unitPrice === null || (float) $unitPrice < 0) {
            throw ValidationException::withMessages(['pricing_mode' => 'No previous agreed unit price is available. Choose Re-Quote instead.']);
        }

        $settings = Setting::getSettings();
        $vatRate = $jobOrder->salesOrder?->vat_rate ?? ($settings->vat_enabled ? (float) $settings->vat_rate : 0.0);

        $order = SalesOrder::create([
            'partner_id' => $jobOrder->partner_id,
            'order_date' => today(),
            'promised_delivery_date' => $dueDate,
            'payment_mode' => 'credit',
            'status' => 'draft',
            'warehouse_id' => null,
            'vat_rate' => $vatRate,
            'advance_required' => $advanceRequired,
            'remarks' => $remarks,
        ]);

        $orderItem = $order->salesOrderItems()->create([
            'cost_estimate_id' => null,
            'description' => $jobOrder->name ?: str((string) $jobOrder->job_type)->headline()->value(),
            'quantity' => $quantity,
            'unit_price' => (float) $unitPrice,
        ]);

        $ratio = $jobOrder->quantity > 0 ? $quantity / (int) $jobOrder->quantity : 1.0;
        $spec = [
            'job_type' => $jobOrder->job_type,
            'priority' => $jobOrder->priority ?? 'normal',
            'production_due_date' => $dueDate,
            'size' => $jobOrder->size,
            'finishing_summary' => $jobOrder->finishing_summary ?? [],
            'services' => $jobOrder->services ?? [],
            'deliverables' => $jobOrder->deliverables ?? [],
            'instructions' => $jobOrder->instructions,
            'paper' => $this->scalePaper($jobOrder->paper ?? [], $ratio),
            'components' => $this->componentsFromJobOrder($jobOrder, $ratio, $quantity),
            'parent_job_order_id' => $jobOrder->id,
            'is_repeat' => true,
            'reuse_tooling' => $reuseTooling,
            'artwork_id' => $artworkId,
            'dieline_id' => $dielineId,
            'proof_status' => $proofStatus,
        ];

        $this->tickets->handle($orderItem, $spec);
        $order->recalculateTotals();
        $order->refresh()->update(['status' => 'confirmed']);

        return $order->refresh()->load(['salesOrderItems', 'jobOrders.components']);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function mergePreservedJobTooling(
        array $spec,
        JobOrder $jobOrder,
        ?int $artworkId,
        ?int $dielineId,
        bool $reuseTooling,
        string $proofStatus,
        mixed $dueDate,
    ): array {
        $previousComponents = $jobOrder->components->values();
        $components = array_values($spec['components'] ?? []);

        foreach ($components as $index => &$part) {
            $match = $this->findMatchingComponent($previousComponents, $index, $part['name'] ?? null);
            if ($match) {
                $part['plate_reference'] = $part['plate_reference'] ?? $match->plate_reference;
                $part['dieline_id'] = $part['dieline_id'] ?? $match->dieline_id;
                $part['remarks'] = $part['remarks'] ?? $match->remarks;
            }
        }
        unset($part);

        return [
            ...$spec,
            'components' => $components,
            'priority' => $jobOrder->priority ?? 'normal',
            'production_due_date' => $dueDate,
            'deliverables' => $jobOrder->deliverables ?? ($spec['deliverables'] ?? []),
            'instructions' => $jobOrder->instructions ?? ($spec['instructions'] ?? null),
            'parent_job_order_id' => $jobOrder->id,
            'is_repeat' => true,
            'reuse_tooling' => $reuseTooling,
            'artwork_id' => $artworkId,
            'dieline_id' => $dielineId,
            'proof_status' => $proofStatus,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cloneServicesForRequote(JobOrder $jobOrder, ?CostEstimate $source): array
    {
        if ($source) {
            $services = $source->services ?? [];
            $isSheetfed = ($services['costing_version'] ?? null) === 'sheetfed-v2';
            $previousComponents = $jobOrder->components->values();

            if (is_array($services['components'] ?? null) && $services['components'] !== []) {
                $cloned = [];
                $index = 0;
                foreach ($services['components'] as $key => $component) {
                    if (! is_array($component)) {
                        $index++;

                        continue;
                    }
                    $match = $this->findMatchingComponent($previousComponents, $index, $component['name'] ?? null);
                    if ($match) {
                        $component['plate_reference'] = $component['plate_reference'] ?? $match->plate_reference;
                        $component['dieline_id'] = $component['dieline_id'] ?? $match->dieline_id;
                    }
                    $cloned[$isSheetfed ? (string) Str::uuid() : $key] = $component;
                    $index++;
                }
                $services['components'] = $cloned;
            } elseif ($previousComponents->contains(fn (JobOrderComponent $part): bool => filled($part->plate_reference) || filled($part->dieline_id))) {
                $services['components'] = $previousComponents->map(fn (JobOrderComponent $part): array => [
                    'name' => $part->name,
                    'plate_reference' => $part->plate_reference,
                    'dieline_id' => $part->dieline_id,
                ])->all();
            }

            return $services;
        }

        $family = in_array($jobOrder->job_type, ['books', 'labels', 'packages', 'stickers'], true) ? $jobOrder->job_type : 'packages';
        $binding = (string) ($jobOrder->services['binding_type'] ?? $jobOrder->services['binding'] ?? 'perfect');
        $template = EstimatorRecipe::template($family, in_array($binding, ['saddle', 'perfect', 'hardcover'], true) ? $binding : 'perfect');
        $components = [];

        foreach ($jobOrder->components as $index => $part) {
            $defaults = $template['components'][$index] ?? $template['components'][0];
            $components[(string) Str::uuid()] = [
                ...$defaults,
                'name' => $part->name,
                'material_id' => $part->inventory_item_id,
                'width_mm' => $part->flat_width !== null ? (float) $part->flat_width : null,
                'height_mm' => $part->flat_height !== null ? (float) $part->flat_height : null,
                'pages' => $part->pages,
                'front_colors' => (int) $part->colors_front,
                'back_colors' => (int) $part->colors_back,
                'plate_reference' => $part->plate_reference,
                'dieline_id' => $part->dieline_id,
                'layout_confirmed' => false,
            ];
        }

        return [
            'costing_version' => 'sheetfed-v2',
            'product' => array_filter([
                'binding' => $family === 'books' ? $binding : null,
                'page_count' => $jobOrder->services['page_no'] ?? $jobOrder->services['page_count'] ?? null,
                'consumables_confirmed' => false,
            ], fn (mixed $value): bool => $value !== null),
            'components' => $components !== [] ? $components : $template['components'],
            'finishing' => $template['finishing'],
            'consumables' => [],
            'commercial' => ['pricing_mode' => 'margin', 'profit_percent' => 20, 'discount_percent' => 0],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPriceComparison(JobOrder $jobOrder, ?CostEstimate $source): array
    {
        $previousUnitPrice = $jobOrder->salesOrderItem?->unit_price ?? $source?->unit_price;
        $previousTotal = $jobOrder->salesOrderItem?->total ?? $source?->total;
        $previousMaterialCost = null;
        $previousMaterialPerUnit = null;

        if ($source && $source->lines->isNotEmpty()) {
            $materialTotal = 0.0;
            foreach ($source->lines as $line) {
                if ($line->category !== 'Material' || CostEstimate::isToolingLine($line->toArray())) {
                    continue;
                }
                $materialTotal += (float) $line->total;
            }
            $previousMaterialCost = round($materialTotal, 2);
            $previousMaterialPerUnit = $materialTotal / max(1, (int) ($source->quantity ?: $jobOrder->quantity));
        }

        return [
            'previous_job_order_id' => $jobOrder->id,
            'previous_job_order_number' => $jobOrder->job_order_number,
            'previous_quantity' => (int) $jobOrder->quantity,
            'previous_unit_price' => $previousUnitPrice !== null ? round((float) $previousUnitPrice, 6) : null,
            'previous_total' => $previousTotal !== null ? round((float) $previousTotal, 2) : null,
            'previous_material_cost' => $previousMaterialCost,
            'previous_material_cost_per_unit' => $previousMaterialPerUnit !== null ? round($previousMaterialPerUnit, 6) : null,
            'currency_code' => $source?->currency_code ?? Setting::getSettings()->currency_code,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $paper
     * @return array<int, array<string, mixed>>
     */
    private function scalePaper(array $paper, float $ratio): array
    {
        return array_values(array_map(function (array $row) use ($ratio): array {
            if ($ratio !== 1.0) {
                if (isset($row['required_quantity'])) {
                    $row['required_quantity'] = round((float) $row['required_quantity'] * $ratio, 4);
                }
                if (isset($row['reserve_quantity'])) {
                    $row['reserve_quantity'] = round((float) $row['reserve_quantity'] * $ratio, 4);
                }
            }

            return $row;
        }, array_filter($paper, 'is_array')));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function componentsFromJobOrder(JobOrder $jobOrder, float $ratio, int $quantity): array
    {
        $components = $jobOrder->components->values();

        return $components->map(function (JobOrderComponent $part) use ($jobOrder, $ratio, $quantity, $components): array {
            $baseNet = (int) $part->net_sheets > 0 ? (int) $part->net_sheets : $quantity;
            $scaledNet = $ratio === 1.0 ? $baseNet : (int) max(1, ceil((int) $part->net_sheets > 0 ? (int) $part->net_sheets * $ratio : $quantity));
            $originalWaste = max(0, (int) $part->waste_sheets);
            if ($ratio === 1.0 || $originalWaste === 0) {
                $scaledWaste = $originalWaste;
            } else {
                $fixedSetupWaste = min($originalWaste, $this->resolveFixedSetupWaste($jobOrder, $part, $components->count()));
                $variableWaste = max(0, $originalWaste - $fixedSetupWaste);
                $scaledWaste = $fixedSetupWaste + (int) max(0, ceil($variableWaste * $ratio));
            }

            return [
                ...Arr::only($part->toArray(), [
                    'name', 'inventory_item_id', 'flat_width', 'flat_height', 'pages',
                    'colors_front', 'colors_back', 'finishing_steps', 'plate_reference', 'dieline_id', 'remarks',
                ]),
                'ups' => max(1, (int) $part->ups),
                'net_sheets' => $scaledNet,
                'waste_sheets' => $scaledWaste,
            ];
        })->all();
    }

    private function resolveFixedSetupWaste(JobOrder $jobOrder, JobOrderComponent $part, int $componentCount): int
    {
        $operations = $jobOrder->costEstimate?->calculation_snapshot['operations'] ?? null;
        if (is_array($operations) && $operations !== []) {
            $pressOps = array_values(array_filter(
                $operations,
                fn (mixed $op): bool => is_array($op) && array_key_exists('setup_waste_per_pass', $op),
            ));

            $expectedLabel = $part->name.' · press';
            $matchedOps = array_values(array_filter(
                $pressOps,
                fn (array $op): bool => strcasecmp((string) ($op['label'] ?? ''), $expectedLabel) === 0,
            ));

            if ($matchedOps === [] && $componentCount === 1 && count($pressOps) === 1) {
                $matchedOps = $pressOps;
            }

            if ($matchedOps !== []) {
                $fixedWaste = 0;
                foreach ($matchedOps as $op) {
                    $setupWastePerPass = (int) ceil(max(0.0, (float) ($op['setup_waste_per_pass'] ?? 0)));
                    $passesPerForm = max(1, (int) ($op['passes_per_form'] ?? 1));
                    $forms = max(1, (int) ($op['forms'] ?? 1));
                    $fixedWaste += $setupWastePerPass * $passesPerForm * $forms;
                }

                return $fixedWaste;
            }
        }

        $jobOrder->loadMissing('productionPlanItems.machine');
        $planItem = $jobOrder->productionPlanItems
            ->where('job_order_component_id', $part->id)
            ->where('operation_type', 'printing')
            ->sortByDesc('id')
            ->first();

        if ($planItem?->machine) {
            return (int) ceil(max(0.0, (float) $planItem->machine->setup_waste)) * max(1, (int) $planItem->planned_rounds);
        }

        return max(0, (int) $part->waste_sheets);
    }

    /**
     * @param  Collection<int, JobOrderComponent>  $components
     */
    private function findMatchingComponent($components, int $index, ?string $name): ?JobOrderComponent
    {
        if (filled($name)) {
            $byName = $components->first(fn (JobOrderComponent $part): bool => strcasecmp($part->name, $name) === 0);
            if ($byName) {
                return $byName;
            }
        }

        return $components->get($index);
    }

    private function resolveArtworkId(JobOrder $jobOrder): ?int
    {
        if (filled($jobOrder->artwork_id)) {
            return (int) $jobOrder->artwork_id;
        }

        $approved = $jobOrder->artworks->where('is_approved', true)->sortByDesc('id')->first();

        return ($approved ?? $jobOrder->artworks->sortByDesc('id')->first())?->id;
    }

    private function resolveDielineId(JobOrder $jobOrder): ?int
    {
        if (filled($jobOrder->dieline_id)) {
            return (int) $jobOrder->dieline_id;
        }

        return $jobOrder->dielines->sortByDesc('id')->first()?->id;
    }
}
