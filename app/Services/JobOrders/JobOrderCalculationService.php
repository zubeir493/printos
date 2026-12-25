<?php

namespace App\Services\JobOrders;

use App\Filament\Support\PanelAccess;
use App\Models\CostEstimate;
use App\Models\Dieline;
use App\Models\DielineImposition;
use App\Models\InventoryBalance;
use App\Models\JobOrder;
use App\Services\Costing\CostingResult;
use App\Services\Costing\EstimateArithmetic;
use App\Services\Costing\EstimatorRecipe;
use App\Services\Costing\SheetfedCostCalculator;
use App\Support\WarehouseAccess;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class JobOrderCalculationService
{
    public function __construct(
        private JobSpecificationNormalizer $normalizer,
        private SheetfedCostCalculator $calculator,
        private EstimatorRecipe $recipe,
        private JobProductionCosting $productionCosting,
    ) {}

    /**
     * Normalize a Job Order draft array into the input shape consumed by SheetfedCostCalculator.
     *
     * @param  array<string, mixed>  $jobData
     * @return array<string, mixed>
     */
    public function normalizeForCalculator(array $jobData): array
    {
        $jobType = (string) ($jobData['job_type'] ?? 'packages');
        $rawServices = is_array($jobData['services'] ?? null) ? $jobData['services'] : [];
        $product = is_array($rawServices['product'] ?? null) ? $rawServices['product'] : [];
        $components = is_array($rawServices['components'] ?? null) ? array_values(array_filter($rawServices['components'], 'is_array')) : [];

        if ($jobType !== 'books' && $components !== []) {
            $primary = $components[0];
            $inkInfo = $this->normalizer->describeComponentInks($primary);
            $primary['role'] = $primary['role'] ?? 'stock';
            $primary['front_colors'] = $inkInfo['front_colors'];
            $primary['back_colors'] = $inkInfo['back_colors'];

            if (filled($product['measured_blank_width_mm'] ?? null) && empty($primary['dieline_imposition_id'])) {
                $primary['width_mm'] = (float) $product['measured_blank_width_mm'];
            }
            if (filled($product['measured_blank_height_mm'] ?? null) && empty($primary['dieline_imposition_id'])) {
                $primary['height_mm'] = (float) $product['measured_blank_height_mm'];
            }
            if (array_key_exists('blank_dimensions_confirmed', $product) && empty($primary['dieline_imposition_id'])) {
                $primary['blank_dimensions_confirmed'] = (bool) $product['blank_dimensions_confirmed'];
            }
            if (! array_key_exists('dieline_imposition_id', $primary) && filled($product['dieline_imposition_id'] ?? null)) {
                $primary['dieline_imposition_id'] = (int) $product['dieline_imposition_id'];
            }

            $components[0] = $primary;
        }

        return [
            'job_type' => $jobType,
            'quantity' => (int) ($jobData['quantity'] ?? 0),
            'services' => [
                ...$rawServices,
                'spec_version' => JobSpecificationNormalizer::SPEC_VERSION,
                'costing_version' => 'sheetfed-v2',
                'product' => $product,
                'components' => $components,
            ],
        ];
    }

    /**
     * Preview calculation without creating any operational records, reservations, or postings.
     *
     * @param  array<string, mixed>  $jobData
     * @return array<string, mixed>
     */
    public function preview(array $jobData, ?int $warehouseId = null): array
    {
        if ($warehouseId !== null) {
            WarehouseAccess::authorize($warehouseId);
        }

        $normalized = $this->normalizeForCalculator($jobData);
        $result = $this->calculator->calculate($normalized, fresh: true);
        $availability = $this->overlayAvailability($result->materialConsumption, $warehouseId);
        $projection = $this->projectResult($result, [
            'quantity' => $normalized['quantity'],
            'job_type' => $normalized['job_type'],
            'services' => $normalized['services'],
            'availability' => $availability,
            'source_estimate_id' => $jobData['source_estimate_id'] ?? $jobData['cost_estimate_id'] ?? null,
        ]);

        if (in_array($normalized['job_type'], ['packages', 'books', 'labels', 'stickers'], true)) {
            $roles = collect($normalized['services']['components'])->pluck('role')->filter()->unique();
            $verified = $result->layouts !== [] && collect($result->layouts)->every('verified', true)
                && $roles->diff(collect($result->layouts)->pluck('role'))->isEmpty();
            $projection['calculation_snapshot']['layout_verified'] = $verified;
            if (! $verified) {
                $projection['paper'] = $projection['machine_plan'] = $availability = [];
                $projection['calculation_snapshot']['material_consumption'] = [];
            }
        }

        return [
            'result' => $result,
            ...$projection,
            'availability' => $availability,
            'diagnostics' => $result->diagnostics,
            'warnings' => $result->commercial['warnings'] ?? [],
            'layouts' => $result->layouts,
            'is_complete' => $result->isComplete(),
        ];
    }

    /**
     * Strip financial details when projecting calculations to unauthorized views/roles.
     *
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    public function projectForRole(array $preview, bool $canSeeMoney): array
    {
        if ($canSeeMoney) {
            return $preview;
        }

        $sanitizedPlan = array_map(
            fn (array $step): array => collect($step)->except(['hourly_rate', 'total'])->all(),
            is_array($preview['machine_plan'] ?? null) ? $preview['machine_plan'] : [],
        );

        return [
            ...collect($preview)->except(['estimated_production_costs', 'subtotal', 'tax_amount', 'total', 'commercial', 'result', 'calculation_snapshot', 'warnings', 'fingerprint'])->all(),
            'layouts' => array_map(fn (array $layout): array => Arr::except($layout, ['score', 'alternatives']), $preview['layouts'] ?? []),
            'machine_plan' => $sanitizedPlan,
        ];
    }

    /**
     * Project a CostingResult into JobOrder-compatible fields.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function projectResult(CostingResult $result, array $context = []): array
    {
        $jobType = (string) ($context['job_type'] ?? 'packages');
        $services = is_array($context['services'] ?? null) ? $context['services'] : [];
        $availability = is_array($context['availability'] ?? null) ? $context['availability'] : null;
        $materialsSource = $availability ?? $result->materialConsumption;

        $paper = $this->projectPaper($materialsSource);
        $estimatedCosts = $this->productionCosting->estimateCostsFromLines($result->lines, $result->overheadAmount);
        $machinePlan = $this->projectMachinePlan($result);
        $size = $this->sizeLabel($jobType, $services);
        $deliverables = $this->suggestedDeliverables($jobType, $services);

        $isSheetfed = $result->formulaVersion === 'sheetfed-v2';
        $netSell = $isSheetfed
            ? (float) ($result->commercial['net_sell'] ?? 0)
            : (float) ($result->subtotal + $result->overheadAmount + $result->profitAmount - $result->discountAmount);

        $fingerprint = hash('sha256', json_encode([
            'quantity' => $context['quantity'] ?? null,
            'formula_version' => $result->formulaVersion,
            'job_type' => $jobType,
            'services' => $services,
            'settings' => $result->settingsSnapshot,
            'subtotal' => $result->subtotal,
            'overhead' => $result->overheadAmount,
            'net_sell' => $netSell,
            'tax' => $result->taxAmount,
            'total' => $result->total,
        ]) ?: '');

        return [
            'size' => $size,
            'paper' => $paper,
            'deliverables' => $deliverables,
            'estimated_production_costs' => $estimatedCosts,
            'machine_plan' => $machinePlan,
            'subtotal' => round($netSell, 2),
            'tax_amount' => round((float) $result->taxAmount, 2),
            'total' => round((float) $result->total, 2),
            'commercial' => $result->commercial,
            'calculation_snapshot' => [
                'formula_version' => $result->formulaVersion,
                'quantity' => $context['quantity'] ?? null,
                'fingerprint' => $fingerprint,
                'source_estimate_id' => $context['source_estimate_id'] ?? null,
                'diagnostics' => $result->diagnostics,
                'layouts' => $result->layouts,
                'operations' => $result->operations,
                'commercial' => $result->commercial,
                'material_consumption' => $materialsSource,
                'machine_usage' => $result->machineUsage,
                'settings_snapshot' => $result->settingsSnapshot,
                'calculated_at' => now()->toIso8601String(),
            ],
            'fingerprint' => $fingerprint,
        ];
    }

    /**
     * Project a finalized CostEstimate into JobOrder-compatible fields.
     *
     * @return array<string, mixed>
     */
    public function projectEstimate(CostEstimate $estimate): array
    {
        $estimate->loadMissing('lines');
        $snapshot = is_array($estimate->calculation_snapshot) ? $estimate->calculation_snapshot : [];
        $services = is_array($estimate->services) ? $estimate->services : [];
        $formulaVersion = (string) ($estimate->formula_version ?: 'v1');
        $isSheetfed = $formulaVersion === 'sheetfed-v2';

        $lines = $estimate->lines->toArray();
        $result = new CostingResult(
            subtotal: (float) $estimate->subtotal,
            overheadAmount: (float) $estimate->overhead_amount,
            profitAmount: (float) $estimate->profit_amount,
            discountAmount: (float) $estimate->discount_amount,
            vatRate: (float) $estimate->vat_rate,
            taxAmount: (float) $estimate->tax_amount,
            total: (float) $estimate->total,
            unitPrice: (float) $estimate->unit_price,
            marginPercent: (float) $estimate->margin_percent,
            lines: $lines,
            materialConsumption: is_array($snapshot['material_consumption'] ?? null)
                ? $snapshot['material_consumption']
                : $this->materialsFromLines($lines),
            machineUsage: is_array($snapshot['machine_usage'] ?? null) ? $snapshot['machine_usage'] : [],
            settingsSnapshot: is_array($estimate->settings_snapshot) ? $estimate->settings_snapshot : [],
            formulaVersion: $formulaVersion,
            diagnostics: is_array($snapshot['diagnostics'] ?? null) ? $snapshot['diagnostics'] : [],
            layouts: is_array($snapshot['layouts'] ?? null) ? $snapshot['layouts'] : [],
            operations: is_array($snapshot['operations'] ?? null) ? $snapshot['operations'] : [],
            commercial: is_array($snapshot['commercial'] ?? null) ? $snapshot['commercial'] : [
                'net_sell' => round((float) $estimate->subtotal + (float) $estimate->overhead_amount + (float) $estimate->profit_amount - (float) $estimate->discount_amount, 2),
                'production_cost' => round((float) $estimate->subtotal + (float) $estimate->overhead_amount, 2),
            ],
        );

        $availability = $this->overlayAvailability($result->materialConsumption);
        $projected = $this->projectResult($result, [
            'quantity' => $estimate->quantity,
            'job_type' => $estimate->job_type,
            'services' => $services,
            'source_estimate_id' => $estimate->id,
            'availability' => $availability,
        ]);

        // Ensure sheetfed-v2 uses commercial net_sell rather than raw cost subtotal.
        if ($isSheetfed && ! isset($snapshot['commercial']['net_sell'])) {
            $projected['subtotal'] = round(
                (float) $estimate->subtotal + (float) $estimate->overhead_amount + (float) $estimate->profit_amount - (float) $estimate->discount_amount,
                2
            );
        }

        if ($isSheetfed) {
            $projected['calculation_snapshot']['layout_verified'] = $snapshot['layout_verified'] ?? ($result->layouts !== [] && collect($result->layouts)->every(fn (array $layout): bool => ($layout['verified'] ?? true) === true));
        }
        $projected['availability'] = $availability;

        return $projected;
    }

    /**
     * Only replace rows generated by a previous calculation. A manual line for
     * the same stock might already include the estimate, so never sum by guess.
     *
     * @return list<array<string,mixed>>
     */
    public function reconcilePaper(array $existing, array $calculated, bool $replaceAmbiguous = false): array
    {
        $remaining = collect($calculated)->keyBy('inventory_item_id');
        $manual = [];
        foreach ($existing as $row) {
            $id = $row['inventory_item_id'] ?? null;
            if (! $id) {
                continue;
            }
            $reserve = (float) ($row['reserve_quantity'] ?? 0);
            if (($row['source'] ?? null) !== 'calculation') {
                if (! $remaining->has($id) || ($row['source'] ?? null) === 'manual') {
                    $manual[] = $row;

                    continue;
                }
                if (! $replaceAmbiguous) {
                    throw ValidationException::withMessages(['data.paper' => 'This stock has an older manual requirement. Review the materials and choose whether to use the calculated quantity.']);
                }
            }
            if ($remaining->has($id)) {
                $next = $remaining->get($id);
                $next['reserve_quantity'] += $reserve;
                $remaining->put($id, $next);
            } elseif ($reserve > 0) {
                $manual[] = [...$row, 'required_quantity' => 0, 'source' => 'manual'];
            }
        }

        return [...$remaining->values()->all(), ...$manual];
    }

    /**
     * Apply a finalized estimate to an editable draft job order transactionally.
     *
     * @param  array{replace_existing?: bool, allow_conflict?: bool}  $options
     */
    public function applyEstimateToDraft(JobOrder $job, CostEstimate $estimate, array $options = []): JobOrder
    {
        return DB::transaction(function () use ($job, $estimate, $options): JobOrder {
            $locked = JobOrder::query()->lockForUpdate()->findOrFail($job->id);
            Gate::authorize('editCostWorksheet', [$locked, 'link_cost_estimate']);
            abort_unless(PanelAccess::canViewJobCosts() && PanelAccess::canViewJobPrices(), 403);

            if (! in_array((string) $locked->status, ['draft', 'design'], true) || filled($locked->proforma_task_id)) {
                throw ValidationException::withMessages([
                    'cost_estimate_id' => 'Accepted or started jobs cannot be overwritten with an estimate.',
                ]);
            }

            $estimate = CostEstimate::query()->with('lines')->lockForUpdate()->findOrFail($estimate->id);
            if ($locked->pricingIsLocked() || ! in_array($estimate->status, ['finalized', 'converted'], true)) {
                throw ValidationException::withMessages([
                    'cost_estimate_id' => 'Finalize the estimate before applying it to a job order.',
                ]);
            }

            $conflicts = $this->estimateConflicts($locked, $estimate);
            if ($conflicts !== [] && (! ($options['allow_conflict'] ?? false)
                || $estimate->job_type !== $locked->job_type || $estimate->quantity !== $locked->quantity
                || ($estimate->partner_id && $estimate->partner_id !== $locked->partner_id))) {
                throw ValidationException::withMessages([
                    'cost_estimate_id' => implode(' ', $conflicts).' Choose a matching estimate or review the draft specification.',
                ]);
            }

            $projected = $this->projectEstimate($estimate);
            $replaceExisting = (bool) ($options['replace_existing'] ?? false);
            abort_if($replaceExisting && ! PanelAccess::canSetJobPrice(), 403);

            $mergedDeliverables = $this->mergeDeliverables(
                is_array($locked->deliverables) ? $locked->deliverables : [],
                $projected['deliverables'],
            );

            $attributes = [
                'cost_estimate_id' => $estimate->id,
                'source_estimate_id' => $estimate->id,
                'estimated_production_costs' => $projected['estimated_production_costs'],
                'machine_plan' => $projected['machine_plan'],
                'calculation_snapshot' => $projected['calculation_snapshot'],
                'cost_reviewed_at' => null,
                'cost_reviewed_by' => null,
            ];

            if ($estimate->formula_version === 'sheetfed-v2') {
                $attributes['size'] = $replaceExisting || blank($locked->size) ? ($projected['size'] ?: $locked->size) : $locked->size;
                $attributes['paper'] = $this->reconcilePaper($locked->paper ?? [], $projected['paper'], $replaceExisting);
                $attributes['deliverables'] = $mergedDeliverables;
                $services = $this->normalizer->sanitizeForSave($locked->job_type, $estimate->services);
                $services['product'] = [...($locked->services['product'] ?? []), ...$services['product']];
                $services['costing_version'] = 'sheetfed-v2';
                $attributes['services'] = $services;
                $agreed = $locked->services['commercial'] ?? [];
                if (! $locked->isInternal()) {
                    if (! $replaceExisting && (($agreed['pricing_mode'] ?? null) === 'agreed' || (float) $locked->subtotal > 0 && ! $locked->calculation_snapshot)) {
                        $attributes['services']['commercial'] = [...($services['commercial'] ?? []), 'pricing_mode' => 'agreed',
                            'agreed_unit_price' => $agreed['agreed_unit_price'] ?? null,
                            'agreed_net_total' => $agreed['agreed_net_total'] ?? (isset($agreed['agreed_unit_price']) ? null : (float) $locked->subtotal)];
                        $net = (float) $locked->subtotal;
                        $cost = (float) ($projected['commercial']['production_cost'] ?? 0);
                        $attributes['calculation_snapshot']['commercial'] = [...$projected['commercial'], ...$attributes['services']['commercial'],
                            'net_sell' => $net, 'sell_before_discount' => $net, 'net_profit' => round($net - $cost, 2),
                            'margin_percent' => $net > 0 ? EstimateArithmetic::marginPercent($cost, $net) : null,
                            'margin_pending' => false, 'negative_margin' => $net < $cost];
                    } else {
                        $attributes += Arr::only($projected, ['subtotal', 'tax_amount', 'total']);
                    }
                }
            } else {
                $attributes['estimated_production_costs'] = $this->productionCosting->estimateCosts($estimate);
            }

            $locked->forceFill($attributes)->save();

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * Detect differences between a job and a candidate finalized estimate.
     *
     * @return list<string>
     */
    public function estimateConflicts(JobOrder $job, CostEstimate $estimate): array
    {
        $conflicts = [];

        if ($estimate->job_type !== $job->job_type) {
            $conflicts[] = "Product family differs ({$estimate->job_type} vs {$job->job_type}).";
        }
        if ((int) $estimate->quantity !== (int) $job->quantity) {
            $conflicts[] = "Quantity differs ({$estimate->quantity} vs {$job->quantity}).";
        }
        if ($estimate->partner_id !== null && $job->partner_id !== null && (int) $estimate->partner_id !== (int) $job->partner_id) {
            $conflicts[] = 'Customer differs from the selected job.';
        }

        if ($estimate->formula_version === 'sheetfed-v2') {
            foreach (['product.dieline_id' => 'Die', 'components.0.material_id' => 'Stock', 'components.0.width_mm' => 'Blank width', 'components.0.height_mm' => 'Blank height'] as $key => $label) {
                $current = data_get($job->services, $key);
                if (filled($current) && $current != data_get($estimate->services, $key)) {
                    $conflicts[] = "$label differs from this job.";
                }
            }
        }

        return $conflicts;
    }

    /**
     * Build initial form defaults when starting a new Job Order from a completed DielineImposition.
     *
     * @return array<string, mixed>
     */
    public function defaultsFromImposition(DielineImposition $imposition): array
    {
        $bounds = $imposition->source_geometry['bounds'] ?? [];
        $widthMm = isset($bounds['width']) ? (float) $bounds['width'] : null;
        $heightMm = isset($bounds['height']) ? (float) $bounds['height'] : null;
        $dieline = $imposition->dieline;
        $size = null;

        if ($dieline && is_array($dieline->dimensions)) {
            $dims = $dieline->dimensions;
            if (isset($dims['l'], $dims['w'], $dims['h'])) {
                $size = "{$dims['l']} x {$dims['w']} x {$dims['h']} mm";
            }
        }

        $base = $this->recipe->apply([
            'job_type' => 'packages',
            'quantity' => 1000,
            'services' => [
                'spec_version' => JobSpecificationNormalizer::SPEC_VERSION,
                'product' => [
                    'artwork_source' => 'print_ready',
                    'dieline_source' => 'existing',
                    'dieline_id' => $dieline?->id,
                    'dieline_imposition_id' => $imposition->id,
                    'measured_blank_width_mm' => $widthMm,
                    'measured_blank_height_mm' => $heightMm,
                    'blank_dimensions_confirmed' => $imposition->status === 'completed',
                    'requires_gluing' => true,
                ],
            ],
        ], 'carton');

        $components = array_values($base['services']['components'] ?? []);
        if (isset($components[0])) {
            $components[0]['dieline_imposition_id'] = $imposition->id;
            $components[0]['width_mm'] = $widthMm;
            $components[0]['height_mm'] = $heightMm;
            $components[0]['print_sides'] = 'one';
            $components[0]['front'] = ['types' => ['cmyk'], 'process' => JobSpecificationNormalizer::PROCESS_INKS, 'mode' => 'cmyk'];
            $components[0]['blank_dimensions_confirmed'] = $imposition->status === 'completed';
            $base['services']['components'] = $components;
        }

        return [
            'job_type' => 'packages',
            'name' => $dieline?->name ?: $imposition->name,
            'size' => $size,
            'services' => $base['services'],
            'deliverables' => [
                ['label' => 'Carton artwork', 'type' => 'artwork'],
                ['label' => 'Carton dieline', 'type' => 'dieline'],
            ],
        ];
    }

    /**
     * Format finished or flat dimensions cleanly across v1 and sheetfed-v2 schemas.
     *
     * @param  array<string, mixed>  $services
     */
    public function sizeLabel(string $jobType, array $services): ?string
    {
        $product = is_array($services['product'] ?? null) ? $services['product'] : [];

        if (isset($product['dieline_id']) && filled($product['dieline_id'])) {
            $dieline = Dieline::query()->select(['id', 'dimensions'])->find((int) $product['dieline_id']);
            $dims = is_array($dieline?->dimensions) ? $dieline->dimensions : [];
            if (isset($dims['l'], $dims['w'], $dims['h'])) {
                return "{$dims['l']} x {$dims['w']} x {$dims['h']} mm";
            }
        }

        if (filled($product['length_mm'] ?? null) && filled($product['width_mm'] ?? null) && filled($product['height_mm'] ?? null)) {
            return "{$product['length_mm']} x {$product['width_mm']} x {$product['height_mm']} mm";
        }

        if (filled($product['width_mm'] ?? null) && filled($product['height_mm'] ?? null)) {
            return "{$product['width_mm']} x {$product['height_mm']} mm";
        }

        if ($jobType === 'packages' && ($services['costing_version'] ?? null) === 'sheetfed-v2') {
            return $product['finished_size'] ?? null;
        }

        if (filled($product['measured_blank_width_mm'] ?? null) && filled($product['measured_blank_height_mm'] ?? null)) {
            return "{$product['measured_blank_width_mm']} x {$product['measured_blank_height_mm']} mm";
        }

        $firstComponent = collect($services['components'] ?? [])->first(fn ($row): bool => is_array($row));
        if (is_array($firstComponent) && filled($firstComponent['width_mm'] ?? null) && filled($firstComponent['height_mm'] ?? null)) {
            return "{$firstComponent['width_mm']} x {$firstComponent['height_mm']} mm";
        }

        if ($jobType === 'labels' && isset($services['label']['width'], $services['label']['height'])) {
            return trim($services['label']['width'].' x '.$services['label']['height']) ?: null;
        }

        if ($jobType === 'packages' && isset($services['box']['length'], $services['box']['width'], $services['box']['height'])) {
            return trim($services['box']['length'].' x '.$services['box']['width'].' x '.$services['box']['height']) ?: null;
        }

        return null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $materials
     * @return list<array<string, mixed>>
     */
    public function projectPaper(array $materials): array
    {
        return collect($materials)
            ->filter(fn (mixed $row): bool => is_array($row) && filled($row['inventory_item_id'] ?? null))
            ->groupBy(fn (array $row): string => ($row['inventory_item_id'] ?? '').'|'.strtolower((string) ($row['unit'] ?? $row['base_unit'] ?? '')))
            ->map(function ($group): array {
                $first = $group->first();
                $required = round((float) $group->sum(fn (array $row): float => (float) ($row['quantity'] ?? $row['required_quantity'] ?? 0)), 6);
                $unit = $first['unit'] ?? $first['base_unit'] ?? null;
                $components = $group
                    ->flatMap(fn (array $row): array => is_array($row['components'] ?? null) ? $row['components'] : (filled($row['name'] ?? null) ? [$row['name']] : []))
                    ->unique()
                    ->values()
                    ->all();

                return array_filter([
                    'inventory_item_id' => (int) $first['inventory_item_id'],
                    'required_quantity' => $required,
                    'source' => 'calculation',
                    'reserve_quantity' => 0,
                    'unit' => $unit,
                    'base_unit' => $unit,
                    'components' => $components !== [] ? $components : null,
                ], fn (mixed $value): bool => $value !== null);
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $services
     * @return list<array{label: string, type: string}>
     */
    public function suggestedDeliverables(string $jobType, array $services): array
    {
        $deliverables = [];

        if ($jobType === 'books') {
            $deliverables[] = ['label' => 'Cover artwork', 'type' => 'artwork'];
            $deliverables[] = ['label' => 'Text file', 'type' => 'text_file'];

            return $deliverables;
        }

        $primary = collect($services['components'] ?? [])->first(fn ($row): bool => is_array($row)) ?? [];
        $printed = ($primary['print_sides'] ?? null) !== 'unprinted'
            && ((int) ($primary['front_colors'] ?? 1) + (int) ($primary['back_colors'] ?? 0)) > 0;

        if ($printed) {
            $deliverables[] = ['label' => 'Artwork', 'type' => 'artwork'];
        }

        if ($jobType === 'packages' || ($jobType === 'stickers' && filled($services['product']['dieline_source'] ?? null))) {
            $deliverables[] = ['label' => 'Dieline', 'type' => 'dieline'];
        }

        return $deliverables;
    }

    /**
     * @param  array<int, array<string, mixed>>  $operations
     * @return list<array<string, mixed>>
     */
    private function projectMachinePlan(CostingResult $result): array
    {
        $layoutsByRole = collect($result->layouts)->keyBy('role');

        return collect($result->operations)
            ->values()
            ->map(function (array $op, int $index) use ($layoutsByRole): array {
                $role = $op['component_role'] ?? 'stock';
                $layout = $layoutsByRole->get($role);
                $isPress = ($op['basis'] ?? null) === null && str_contains(strtolower((string) ($op['label'] ?? '')), 'press');

                return [
                    'operation_id' => $op['operation_id'] ?? ('op-'.($index + 1).'-'.Str::slug((string) ($op['label'] ?? 'step'))),
                    'label' => $op['label'] ?? 'Operation',
                    'component_role' => $role,
                    'sequence' => (int) ($op['sequence'] ?? (($index + 1) * 10)),
                    'machine_id' => isset($op['machine_id']) ? (int) $op['machine_id'] : null,
                    'machine_name' => $op['machine_name'] ?? null,
                    'basis' => $op['basis'] ?? 'sheets',
                    'workload' => (float) ($op['input_quantity'] ?? $op['impressions'] ?? 0),
                    'output_quantity' => (float) ($op['output_quantity'] ?? 0),
                    'plates' => $isPress ? (int) ($layout['plates'] ?? 0) : 0,
                    'passes' => $isPress ? (int) ($op['passes_per_form'] ?? $layout['passes'] ?? 0) : 0,
                    'setup_hours' => round((float) ($op['setup_hours'] ?? 0), 6),
                    'run_hours' => round((float) ($op['run_hours'] ?? 0), 6),
                    'hourly_rate' => isset($op['hourly_rate']) ? (float) $op['hourly_rate'] : null,
                    'total' => isset($op['total']) ? (float) $op['total'] : null,
                ];
            })
            ->sortBy('sequence')
            ->values()
            ->all();
    }

    /**
     * Overlay authorized warehouse availability onto material consumption.
     *
     * @param  array<int, array<string, mixed>>  $materials
     * @return list<array<string, mixed>>
     */
    private function overlayAvailability(array $materials, ?int $warehouseId = null): array
    {
        $itemIds = collect($materials)->pluck('inventory_item_id')->filter()->unique()->values()->all();
        if ($itemIds === []) {
            return $materials;
        }

        $query = InventoryBalance::query()->whereIn('inventory_item_id', $itemIds);
        if ($warehouseId !== null) {
            $query->where('warehouse_id', $warehouseId);
        } else {
            $query->whereIn('warehouse_id', WarehouseAccess::warehouses()->select('warehouses.id'));
        }
        $balances = $query
            ->selectRaw('inventory_item_id, SUM(quantity_on_hand) as available')
            ->groupBy('inventory_item_id')
            ->pluck('available', 'inventory_item_id');

        return array_map(function (array $row) use ($balances): array {
            $itemId = $row['inventory_item_id'] ?? null;
            $required = (float) ($row['quantity'] ?? 0);
            $available = $itemId ? (float) ($balances[$itemId] ?? 0) : 0.0;

            return [
                ...$row,
                'available' => $available,
                'shortage' => (float) max(0, $required - $available),
            ];
        }, $materials);
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private function materialsFromLines(array $lines): array
    {
        return collect($lines)
            ->filter(fn (mixed $line): bool => is_array($line) && ($line['category'] ?? '') === 'Material' && filled($line['inventory_item_id'] ?? null))
            ->groupBy(fn (array $line): string => $line['inventory_item_id'].'|'.($line['unit'] ?? ''))
            ->map(function ($group): array {
                $first = $group->first();

                return [
                    'inventory_item_id' => (int) $first['inventory_item_id'],
                    'name' => $first['label'] ?? 'Material',
                    'quantity' => round((float) $group->sum('quantity'), 6),
                    'unit' => $first['unit'] ?? null,
                    'components' => $group->pluck('label')->unique()->values()->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $existing
     * @param  array<int, array<string, mixed>>  $suggested
     * @return list<array<string, mixed>>
     */
    public function mergeDeliverables(array $existing, array $suggested): array
    {
        $seen = collect($existing)
            ->map(fn (mixed $row): string => is_array($row) ? strtolower(($row['type'] ?? '').'|'.trim((string) ($row['label'] ?? ''))) : '')
            ->filter()
            ->flip();

        $merged = array_values(array_filter($existing, 'is_array'));
        foreach ($suggested as $row) {
            $key = strtolower(($row['type'] ?? '').'|'.trim((string) ($row['label'] ?? '')));
            if (! $seen->has($key) && ! collect($existing)->contains('type', $row['type'])) {
                $merged[] = $row;
                $seen[$key] = true;
            }
        }

        return $merged;
    }
}
