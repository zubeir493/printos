<?php

namespace App\Filament\Resources\CostEstimates\Pages\Concerns;

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Filament\Resources\CostEstimates\Pages\CreateCostEstimate;
use App\Filament\Resources\CostEstimates\Pages\EditCostEstimate;
use App\Filament\Resources\CostEstimates\Pages\ViewCostEstimate;
use App\Filament\Resources\Proformas\ProformaResource;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Models\CostEstimate;
use App\Models\Proforma;
use App\Models\SalesOrder;
use App\Services\Costing\CostEstimateService;
use App\Services\Costing\CostingResult;
use App\Services\Costing\EstimatorRecipe;
use App\Services\Costing\SheetfedCostCalculator;
use App\Services\Proformas\ProformaPdfService;
use App\Services\Proformas\ProformaWorkflowService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;

trait HasEstimatorWorkspace
{
    public function reviewEstimatorStep(string $key): void
    {
        if (in_array($key, ['specifications', 'materials', 'production', 'pricing', 'quantities'], true)) {
            $this->js("document.getElementById('estimate-{$key}')?.scrollIntoView({behavior:'smooth',block:'center'})");
        }
    }

    protected function onValidationError(ValidationException $exception): void
    {
        parent::onValidationError($exception);

        if (($this->record ?? null) instanceof CostEstimate && $this->record->formula_version !== 'sheetfed-v2') {
            return;
        }

        $field = array_key_first($exception->errors());
        $this->reviewEstimatorStep(match (true) {
            str_starts_with($field ?? '', 'data.services.components') => 'materials',
            str_starts_with($field ?? '', 'data.services.finishing'), str_starts_with($field ?? '', 'data.services.consumables') => 'production',
            str_starts_with($field ?? '', 'data.services.commercial') => 'pricing',
            $field === 'data.services.comparison_quantities' => 'quantities',
            default => 'specifications',
        });
    }

    /** @return list<Action> */
    protected function handoffActions(): array
    {
        return [
            Action::make('saveAndDownloadProforma')->label('Save & Download Proforma')
                ->color('gray')->visible(fn (): bool => Gate::allows('create', Proforma::class))
                ->action(function () {
                    Gate::authorize('create', Proforma::class);
                    $quote = DB::transaction(fn (): Proforma => app(CostEstimateService::class)->createProforma($this->saveForHandoff()));
                    $this->record = $quote->costEstimate;
                    $this->rememberData();

                    Notification::make()
                        ->title('Proforma ready')
                        ->body($quote->proforma_number.' has been created and your PDF download is starting.')
                        ->actions([
                            Action::make('open_proforma')
                                ->label('Open Proforma')
                                ->url(ProformaResource::getUrl('view', ['record' => $quote])),
                        ])
                        ->persistent()
                        ->success()
                        ->send();

                    return app(ProformaPdfService::class)->downloadResponse($quote);
                }),
            Action::make('confirmAndCreateOrder')->label('Confirm & Create Order')
                ->visible(fn (): bool => SalesOrderResource::canCreate())
                ->action(function () {
                    Gate::authorize('create', SalesOrder::class);
                    $order = DB::transaction(fn (): SalesOrder => app(ProformaWorkflowService::class)->confirm($this->saveForHandoff(walkIn: true)));

                    return redirect(SalesOrderResource::getUrl('view', ['record' => $order]));
                }),
        ];
    }

    private function saveForHandoff(bool $walkIn = false): CostEstimate
    {
        if (! ($this instanceof CreateCostEstimate || $this instanceof EditCostEstimate)) {
            abort(403);
        }
        $data = $this->form->getState();
        if (($this->record ?? null) instanceof CostEstimate && $this->record->status === 'converted') {
            return $this->record;
        }
        if (! $walkIn && blank($data['partner_id'] ?? null)) {
            throw ValidationException::withMessages(['data.partner_id' => 'Select or add a customer to issue the quotation.']);
        }
        if (($this->record ?? null) instanceof CostEstimate) {
            $estimate = CostEstimate::query()->lockForUpdate()->findOrFail($this->record->id);
            if ($estimate->status === 'converted') {
                return $estimate;
            }
            Gate::authorize('update', $estimate);
            $estimate->update($data);

            return $estimate;
        }
        Gate::authorize('create', CostEstimate::class);

        return CostEstimate::create($data);
    }

    public function estimatorCanEdit(): bool
    {
        if ($this instanceof ViewCostEstimate) {
            return false;
        }

        return ($this->record ?? null) instanceof CostEstimate
            ? CostEstimateResource::canEdit($this->record)
            : CostEstimateResource::canCreate();
    }

    public function addEstimatorFinish(string $operation): void
    {
        abort_unless($this->estimatorCanEdit(), 403);
        abort_unless(in_array($operation, ['laminating', 'foiling', 'embossing', 'coating'], true), 422);
        $this->data = app(EstimatorRecipe::class)->addFinish($this->data, $operation);
        $this->clearEstimatorPreview();
    }

    public function updatedData(mixed $value, string $key): void
    {
        if (! $this->estimatorCanEdit()) {
            return;
        }
        $geometryChange = in_array($key, ['services.product.width_mm', 'services.product.height_mm', 'services.product.page_count', 'services.product.shape'], true);
        if ($geometryChange) {
            foreach ($this->data['services']['components'] ?? [] as $rowKey => $component) {
                $this->data['services']['components'][$rowKey]['layout_confirmed'] = false;
                $this->data['services']['components'][$rowKey]['layout_key'] = null;
                if (in_array($this->data['job_type'] ?? '', ['labels', 'stickers'], true) && ($component['role'] ?? '') === 'stock' && (str_ends_with($key, 'width_mm') || str_ends_with($key, 'height_mm'))) {
                    $dimension = str_ends_with($key, 'width_mm') ? 'width_mm' : 'height_mm';
                    $this->data['services']['components'][$rowKey][$dimension] = $value;
                }
            }
        }
        if (str_starts_with($key, 'services.consumables.') || str_starts_with($key, 'services.finishing.')) {
            $this->data['services']['product']['consumables_confirmed'] = false;
        }
        if (preg_match('/^services\.components\.([^.]+)\.(material_id|front_colors|back_colors)$/', $key, $matches)) {
            $recipe = app(EstimatorRecipe::class);
            if ($matches[2] === 'material_id') {
                $this->data = $recipe->apply($this->data, $recipe->productKey($this->data));
            }
            $component = $this->data['services']['components'][$matches[1]];
            $component['layout_confirmed'] = false;
            $component['layout_key'] = null;
            $this->data['services']['components'][$matches[1]] = $recipe->prepareComponent(
                $component, $this->data['services']['product'] ?? [], $this->data['job_type'] ?? 'labels',
            );
        }
        $this->clearEstimatorPreview();
    }

    public function clearEstimatorPreview(): void
    {
        unset($this->estimatorResult, $this->estimatorComparisons, $this->priceComparison);
    }

    /**
     * @return array{
     *     previous_job_order_number: string,
     *     previous_unit_price: float|null,
     *     current_unit_price: float|null,
     *     material_delta_percent: float|null,
     *     currency_code: string|null,
     * }|null
     */
    #[Computed]
    public function priceComparison(): ?array
    {
        $record = $this->record ?? null;
        if (! $record instanceof CostEstimate || ! $record->parent_job_order_id) {
            return null;
        }

        $quantity = isset($this->data['quantity']) ? (int) $this->data['quantity'] : null;
        $current = $record->formula_version === 'sheetfed-v2' ? $this->estimatorResult : null;

        return $record->priceComparisonSummary($current, $quantity);
    }

    public function estimatorIssueTarget(string $message): string
    {
        $message = strtolower($message);
        if (str_contains($message, 'margin') || str_contains($message, 'discount') || str_contains($message, 'overhead')) {
            return 'pricing';
        }
        if (str_contains($message, 'quantity between') || str_contains($message, 'product family')) {
            return 'specifications';
        }
        if (str_contains($message, 'consum') || str_contains($message, 'tooling') || str_contains($message, 'production route') || str_contains($message, 'binding glue') || str_contains($message, 'binding wire')) {
            return 'production';
        }

        return 'materials';
    }

    #[Computed]
    public function estimatorResult(): CostingResult
    {
        $record = $this->record ?? null;
        if ($record instanceof CostEstimate && ! $record->isEditable() && $record->formula_version === 'sheetfed-v2') {
            $snapshot = $record->calculation_snapshot ?? [];

            return new CostingResult(
                subtotal: (float) $record->subtotal, overheadAmount: (float) $record->overhead_amount,
                profitAmount: (float) $record->profit_amount, discountAmount: (float) $record->discount_amount,
                vatRate: (float) $record->vat_rate, taxAmount: (float) $record->tax_amount, total: (float) $record->total,
                unitPrice: (float) $record->unit_price, marginPercent: (float) $record->margin_percent,
                lines: $record->lines->toArray(), materialConsumption: $snapshot['material_consumption'] ?? [], machineUsage: $snapshot['machine_usage'] ?? [],
                settingsSnapshot: $record->settings_snapshot ?? [], formulaVersion: 'sheetfed-v2', diagnostics: $snapshot['diagnostics'] ?? [],
                layouts: $snapshot['layouts'] ?? [], operations: $snapshot['operations'] ?? [], commercial: $snapshot['commercial'] ?? [],
            );
        }

        return app(SheetfedCostCalculator::class)->calculate($this->data ?? [], fresh: false);
    }

    #[Computed]
    public function estimatorComparisons(): array
    {
        if (! $this->estimatorResult->isComplete()) {
            return [];
        }
        $record = $this->record ?? null;
        if ($record instanceof CostEstimate && ! $record->isEditable()) {
            return [['quantity' => $record->quantity, 'result' => $this->estimatorResult]];
        }
        $quantities = collect(explode(',', (string) ($this->data['services']['comparison_quantities'] ?? '')))
            ->filter(fn (string $value): bool => ctype_digit(trim($value)))
            ->map(fn (string $value): int => (int) trim($value))
            ->filter(fn (int $value): bool => $value > 0 && $value <= 100000000)->unique()->take(3)
            ->push((int) ($this->data['quantity'] ?? 0))->unique()->sort();
        $calculator = app(SheetfedCostCalculator::class);

        return $quantities->map(fn (int $quantity): array => [
            'quantity' => $quantity,
            'result' => $quantity === (int) ($this->data['quantity'] ?? 0)
                ? $this->estimatorResult
                : $calculator->calculate([...$this->data, 'quantity' => $quantity], fresh: false),
        ])->values()->all();
    }

    public function applyPrintPreset(?string $preset): void
    {
        abort_unless($this->estimatorCanEdit(), 403);
        $product = match ($preset) {
            'label' => ['labels', 60, 40],
            'carton' => ['packages', 120, 80],
            'perfect','saddle' => ['books', 148, 210],
            default => null,
        };
        if (! $product) {
            return;
        }
        [$family,$width,$height] = $product;
        $this->data['job_type'] = $family;
        $this->data['services']['product']['width_mm'] = $width;
        $this->data['services']['product']['height_mm'] = $height;
        $this->applyEstimatorTemplate($family, $family === 'books' ? $preset : 'perfect');
        if ($family === 'labels') {
            foreach ($this->data['services']['components'] as $id => $part) {
                if (($part['role'] ?? null) === 'stock') {
                    $this->data['services']['components'][$id]['width_mm'] = $width;
                    $this->data['services']['components'][$id]['height_mm'] = $height;
                }
            }
        }
        $this->clearEstimatorPreview();
    }

    public function applyEstimatorTemplate(string $type, string $binding = 'perfect'): void
    {
        abort_unless($this->estimatorCanEdit(), 403);
        if (! in_array($type, ['books', 'labels', 'packages', 'stickers'], true)) {
            return;
        }
        $key = app(EstimatorRecipe::class)->productKey(['job_type' => $type, 'services' => ['product' => ['binding' => $binding]]]);
        $this->data = app(EstimatorRecipe::class)->apply($this->data ?? [], $key, productChanged: true);
        $this->data['services']['product']['consumables_confirmed'] = false;
        foreach ($this->data['services']['components'] as &$component) {
            $component['layout_confirmed'] = false;
            $component['layout_key'] = null;
        }
        unset($component);
        $this->clearEstimatorPreview();
    }
}
