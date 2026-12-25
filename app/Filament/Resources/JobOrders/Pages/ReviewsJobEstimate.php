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
use App\Support\Money;
use App\Support\Permissions;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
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
        if ($key === 'cost_estimate_id' && filled($value) && PanelAccess::canViewJobCosts() && PanelAccess::canViewJobPrices() && Permissions::allows('job-orders', 'link_cost_estimate')) {
            $estimate = app(JobProductionCosting::class)
                ->eligibleEstimates($this->data['job_type'], (int) $this->data['quantity'], $this->data['partner_id'] ?? null)
                ->find((int) $value);
            $this->selectedRevision = $estimate?->id;
            if ($estimate?->formula_version === 'sheetfed-v2'
                && ! $this->record && ! $this->reviewedServices
                && blank(data_get($this->data, 'services.components.0.material_id'))
                && blank(data_get($this->data, 'services.product.dieline_id'))) {
                $this->reviewedServices = $estimate->services;
                $services = app(JobSpecificationNormalizer::class)->forForm($estimate->job_type, $estimate->services);
                $services['product'] = [...($services['product'] ?? []), ...array_filter(
                    Arr::only($this->data['services']['product'] ?? [], ['length_mm', 'width_mm', 'height_mm', 'finish', 'artwork_revision', 'design_brief']),
                    fn (mixed $item): bool => filled($item),
                )];
                $this->data['services'] = $services;
            }
        }
        if (in_array($key, ['quantity', 'job_type', 'partner_id', 'production_mode', 'size'], true) || str_starts_with($key, 'services.')) {
            if (filled($this->data['cost_estimate_id'] ?? null)) {
                $this->data['source_estimate_id'] = $this->data['cost_estimate_id'];
                $this->data['cost_estimate_id'] = null;
            }
        }
        if (in_array($key, ['partner_id', 'production_mode', 'job_type'], true)) {
            $this->selectedRevision = null;
            $this->data['unit_price'] = null;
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
        return PanelAccess::canViewJobCosts() && CostEstimateResource::canCreate()
            && (($this->jobBrief['production_mode'] ?? $this->data['production_mode'] ?? null) === 'make_to_stock' || (PanelAccess::canViewJobProfitability() && PanelAccess::canSetJobPrice()))
            && ! $this->record?->pricingIsLocked()
            && in_array($this->data['job_type'] ?? '', ['packages', 'books', 'labels', 'stickers'], true);
    }

    public function reviewEstimate(): void
    {
        abort_unless($this->jobBrief === null && $this->mayReview(), 403);
        $this->jobBrief = $this->data;
        if ($this->selectedRevision && filled($this->data['cost_estimate_id'] ?? null)) {
            $estimate = app(JobProductionCosting::class)
                ->eligibleEstimates($this->data['job_type'], (int) $this->data['quantity'], $this->data['partner_id'] ?? null)
                ->find($this->selectedRevision);
            if ($estimate?->formula_version === 'sheetfed-v2') {
                $this->data['services'] = $estimate->services;
            }
        }
        $draft = app(JobDraft::class);
        $data = [...$this->data, 'description' => $this->data['name'] ?? null];
        $family = $data['job_type'];
        if ($family === 'books') {
            $data['services']['product'] = [...($data['services']['product'] ?? []),
                ...array_filter(['binding' => $data['services']['binding_type'] ?? null, 'page_count' => $data['services']['page_no'] ?? null], fn ($value): bool => filled($value))];
        }
        if ($family === 'packages') {
            $input = $draft->prepareCarton($draft->priced($data));
        } else {
            $recipe = app(EstimatorRecipe::class);
            $input = $recipe->apply($draft->priced($data), $recipe->productKey($data));
        }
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
        $family = $input['job_type'];
        abort_unless($family === $this->jobBrief['job_type'], 422, 'Change the product family on the job form first.');
        $original = $this->jobBrief['services'] ?? [];
        $services['product'] = [...($original['product'] ?? []), ...($services['product'] ?? [])];
        if ($family !== 'books') {
            $services['components'] = collect($services['components'] ?? [])
                ->sortBy(fn (array $row): int => ($row['role'] ?? null) === 'stock' ? 0 : 1)
                ->values()->all();
            if (($services['components'][0]['role'] ?? null) !== 'stock') {
                array_unshift($services['components'], EstimatorRecipe::template($family)['components'][0]);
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
        } else {
            $services['page_no'] = $services['product']['page_count'] ?? null;
            $services['binding_type'] = $services['product']['binding'] ?? null;
            $services += Arr::only($original, JobSpecificationNormalizer::BOOK_ONLY_KEYS);
        }
        if (filled($this->jobBrief['unit_price'] ?? null)) {
            $services['commercial']['pricing_mode'] = 'agreed';
            $services['commercial']['agreed_unit_price'] = (float) $this->jobBrief['unit_price'];
        }
        $this->reviewedServices = $services;
        $this->cancelEstimate();
        $this->data['quantity'] = $input['quantity'];
        $this->data['name'] = $input['description'];
        $this->data['partner_id'] = $input['partner_id'] ?? null;
        $this->data['services'] = app(JobSpecificationNormalizer::class)->forForm($family, $services);
        $this->data['unit_price'] = $services['commercial']['agreed_unit_price'] ?? null;
        $this->data['cost_estimate_id'] = null;
        $this->data['size'] = app(JobOrderCalculationService::class)->sizeLabel($family, $services) ?: ($this->data['size'] ?? null);
    }

    protected function commercialActions(): array
    {
        $canPrice = fn (): bool => $this->jobBrief === null && PanelAccess::canSetJobPrice()
            && ($this->data['production_mode'] ?? null) === 'make_to_order' && filled($this->data['partner_id'] ?? null) && ! $this->record?->pricingIsLocked();

        return [
            Action::make('set_agreed_price')->label('Set agreed price')->icon('heroicon-o-banknotes')->color('gray')
                ->authorize($canPrice)->visible($canPrice)
                ->modalHeading('Agreed customer price')->modalSubmitActionLabel('Apply price')
                ->fillForm(fn (): array => ['unit_price' => $this->data['unit_price'] ?? null, 'due_date' => $this->data['due_date'] ?? null])
                ->schema([
                    Checkbox::make('reuse_previous_price')->label(fn (): string => 'Reuse previous unit price ('.Money::format((float) ($this->oldPrice ?? 0)).')')
                        ->visible(fn (): bool => isset($this->oldPrice))->live(),
                    TextInput::make('unit_price')->label('Agreed unit price')->numeric()->minValue(0)->maxValue(999999999)
                        ->suffix(fn (): string => Money::suffix())->required(fn (Get $get): bool => ! $get('reuse_previous_price'))
                        ->hidden(fn (Get $get): bool => (bool) $get('reuse_previous_price')),
                    DatePicker::make('due_date')->label('Payment due date'),
                ])->action(function (array $data) use ($canPrice): void {
                    abort_unless($canPrice(), 403);
                    $price = ! empty($data['reuse_previous_price']) && isset($this->oldPrice) ? $this->oldPrice : ($data['unit_price'] ?? null);
                    if (! is_numeric($price) || $price < 0) {
                        throw ValidationException::withMessages(['unit_price' => 'Enter a non-negative agreed unit price.']);
                    }
                    $this->data['unit_price'] = (float) $price;
                    $this->data['due_date'] = $data['due_date'] ?? null;
                }),
            Action::make('reviewEstimate')->label('Review estimate')->icon('heroicon-o-calculator')->color('gray')
                ->authorize(fn (): bool => $this->mayReview())->visible(fn (): bool => $this->jobBrief === null && $this->mayReview())->action('reviewEstimate'),
            Action::make('link_cost_estimate')->label('Apply finalized estimate')->icon('heroicon-o-link')->color('gray')
                ->visible(fn (): bool => $this instanceof CreateJobOrder && $this->jobBrief === null && PanelAccess::canViewJobCosts() && PanelAccess::canViewJobPrices() && Permissions::allows('job-orders', 'link_cost_estimate'))
                ->authorize(fn (): bool => $this instanceof CreateJobOrder && PanelAccess::canViewJobCosts() && PanelAccess::canViewJobPrices() && Permissions::allows('job-orders', 'link_cost_estimate'))
                ->schema([
                    Select::make('cost_estimate_id')->label('Finalized estimate')->searchable()->required()
                        ->options(fn (): array => app(JobProductionCosting::class)->eligibleEstimates((string) ($this->data['job_type'] ?? 'packages'), (int) ($this->data['quantity'] ?? 0), $this->data['partner_id'] ?? null)->limit(100)->pluck('estimate_number', 'id')->all()),
                ])->action(function (array $data): void {
                    $estimate = app(JobProductionCosting::class)->eligibleEstimates((string) $this->data['job_type'], (int) $this->data['quantity'], $this->data['partner_id'] ?? null)->findOrFail($data['cost_estimate_id']);
                    $this->data['cost_estimate_id'] = $estimate->id;
                    $this->updatedData($estimate->id, 'cost_estimate_id');
                }),
        ];
    }

    protected function getFormActions(): array
    {
        $normal = parent::getFormActions();
        foreach ($normal as $action) {
            $action->visible(fn (): bool => $this->jobBrief === null);
        }

        return [
            ...$normal,
            Action::make('useEstimateInputs')->label('Return to job with changes')
                ->visible(fn (): bool => $this->jobBrief !== null)->action('useEstimateInputs'),
            Action::make('cancelEstimate')->label('Cancel estimate changes')->color('gray')
                ->visible(fn (): bool => $this->jobBrief !== null)->action('cancelEstimate'),
        ];
    }
}
