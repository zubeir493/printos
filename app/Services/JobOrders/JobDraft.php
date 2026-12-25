<?php

namespace App\Services\JobOrders;

use App\Filament\Support\PanelAccess;
use App\Models\JobOrder;
use App\Models\Setting;
use App\Services\Costing\EstimateArithmetic;
use App\Services\Costing\EstimatorRecipe;
use App\Services\Costing\EstimatorRequestContext;
use App\Services\Costing\SheetfedCostCalculator;
use App\Support\Permissions;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class JobDraft
{
    public function __construct(
        private JobSpecificationNormalizer $normalizer,
        private JobOrderCalculationService $calculation,
        private EstimatorRecipe $recipe,
        private EstimatorRequestContext $sources,
    ) {}

    public function prepareCarton(array $data): array
    {
        $data['services'] = $this->calculation->normalizeForCalculator($data)['services'];
        $data = $this->recipe->apply($data, 'carton');
        $services = $data['services'];
        foreach (['components', 'finishing', 'consumables'] as $key) {
            $services[$key] = array_values($services[$key] ?? []);
        }
        $component = [...EstimatorRecipe::template('packages')['components'][0], ...$services['components'][0]];
        $services['components'][0] = $this->recipe->prepareComponent($component, $services['product'], 'packages');
        $data['services'] = $services;

        return $data;
    }

    public function priced(array $data): array
    {
        $commercial = $data['services']['commercial'] ?? [];
        if (($data['production_mode'] ?? null) === 'make_to_stock') {
            $commercial = Arr::only($commercial, ['overhead_fixed', 'overhead_percent']);
        } elseif (PanelAccess::canSetJobPrice() && array_key_exists('unit_price', $data)) {
            if (filled($data['unit_price'])) {
                if (! isset($commercial['agreed_net_total']) || abs($commercial['agreed_net_total'] - (float) $data['unit_price'] * $data['quantity']) > 0.005) {
                    unset($commercial['agreed_net_total']);
                    $commercial['agreed_unit_price'] = (float) $data['unit_price'];
                }
                $commercial['pricing_mode'] = 'agreed';
            } elseif (($commercial['pricing_mode'] ?? null) === 'agreed') {
                unset($commercial['agreed_net_total'], $commercial['agreed_unit_price']);
                $commercial['pricing_mode'] = 'margin';
            }
        }
        $data['services']['commercial'] = $commercial;

        return $data;
    }

    public function attributes(array $data, ?JobOrder $job, array $reviewed): array
    {
        $canPrice = PanelAccess::canSetJobPrice();
        $replace = Arr::pull($data, 'replace_ambiguous', false);
        $unit = Arr::pull($data, 'unit_price');
        unset($data['subtotal'], $data['tax_amount'], $data['total'], $data['source_estimate_id']);
        if (! $canPrice) {
            unset($data['due_date']);
        }
        if (! PanelAccess::canViewJobCosts() || ! PanelAccess::canViewJobPrices() || ! Permissions::allows('job-orders', 'link_cost_estimate')) {
            unset($data['cost_estimate_id']);
        }
        if ($job?->proforma_task_id) {
            return Arr::only($data, ['submission_date', 'production_due_date', 'proof_due_date', 'remarks', 'instructions', ...(blank($job->size) ? ['size'] : [])]);
        }
        $type = $data['job_type'] ?? $job?->job_type;
        $mode = $data['production_mode'] ?? $job?->production_mode;
        $quantity = (int) ($data['quantity'] ?? $job?->quantity);
        $current = $job && $job->job_type === $type ? ($job->services ?? []) : [];
        $base = $reviewed ?: $current;
        $identityChanged = $job && ($job->job_type !== $type || $job->production_mode !== $mode || $job->partner_id != ($data['partner_id'] ?? null));
        if ($identityChanged && ! $reviewed) {
            $base['commercial'] = Arr::except($base['commercial'] ?? [], ['pricing_mode', 'agreed_unit_price', 'agreed_net_total']);
            $current['commercial'] = $base['commercial'];
        }
        $input = $data['services'] ?? [];
        $input['commercial'] = $base['commercial'] ?? [];
        $errors = $this->normalizer->validate($type, $input);
        if ($errors) {
            throw ValidationException::withMessages(collect($errors)->mapWithKeys(fn (string $message, string $field): array => ["data.$field" => $message])->all());
        }
        $carton = $type === 'packages' && (! $job || ($base['costing_version'] ?? null) === 'sheetfed-v2' || filled(data_get($input, 'components.0.material_id')));
        $automatic = $carton || in_array($type, ['books', 'labels', 'stickers'], true) && ($base['costing_version'] ?? null) === 'sheetfed-v2' && ! empty($base['components']);
        if ($automatic) {
            $input = $this->mergeCalculationInputs($input, $base);
            if ($type === 'books' && (($input['page_no'] ?? null) != ($base['page_no'] ?? data_get($base, 'product.page_count')) || ($input['binding_type'] ?? null) != ($base['binding_type'] ?? data_get($base, 'product.binding')))) {
                foreach ($input['components'] as &$component) {
                    $component['layout_confirmed'] = false;
                    unset($component['confirmed_geometry'], $component['layout_key']);
                }
                unset($component);
                $input['product']['consumables_confirmed'] = false;
            }
            if (! $carton && ! $reviewed && filled($data['size'] ?? null) && ($job?->size ?? ($base['product']['finished_size'] ?? $data['size'])) !== $data['size']) {
                foreach ($input['components'] as &$component) {
                    $component['layout_confirmed'] = false;
                    unset($component['confirmed_geometry'], $component['layout_key']);
                }
                unset($component);
                $input['product']['consumables_confirmed'] = false;
            }
        }
        $services = $this->normalizer->sanitizeForSave($type, $input, $current);
        $estimate = $data['cost_estimate_id'] ?? null;
        if (! array_key_exists('cost_estimate_id', $data) && $job?->cost_estimate_id) {
            $estimate = $job->cost_estimate_id;
        }
        if ($job?->cost_estimate_id && ($quantity !== $job->quantity || $job->job_type !== $type || $job->partner_id != ($data['partner_id'] ?? $job->partner_id) || $mode !== $job->production_mode || $reviewed)) {
            $estimate = null;
            $data['cost_estimate_id'] = null;
            $data['source_estimate_id'] = $job->cost_estimate_id;
            $data['estimated_production_costs'] = null;
        }
        $locked = $job?->pricingIsLocked();
        if (! $canPrice || $locked) {
            unset($data['due_date']);
            if (! $reviewed && $job?->cost_estimate_id && ! array_key_exists('cost_estimate_id', $data)) {
                $estimate = $job->cost_estimate_id;
            }
        }
        $data['services'] = $services;
        if (! $canPrice && $job && ($quantity !== $job->quantity || $identityChanged) && ! $job->isInternal() && (float) $job->subtotal > 0) {
            throw ValidationException::withMessages(['data.quantity' => 'Ask a colleague with pricing access to change the quantity of a priced job.']);
        }
        if ($estimate) {
            if ((int) $estimate !== (int) $job?->cost_estimate_id && ! app(JobProductionCosting::class)->eligibleEstimates($type, $quantity, $data['partner_id'] ?? $job?->partner_id)->whereKey($estimate)->exists()) {
                throw ValidationException::withMessages(['data.cost_estimate_id' => 'Select a finalized estimate matching the product, quantity and customer.']);
            }
            if ($canPrice && ! $locked && filled($unit) && $mode === 'make_to_order') {
                $commercial = $this->priced(['services' => $services, 'unit_price' => $unit, 'quantity' => $quantity, 'production_mode' => $mode])['services']['commercial'];
                $data['services']['commercial'] = $commercial;
                $data['subtotal'] = round((float) ($commercial['agreed_net_total'] ?? ($quantity * (float) $unit)), 2);
                if ($job && (int) $estimate === $job->cost_estimate_id) {
                    $data['services'] = [...$job->services, 'commercial' => $commercial];
                    $snapshot = $job->calculation_snapshot;
                    if ($snapshot) {
                        $net = $data['subtotal'];
                        $cost = (float) ($snapshot['commercial']['production_cost'] ?? array_sum($job->estimated_production_costs ?? []));
                        $snapshot['commercial'] = [...($snapshot['commercial'] ?? []), ...$commercial,
                            'net_sell' => $net, 'price_pending' => false, 'net_profit' => round($net - $cost, 2),
                            'margin_percent' => $net > 0 ? EstimateArithmetic::marginPercent($cost, $net) : null,
                            'margin_pending' => $job->estimated_production_costs === null, 'negative_margin' => $net < $cost];
                        $data['calculation_snapshot'] = $snapshot;
                    }
                }
            } elseif ($job && (int) $estimate === $job->cost_estimate_id) {
                unset($data['services']);
            }

            return $data;
        }
        $basis = ['job_type' => $type, 'quantity' => $quantity, 'production_mode' => $mode, 'services' => $services];
        if ($canPrice && ! $locked && filled($unit)) {
            $basis['unit_price'] = $unit;
        }
        $basis = $this->priced($basis);
        if (! $automatic) {
            $data['services'] = $basis['services'];
            if ($canPrice && ! $locked && $mode === 'make_to_order') {
                $commercial = $basis['services']['commercial'];
                $data['subtotal'] = isset($commercial['agreed_net_total']) ? (float) $commercial['agreed_net_total'] : (isset($commercial['agreed_unit_price']) ? round($quantity * (float) $commercial['agreed_unit_price'], 2) : (float) ($identityChanged ? 0 : ($job?->subtotal ?? 0)));
                $settings = Setting::getSettings();
                $data['tax_amount'] = $settings->vat_enabled ? round($data['subtotal'] * $settings->vat_rate / 100, 2) : 0;
                $data['total'] = $data['subtotal'] + $data['tax_amount'];
            }
            if ($job && $type !== $job->job_type) {
                $data['machine_plan'] = $data['calculation_snapshot'] = $data['estimated_production_costs'] = null;
                $data['paper'] = $this->calculation->reconcilePaper($data['paper'] ?? [], []);
            }

            return $data;
        }
        $this->sources->refresh();
        $basis = $carton ? $this->prepareCarton($basis) : $this->calculation->normalizeForCalculator($basis) + ['production_mode' => $mode];
        $data['services'] = $basis['services'];
        $basis['source_estimate_id'] = $data['source_estimate_id'] ?? $job?->source_estimate_id;
        $preview = $this->calculation->preview($basis, $job?->production_warehouse_id);
        $data['paper'] = $this->calculation->reconcilePaper($data['paper'] ?? [], $preview['paper'], $replace);
        $data['deliverables'] = $this->calculation->mergeDeliverables($data['deliverables'] ?? [], $preview['deliverables']);
        $finished = $data['services']['product'];
        $data['size'] = $carton && (filled($finished['dieline_id'] ?? null) || isset($finished['width_mm'], $finished['height_mm']))
            ? $preview['size'] : (($data['size'] ?? null) ?: ($base['product']['finished_size'] ?? $preview['size']));
        foreach ($preview['layouts'] as $index => $layout) {
            if ($preview['calculation_snapshot']['layout_verified']) {
                if (isset($data['services']['components'][$index])) {
                    $data['services']['components'][$index]['layout_key'] = $layout['key'];
                    $data['services']['components'][$index]['confirmed_geometry'] = SheetfedCostCalculator::layoutGeometry($layout);
                }
            }
        }
        $data['machine_plan'] = $preview['machine_plan'];
        $data['calculation_snapshot'] = $preview['calculation_snapshot'];
        $data['estimated_production_costs'] = $preview['is_complete'] ? $preview['estimated_production_costs'] : null;
        if ($mode === 'make_to_order' && ! $locked && ($canPrice || ! $job)) {
            $previousAgreement = ($job?->services['commercial']['pricing_mode'] ?? null) === 'agreed';
            if (! $previousAgreement || abs((float) $job->subtotal - (float) $preview['subtotal']) > 0.005 || $quantity !== $job->quantity) {
                $data += Arr::only($preview, ['subtotal', 'tax_amount', 'total']);
            }
        }

        return $data;
    }

    public function mergeCalculationInputs(array $input, array $base): array
    {
        $input = [...$base, ...$input,
            'product' => [...($base['product'] ?? []), ...($input['product'] ?? [])],
            'components' => [[...($base['components'][0] ?? []), ...($input['components'][0] ?? [])], ...array_slice($base['components'] ?? [], 1)],
            'commercial' => $base['commercial'] ?? [],
        ];
        $previous = $base['components'][0] ?? [];
        $next = &$input['components'][0];
        $geometryChanged = false;
        foreach (['material_id', 'machine_id', 'bleed_mm', 'gap_mm', 'grain_axis', 'dieline_imposition_id'] as $key) {
            $geometryChanged = $geometryChanged || ($previous[$key] ?? null) != ($next[$key] ?? null);
        }
        foreach (['length_mm', 'width_mm', 'height_mm', 'measured_blank_width_mm', 'measured_blank_height_mm', 'dieline_source', 'dieline_id', 'finish'] as $key) {
            $geometryChanged = $geometryChanged || ($base['product'][$key] ?? null) != ($input['product'][$key] ?? null);
        }
        if ($geometryChanged) {
            $next['layout_confirmed'] = false;
            unset($next['layout_key'], $next['confirmed_geometry']);
            if (($base['product']['dieline_id'] ?? null) != ($input['product']['dieline_id'] ?? null)) {
                unset($next['dieline_imposition_id'], $input['product']['dieline_imposition_id']);
            }
        }
        $previousInks = $this->normalizer->describeComponentInks($previous);
        if ($geometryChanged || $this->normalizer->describeComponentInks($next) != $previousInks
            || ! empty($input['product']['revised_artwork']) && empty($base['product']['revised_artwork'])
            || ($base['product']['artwork_revision'] ?? null) != ($input['product']['artwork_revision'] ?? null)) {
            $input['product']['consumables_confirmed'] = false;
        }
        unset($next);

        return $input;
    }

    public function publicServices(array $services): array
    {
        if (! PanelAccess::canViewJobProfitability()) {
            if (PanelAccess::canViewJobCosts()) {
                $services['commercial'] = Arr::only($services['commercial'] ?? [], ['overhead_fixed', 'overhead_percent']);
            } else {
                unset($services['commercial']);
            }
        }
        if (PanelAccess::canViewJobCosts()) {
            return $services;
        }
        foreach (['components', 'consumables', 'finishing'] as $key) {
            foreach ($services[$key] ?? [] as $index => $row) {
                $services[$key][$index] = Arr::where($row, fn (mixed $value, string $name): bool => ! preg_match('/cost|rate|price|override|reason/', $name));
            }
        }

        return $services;
    }
}
