<?php

namespace App\Filament\Resources\JobOrders\Pages;

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Filament\Resources\CostEstimates\Pages\Concerns\HasEstimatorWorkspace;
use App\Filament\Resources\CostEstimates\Schemas\EstimatorWorkspace;
use App\Filament\Support\PanelAccess;
use App\Services\Costing\EstimatorRecipe;
use App\Services\JobOrders\JobDraft;
use App\Services\JobOrders\JobOrderCalculationService;
use App\Services\JobOrders\JobProductionCosting;
use App\Services\JobOrders\JobSpecificationNormalizer;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Livewire\Attributes\Locked;

trait ReviewsJobEstimate
{
    use HasEstimatorWorkspace {
        updatedData as private updateWorkspace;
    }

    #[Locked]
    public ?array $jobBrief = null;

    #[Locked]
    public array $reviewedServices = [];

    #[Locked]
    public ?int $selectedRevision = null;

    public function form(Schema $schema): Schema
    {
        if ($this->jobBrief !== null) {
            return $schema->components(EstimatorWorkspace::components())->columns(7);
        }

        return parent::form($schema);
    }

    protected function beforeValidate(): void
    {
        if ($this->jobBrief !== null) {
            $this->useEstimateInputs();
            $this->halt();
        }
    }

    public function estimatorCanEdit(): bool
    {
        return $this->jobBrief !== null && $this->mayReview();
    }

    public function updatedData(mixed $value, string $key): void
    {
        if ($this->jobBrief !== null) {
            $this->updateWorkspace($value, $key);

            return;
        }
        if ($key === 'cost_estimate_id' && filled($value) && PanelAccess::canSeeMoneyValues() && Permissions::allows('job-orders', 'link_cost_estimate')) {
            $estimate = app(JobProductionCosting::class)
                ->eligibleEstimates($this->data['job_type'], (int) $this->data['quantity'], $this->data['partner_id'] ?? null)
                ->find((int) $value);
            $this->selectedRevision = $estimate?->id;
            if ($estimate?->formula_version === 'sheetfed-v2' && $estimate->job_type === 'packages'
                && ! $this->record && ! $this->reviewedServices
                && blank(data_get($this->data, 'services.components.0.material_id'))
                && blank(data_get($this->data, 'services.product.dieline_id'))) {
                $this->reviewedServices = $estimate->services;
                $services = app(JobSpecificationNormalizer::class)->forForm('packages', $estimate->services);
                $services['product'] = [...($services['product'] ?? []), ...array_filter(
                    Arr::only($this->data['services']['product'] ?? [], ['length_mm', 'width_mm', 'height_mm', 'finish', 'artwork_revision', 'design_brief']),
                    fn (mixed $item): bool => filled($item),
                )];
                $this->data['services'] = $services;
            }
        }
        if (($key === 'unit_price' && $this->record?->cost_estimate_id) || in_array($key, ['quantity', 'job_type', 'partner_id', 'production_mode'], true) || str_starts_with($key, 'services.')) {
            if (filled($this->data['cost_estimate_id'] ?? null)) {
                $this->data['source_estimate_id'] = $this->data['cost_estimate_id'];
                $this->data['cost_estimate_id'] = null;
            }
        }
        if (in_array($key, ['partner_id', 'production_mode', 'job_type'], true)) {
            $this->selectedRevision = null;
        }
        if ($key === 'job_type') {
            $this->reviewedServices = [];
        }
        if (str_starts_with($key, 'services.components.0.front.') || str_starts_with($key, 'services.components.0.back.')
            || in_array($key, ['services.components.0.print_sides', 'services.components.0.back_same_as_front', 'services.components.0.printing_method', 'services.product.artwork_revision'], true)) {
            $this->data['services']['product']['consumables_confirmed'] = false;
        }
    }

    public function mayReview(): bool
    {
        return PanelAccess::canSeeMoneyValues() && CostEstimateResource::canCreate()
            && ! $this->record?->pricingIsLocked()
            && ($this->data['job_type'] ?? '') === 'packages';
    }

    public function reviewEstimate(): void
    {
        abort_unless($this->jobBrief === null && $this->mayReview(), 403);
        $this->jobBrief = $this->data;
        if ($this->selectedRevision && filled($this->data['cost_estimate_id'] ?? null)) {
            $estimate = app(JobProductionCosting::class)
                ->eligibleEstimates('packages', (int) $this->data['quantity'], $this->data['partner_id'] ?? null)
                ->find($this->selectedRevision);
            if ($estimate?->formula_version === 'sheetfed-v2') {
                $this->data['services'] = $estimate->services;
            }
        }
        $draft = app(JobDraft::class);
        $input = $draft->prepareCarton($draft->priced([...$this->data, 'description' => $this->data['name'] ?? null]));
        $this->cacheSchema('form')->fill($input);
        $this->clearEstimatorPreview();
    }

    public function cancelEstimate(): void
    {
        abort_if($this->jobBrief === null, 403);
        $this->data = $this->jobBrief;
        $this->jobBrief = null;
        $this->cacheSchema('form');
        $this->resetValidation();
    }

    public function useEstimateInputs(): void
    {
        abort_unless($this->jobBrief !== null && $this->mayReview(), 403);
        $input = $this->form->getState();
        $services = $input['services'];
        $original = $this->jobBrief['services'] ?? [];
        $services['product'] = [...($original['product'] ?? []), ...($services['product'] ?? [])];
        $services['components'] = collect($services['components'] ?? [])
            ->sortBy(fn (array $row): int => ($row['role'] ?? null) === 'stock' ? 0 : 1)
            ->values()->all();
        if (($services['components'][0]['role'] ?? null) !== 'stock') {
            array_unshift($services['components'], EstimatorRecipe::template('packages')['components'][0]);
        }
        $component = &$services['components'][0];
        foreach (['width', 'height'] as $axis) {
            $services['product']['measured_blank_'.$axis.'_mm'] = $component[$axis.'_mm'] ?? null;
        }
        $services['product']['blank_dimensions_confirmed'] = $component['blank_dimensions_confirmed'] ?? false;
        $services['product']['dieline_imposition_id'] = $component['dieline_imposition_id'] ?? null;
        $old = $original['components'][0] ?? [];
        $inks = app(JobSpecificationNormalizer::class)->describeComponentInks($old);
        if ($inks['front_colors'] === (int) ($component['front_colors'] ?? 0) && $inks['back_colors'] === (int) ($component['back_colors'] ?? 0)) {
            $component += Arr::only($old, ['front', 'back', 'print_sides', 'back_same_as_front', 'printing_method']);
        }
        unset($component);
        if (filled($this->jobBrief['unit_price'] ?? null)) {
            $services['commercial']['pricing_mode'] = 'agreed';
            $services['commercial']['agreed_unit_price'] = (float) $this->jobBrief['unit_price'];
        }
        $this->reviewedServices = $services;
        $this->cancelEstimate();
        $this->data['quantity'] = $input['quantity'];
        $this->data['name'] = $input['description'];
        $this->data['partner_id'] = $input['partner_id'] ?? null;
        $this->data['services'] = app(JobSpecificationNormalizer::class)->forForm('packages', $services);
        $this->data['unit_price'] = $services['commercial']['agreed_unit_price'] ?? null;
        $this->data['cost_estimate_id'] = null;
        $this->data['size'] = app(JobOrderCalculationService::class)->sizeLabel('packages', $services) ?: ($this->data['size'] ?? null);
    }

    protected function getFormActions(): array
    {
        $normal = parent::getFormActions();
        foreach ($normal as $action) {
            $action->visible(fn (): bool => $this->jobBrief === null);
        }

        return [
            ...$normal,
            Action::make('reviewEstimate')->label('Review estimate')->color('gray')
                ->visible(fn (): bool => ! ($this instanceof CreateJobOrder) && $this->jobBrief === null && $this->mayReview())->action('reviewEstimate'),
            Action::make('useEstimateInputs')->label('Return to job with changes')
                ->visible(fn (): bool => $this->jobBrief !== null)->action('useEstimateInputs'),
            Action::make('cancelEstimate')->label('Cancel estimate changes')->color('gray')
                ->visible(fn (): bool => $this->jobBrief !== null)->action('cancelEstimate'),
        ];
    }
}
