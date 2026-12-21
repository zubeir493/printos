<?php

namespace App\Services\JobOrders;

use App\Filament\Support\PanelAccess;
use App\Models\JobOrder;
use App\Models\Setting;
use App\Services\Costing\EstimatorRecipe;
use App\Services\Costing\EstimatorRequestContext;
use App\Services\Costing\SheetfedCostCalculator;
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
        } elseif (PanelAccess::canSeeMoneyValues() && array_key_exists('unit_price', $data)) {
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
        $canPrice = PanelAccess::canSeeMoneyValues();
        $replace = Arr::pull($data, 'replace_ambiguous', false);
        $unit = Arr::pull($data, 'unit_price');
        unset($data['subtotal'], $data['tax_amount'], $data['total'], $data['source_estimate_id']);
        if (! $canPrice) {
            unset($data['due_date'], $data['cost_estimate_id']);
        }
        if ($job?->proforma_task_id) {
            return Arr::only($data, ['submission_date', 'production_due_date', 'proof_due_date', 'due_date', 'remarks', 'instructions', ...(blank($job->size) ? ['size'] : [])]);
        }
        $type = $data['job_type'] ?? $job?->job_type;
        $mode = $data['production_mode'] ?? $job?->production_mode;
        $quantity = (int) ($data['quantity'] ?? $job?->quantity);
        $current = $job && $job->job_type === $type ? ($job->services ?? []) : [];
        $base = $reviewed ?: $current;
        $input = $data['services'] ?? [];
        $errors = $this->normalizer->validate($type, $input);
        if ($errors) {
            throw ValidationException::withMessages(collect($errors)->mapWithKeys(fn (string $message, string $field): array => ["data.$field" => $message])->all());
        }
        $carton = $type === 'packages' && (! $job || ($base['costing_version'] ?? null) === 'sheetfed-v2' || filled(data_get($input, 'components.0.material_id')));
        if ($carton) {
            $input = $this->mergeCarton($input, $base);
        }
        $services = $this->normalizer->sanitizeForSave($type, $input, $current);
        $estimate = $data['cost_estimate_id'] ?? null;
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
        if (! $canPrice && $job && $quantity !== $job->quantity && ! $job->isInternal() && (float) $job->subtotal > 0) {
            throw ValidationException::withMessages(['data.quantity' => 'Ask a colleague with pricing access to change the quantity of a priced job.']);
        }
        if ($estimate) {
            if ($canPrice && ! $locked && filled($unit) && $mode === 'make_to_order' && (int) $estimate !== (int) $job?->cost_estimate_id) {
                $data['services']['commercial'] = ['pricing_mode' => 'agreed', 'agreed_unit_price' => (float) $unit];
                $data['subtotal'] = round($quantity * (float) $unit, 2);
            }
            if ($job && (int) $estimate === $job->cost_estimate_id) {
                unset($data['services']);
            }

            return $data;
        }
        $basis = ['job_type' => $type, 'quantity' => $quantity, 'production_mode' => $mode, 'services' => $services];
        if ($canPrice && ! $locked) {
            $basis['unit_price'] = $unit;
        }
        $basis = $this->priced($basis);
        if (! $carton) {
            if ($canPrice && ! $locked && $mode === 'make_to_order') {
                $data['subtotal'] = round($quantity * (float) $unit, 2);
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
        $basis = $this->prepareCarton($basis);
        $data['services'] = $basis['services'];
        $basis['source_estimate_id'] = $data['source_estimate_id'] ?? $job?->source_estimate_id;
        $preview = $this->calculation->preview($basis, $job?->production_warehouse_id);
        $data['paper'] = $this->calculation->reconcilePaper($data['paper'] ?? [], $preview['paper'], $replace);
        $data['deliverables'] = $this->calculation->mergeDeliverables($data['deliverables'] ?? [], $preview['deliverables']);
        $finished = $data['services']['product'];
        $data['size'] = filled($finished['dieline_id'] ?? null) || isset($finished['width_mm'], $finished['height_mm'])
            ? $preview['size'] : (($data['size'] ?? null) ?: ($base['product']['finished_size'] ?? null));
        foreach ($preview['layouts'] as $index => $layout) {
            if ($preview['calculation_snapshot']['layout_verified']) {
                $data['services']['components'][$index]['layout_key'] = $layout['key'];
                $data['services']['components'][$index]['confirmed_geometry'] = SheetfedCostCalculator::layoutGeometry($layout);
            }
        }
        $data['machine_plan'] = $preview['machine_plan'];
        $data['calculation_snapshot'] = $preview['calculation_snapshot'];
        $data['estimated_production_costs'] = $preview['is_complete'] ? $preview['estimated_production_costs'] : null;
        if ($mode === 'make_to_order' && ! $locked && $canPrice) {
            $data += Arr::only($preview, ['subtotal', 'tax_amount', 'total']);
        }

        return $data;
    }

    private function mergeCarton(array $input, array $base): array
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
        if (PanelAccess::canSeeMoneyValues()) {
            return $services;
        }
        unset($services['commercial']);
        foreach (['components', 'consumables', 'finishing'] as $key) {
            foreach ($services[$key] ?? [] as $index => $row) {
                $services[$key][$index] = Arr::where($row, fn (mixed $value, string $name): bool => ! preg_match('/cost|rate|price|override|reason/', $name));
            }
        }

        return $services;
    }
}
