<?php

namespace App\Filament\Resources\JobOrders\Schemas;

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Filament\Resources\Dielines\DielineResource;
use App\Filament\Resources\Proformas\ProformaResource;
use App\Filament\Support\PanelAccess;
use App\Models\Artwork;
use App\Models\Dieline;
use App\Models\Dispatch;
use App\Models\JobOrder;
use App\Models\MaterialRequest;
use App\Services\JobOrders\JobProductionCosting;
use App\Services\JobOrders\JobProductionReadiness;
use App\Services\JobOrders\JobSpecificationNormalizer;
use App\Support\Money;
use App\Support\PrivateStorage;
use App\Support\WarehouseAccess;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Illuminate\Support\HtmlString;
use Spatie\Activitylog\Models\Activity;

class JobOrderWorkspace
{
    public static function overview(JobOrder $job): array
    {
        return [
            Section::make('Job details')->compact()->dense()->columns(['default' => 2, 'md' => 3])->columnSpan(['default' => 1, 'lg' => 2])->schema([
                TextEntry::make('name')->label('Job description')->state($job->name)->columnSpanFull(),
                TextEntry::make('customer')->state($job->isInternal() ? 'Internal job' : $job->partner?->name)->placeholder('Pending'),
                TextEntry::make('job_type')->label('Product')->state($job->job_type === 'packages' ? 'Cartons' : str($job->job_type)->headline()),
                TextEntry::make('quantity')->state($job->quantity)->numeric(),
                TextEntry::make('designer')->state($job->designer?->name)->visible(filled($job->designer_id))->placeholder('Unassigned'),
                TextEntry::make('typist')->state($job->typist?->name)->visible($job->job_type === 'books')->placeholder('Unassigned'),
                TextEntry::make('production_status')->label('Production')->state(ucfirst($job->production_status))->badge()->color($job->production_status === 'completed' ? 'success' : 'primary'),
                TextEntry::make('fulfillment_status')->label($job->isInternal() ? 'Stock receipt' : 'Delivery')->state(ucfirst($job->fulfillment_status))->badge(),
                TextEntry::make('closure_status')->label('Order')->state(ucfirst($job->closure_status))->badge(),
                TextEntry::make('financial_status')->label('Payment')->state(fn (): string => ucfirst($job->financial_status))->badge()->visible(PanelAccess::canViewJobPayments() && ! $job->isInternal()),
                TextEntry::make('size')->label('Finished size')->state($job->size)->placeholder('Pending'),
                TextEntry::make('production_due_date')->label('Production due')->state($job->production_due_date ?? ($job->uses_production_ticket ? null : $job->submission_date))->date()->placeholder('Pending'),
                TextEntry::make('proof_due_date')->label('Proof due')->state($job->proof_due_date)->date()->visible((bool) $job->proof_due_date),
                TextEntry::make('submission_date')->label('Job received')->state($job->submission_date)->date(),
                TextEntry::make('specifications')->state(app(JobSpecificationNormalizer::class)->formatForPrint($job->job_type, $job->services))
                    ->listWithLineBreaks()->placeholder('No specifications entered')->columnSpanFull(),
                TextEntry::make('design_brief')->label('Design brief')->state(data_get($job->services, 'product.design_brief'))->visible(filled(data_get($job->services, 'product.design_brief')))->columnSpanFull(),
                TextEntry::make('instructions')->label('Production instructions')->state($job->instructions)->visible(filled($job->instructions))->columnSpanFull(),
                TextEntry::make('remarks')->state($job->remarks)->visible(filled($job->remarks))->columnSpanFull(),
                TextEntry::make('related_estimate')->label('Linked estimate')->state($job->costEstimate?->estimate_number)->visible(filled($job->cost_estimate_id) && PanelAccess::canViewJobCosts())
                    ->url(fn (): ?string => $job->costEstimate && CostEstimateResource::canView($job->costEstimate) ? CostEstimateResource::getUrl('view', ['record' => $job->costEstimate]) : null),
                TextEntry::make('related_quotation')->label('Approved quotation')->state($job->proforma?->proforma_number)
                    ->visible(filled($job->proforma_id))->url(fn (): ?string => $job->proforma && ProformaResource::canView($job->proforma) ? ProformaResource::getUrl('view', ['record' => $job->proforma]) : null),
            ]),
            Section::make('Production readiness')->compact()->schema([
                TextEntry::make('readiness')->hiddenLabel()->state(fn (): HtmlString => new HtmlString(view('filament.resources.job-orders.production-readiness', app(JobProductionReadiness::class)->forJob($job))->render())),
            ]),
        ];
    }

    public static function production(JobOrder $job): array
    {
        return [
            Section::make('Manufacturing progress')->compact()->columns(3)->schema([
                TextEntry::make('produced_quantity')->label('Produced')->state($job->production_status === 'completed' && $job->produced_quantity <= 0 ? null : $job->produced_quantity)->numeric()->placeholder('Not recorded'),
                TextEntry::make('remaining_production')->label('Remaining')->state($job->production_status === 'completed' ? 0 : $job->remaining_production_quantity)->numeric(),
                TextEntry::make('production_completed_at')->label('Manufacturing completed')->state($job->production_completed_at ?? ($job->production_status === 'completed' ? $job->completed_at : null))->dateTime()->placeholder('Pending'),
                TextEntry::make('designer')->state($job->designer?->name)->placeholder('Unassigned'),
                TextEntry::make('typist')->state($job->typist?->name)->visible($job->job_type === 'books')->placeholder('Unassigned'),
                TextEntry::make('finished_product')->state($job->outputInventoryItem?->name)->placeholder('Pending'),
            ]),
            Section::make('Manufacturing operations')->compact()->visible(filled($job->machine_plan))->schema([
                RepeatableEntry::make('operations')->hiddenLabel()->state($job->machine_plan ?? [])->table([
                    TableColumn::make('Operation'), TableColumn::make('Machine'), TableColumn::make('Workload'), TableColumn::make('Setup hours'), TableColumn::make('Run hours'),
                ])->schema([
                    TextEntry::make('label'), TextEntry::make('machine_name')->placeholder('Unassigned'),
                    TextEntry::make('workload')->numeric(maxDecimalPlaces: 2), TextEntry::make('setup_hours')->numeric(maxDecimalPlaces: 2), TextEntry::make('run_hours')->numeric(maxDecimalPlaces: 2),
                ]),
            ]),
            Section::make('Planned sheet usage')->compact()->visible(fn (): bool => ($job->calculation_snapshot['layout_verified'] ?? true) && filled($job->calculation_snapshot['layouts'] ?? []))->schema([
                RepeatableEntry::make('layout_usage')->hiddenLabel()->state($job->calculation_snapshot['layouts'] ?? [])
                    ->table([TableColumn::make('Component'), TableColumn::make('Net press sheets'), TableColumn::make('Gross press sheets'), TableColumn::make('Waste allowance')])->schema([
                        TextEntry::make('label'), TextEntry::make('net_press_sheets')->numeric(), TextEntry::make('gross_press_sheets')->numeric(),
                        TextEntry::make('waste_sheets')->numeric()->placeholder('Pending'),
                    ]),
            ]),
            Section::make('Production records')->compact()->visible(fn (): bool => $job->productionPlanItems()->exists())->schema([
                RepeatableEntry::make('plan_items')->hiddenLabel()->state(fn (): array => $job->productionPlanItems()->with(['productionPlanMachine.machine', 'reportItems'])->get()->map(fn ($item): array => [
                    'machine' => $item->productionPlanMachine?->machine?->name,
                    'planned' => $item->planned_quantity,
                    'actual' => $item->reportItems->sum('actual_quantity'),
                    'plates' => $item->reportItems->sum('plates_used'),
                    'rounds' => $item->reportItems->sum('rounds'),
                ])->all())->table([TableColumn::make('Machine'), TableColumn::make('Planned'), TableColumn::make('Reported'), TableColumn::make('Plates'), TableColumn::make('Rounds')])->schema([
                    TextEntry::make('machine'), TextEntry::make('planned')->numeric(), TextEntry::make('actual')->numeric(), TextEntry::make('plates')->numeric(), TextEntry::make('rounds')->numeric(),
                ]),
            ]),
            Section::make('Output stock movements')->compact()->visible(fn (): bool => $job->productionMovements()->exists())->schema([
                RepeatableEntry::make('output_movements')->hiddenLabel()->state(fn (): array => WarehouseAccess::scope($job->productionMovements()->getQuery(), 'warehouse_id')->with('warehouse')->latest('movement_date')->limit(50)->get()->map(fn ($movement): array => [
                    'date' => $movement->movement_date, 'warehouse' => $movement->warehouse?->name, 'quantity' => $movement->quantity,
                ])->all())->table([TableColumn::make('Date'), TableColumn::make('Warehouse'), TableColumn::make('Quantity')])->schema([
                    TextEntry::make('date')->dateTime(), TextEntry::make('warehouse'), TextEntry::make('quantity')->numeric(),
                ]),
            ]),
            Section::make('Fulfillment')->compact()->columns(3)->schema([
                TextEntry::make('fulfillment')->label('Status')->state(ucfirst($job->fulfillment_status))->badge(),
                TextEntry::make('delivered')->label('Delivered quantity')->state($job->delivered_quantity)->numeric()->visible(! $job->isInternal()),
                TextEntry::make('warehouse')->state($job->productionWarehouse?->name)->visible($job->isInternal())->placeholder('Pending'),
                TextEntry::make('stock_received_at')->state($job->stock_received_at)->dateTime()->visible($job->isInternal())->placeholder('Pending'),
            ]),
        ];
    }

    public static function materials(JobOrder $job): array
    {
        return [
            Section::make('Material requirements')->compact()->schema([
                RepeatableEntry::make('requirements')->hiddenLabel()->state(fn (): array => $job->production_warehouse_id && ! WarehouseAccess::allows($job->production_warehouse_id) ? [] : $job->materialsSummaryFor($job->production_warehouse_id))
                    ->table([TableColumn::make('Material'), TableColumn::make('Unit'), TableColumn::make('Required'), TableColumn::make('Issued'), TableColumn::make('Available'), TableColumn::make('Shortage')])
                    ->schema([TextEntry::make('material_name'), TextEntry::make('unit'), TextEntry::make('required')->numeric(maxDecimalPlaces: 4), TextEntry::make('issued')->numeric(maxDecimalPlaces: 4), TextEntry::make('available')->numeric(maxDecimalPlaces: 4), TextEntry::make('shortage')->numeric(maxDecimalPlaces: 4)->badge()->color(fn ($state): string => $state > 0 ? 'warning' : 'success')])->placeholder('No material requirements yet'),
            ]),
            Section::make('Material movements')->compact()->visible(fn (): bool => $job->materialMovements()->whereIn('type', ['consumption', 'material_return'])->exists())->schema([
                RepeatableEntry::make('movements')->hiddenLabel()->state(fn (): array => WarehouseAccess::scope($job->materialMovements()->getQuery(), 'warehouse_id')->whereIn('type', ['consumption', 'material_return'])->with('inventoryItem')->latest('movement_date')->limit(50)->get()->map(fn ($movement): array => [
                    'date' => $movement->movement_date, 'material' => $movement->inventoryItem?->name, 'type' => $movement->type === 'consumption' ? 'Issued' : 'Returned', 'quantity' => abs((float) $movement->quantity),
                ])->all())->table([TableColumn::make('Date'), TableColumn::make('Material'), TableColumn::make('Movement'), TableColumn::make('Quantity')])->schema([
                    TextEntry::make('date')->date(), TextEntry::make('material'), TextEntry::make('type'), TextEntry::make('quantity')->numeric(maxDecimalPlaces: 4),
                ]),
            ]),
        ];
    }

    public static function artwork(JobOrder $job): array
    {
        return [
            Section::make('Artwork and dielines')->compact()->columns(2)->schema([
                TextEntry::make('artwork_version')->state(data_get($job->services, 'product.artwork_revision'))->placeholder('Not specified'),
                TextEntry::make('proof_due')->state($job->proof_due_date)->date()->placeholder('Not specified'),
                TextEntry::make('deliverables')->label('Required files')->state(collect($job->deliverables ?? [])->pluck('label')->all())->listWithLineBreaks()->placeholder('No required files specified'),
                TextEntry::make('dielines')->state(fn (): array => $job->dielines()->pluck('name')->merge(Dieline::query()->whereKey(data_get($job->services, 'product.dieline_id'))->pluck('name'))->unique()->values()->all())->listWithLineBreaks()->placeholder('No linked dielines')->visible(in_array($job->job_type, JobSpecificationNormalizer::DIELINE_JOB_TYPES, true))
                    ->url(fn (): ?string => DielineResource::canViewAny() ? DielineResource::getUrl('index', ['job_order_id' => $job->id]) : null),
            ]),
        ];
    }

    public static function financials(JobOrder $job): array
    {
        $prices = PanelAccess::canViewJobPrices() && ! $job->isInternal();
        $costs = PanelAccess::canViewJobCosts();
        $profit = PanelAccess::canViewJobProfitability() && ! $job->isInternal();
        $payments = PanelAccess::canViewJobPayments() && ! $job->isInternal();
        $estimated = $job->estimated_production_costs;
        $actual = $job->actual_production_costs;
        if ($actual !== null && $costs && ! $job->stock_received_at && in_array((string) $job->status, ['production', 'completed'], true)) {
            $actual['materials'] = app(JobProductionCosting::class)->issuedMaterialCost($job);
        }
        $agreed = filled($job->proforma_task_id) || ($job->services['commercial']['pricing_mode'] ?? null) === 'agreed' || (float) $job->subtotal > 0 && ($job->services['costing_version'] ?? null) !== 'sheetfed-v2';
        $currency = fn (mixed $state): string => Money::format((float) $state, 2);

        return [
            Section::make('Commercial documents')->compact()->dense()->columns(3)->visible($prices)->schema([
                TextEntry::make('estimate')->label('Linked estimate')->state($job->costEstimate?->estimate_number)->placeholder('None')
                    ->url(fn (): ?string => $job->costEstimate && $costs && CostEstimateResource::canView($job->costEstimate) ? CostEstimateResource::getUrl('view', ['record' => $job->costEstimate]) : null),
                TextEntry::make('proforma')->label('Proforma')->state($job->proforma?->proforma_number)->placeholder('None')
                    ->url(fn (): ?string => $job->proforma && ProformaResource::canView($job->proforma) ? ProformaResource::getUrl('view', ['record' => $job->proforma]) : null),
                TextEntry::make('unit_price')->label($agreed ? 'Agreed unit price' : 'Suggested unit price')->state(($agreed || $job->subtotal > 0) && $job->quantity > 0 ? (float) $job->subtotal / $job->quantity : null)->formatStateUsing(fn (mixed $state): string => Money::format((float) $state, 4))->placeholder('Pending'),
                TextEntry::make('suggested_price')->label('Suggested selling price')->state(data_get($job->calculation_snapshot, 'commercial.suggested_net_sell'))->formatStateUsing($currency)->visible($agreed && filled(data_get($job->calculation_snapshot, 'commercial.suggested_net_sell'))),
                TextEntry::make('subtotal')->label($agreed ? 'Agreed net selling price' : 'Suggested net selling price')->state($agreed || $job->subtotal > 0 ? $job->subtotal : null)->formatStateUsing($currency)->placeholder('Pending'),
                TextEntry::make('invoices')->label('Invoices')->state(fn (): array => $job->invoices()->pluck('invoice_number')->merge($job->salesInvoices()->pluck('invoice_number'))->all())->listWithLineBreaks()->placeholder('Not billed'),
                TextEntry::make('tax')->state($job->tax_amount)->formatStateUsing($currency),
                TextEntry::make('total')->state($job->total)->formatStateUsing($currency),
            ]),
            Section::make('Manufacturing costs')->compact()->dense()->visible($costs)->schema([
                TextEntry::make('cost_reviewed_at')->label('Cost reviewed')->state($job->cost_reviewed_at)->dateTime()->placeholder('Pending'),
                TextEntry::make('cost_calc_file')->label('Cost calculation file')->state($job->cost_calc_file)->formatStateUsing(fn (): string => 'Download document')->visible(filled($job->cost_calc_file) && $job->cost_calc_file !== 'legacy-cost-calculation')->url(fn (): ?string => filled($job->cost_calc_file) && $job->cost_calc_file !== 'legacy-cost-calculation' ? PrivateStorage::downloadUrl($job->cost_calc_file) : null),
                RepeatableEntry::make('costs')->hiddenLabel()->state(fn (): array => collect(JobProductionCosting::CATEGORIES)->map(fn (string $label, string $key): array => [
                    'category' => $label, 'estimated' => $estimated[$key] ?? null,
                    'actual' => $key === 'materials' && ! $job->stock_received_at && in_array((string) $job->status, ['production', 'completed'], true) ? app(JobProductionCosting::class)->issuedMaterialCost($job) : ($actual[$key] ?? null),
                ])->values()->all())->table([TableColumn::make('Cost'), TableColumn::make('Estimated'), TableColumn::make('Actual')])->schema([
                    TextEntry::make('category'), TextEntry::make('estimated')->formatStateUsing($currency)->placeholder('Pending'), TextEntry::make('actual')->formatStateUsing($currency)->placeholder('Pending'),
                ]),
                TextEntry::make('estimated_total')->label('Estimated manufacturing cost')->state($estimated !== null ? array_sum($estimated) : null)->formatStateUsing($currency)->placeholder('Pending'),
                TextEntry::make('actual_total')->label('Actual manufacturing cost')->state($actual !== null ? array_sum($actual) : null)->formatStateUsing($currency)->placeholder('Pending'),
            ]),
            Section::make('Profitability')->compact()->dense()->columns(2)->visible($profit)->schema([
                TextEntry::make('estimated_profit')->state($estimated !== null && $job->subtotal > 0 ? (float) $job->subtotal - array_sum($estimated) : null)->formatStateUsing($currency)->placeholder('Pending'),
                TextEntry::make('actual_profit')->state($actual !== null && $job->subtotal > 0 ? (float) $job->subtotal - array_sum($actual) : null)->formatStateUsing($currency)->placeholder('Pending'),
            ]),
            Section::make('Payment status')->compact()->dense()->columns(3)->visible($payments)->schema([
                TextEntry::make('financial_status')->label('Payment')->state(ucfirst($job->financial_status))->badge(),
                TextEntry::make('paid')->state(fn (): float => $job->paid_amount)->formatStateUsing($currency),
                TextEntry::make('balance')->state(fn (): float => $job->balance)->formatStateUsing($currency),
                TextEntry::make('due_date')->label('Payment due')->state($job->due_date)->date()->placeholder('Not specified'),
            ]),
            Section::make('Allocated legacy payments')->compact()->visible($payments && filled($job->legacy_job_order_group_id))->schema([
                RepeatableEntry::make('legacy_payments')->hiddenLabel()->state(fn (): array => $job->legacyPaymentAllocations()->with('payment')->get()->filter(fn ($allocation): bool => (bool) $allocation->payment)->map(fn ($allocation): array => [
                    'number' => $allocation->payment->payment_number, 'date' => $allocation->payment->payment_date, 'amount' => $allocation->amount, 'status' => $allocation->payment->voided_at ? 'Voided' : 'Applied',
                ])->all())->table([TableColumn::make('Payment'), TableColumn::make('Date'), TableColumn::make('Allocated'), TableColumn::make('Status')])->schema([
                    TextEntry::make('number'), TextEntry::make('date')->date(), TextEntry::make('amount')->formatStateUsing($currency), TextEntry::make('status'),
                ]),
            ]),
        ];
    }

    public static function activity(JobOrder $job): array
    {
        return [
            Section::make('Recent job activity')->compact()->schema([
                RepeatableEntry::make('changes')->hiddenLabel()->state(fn (): array => Activity::query()
                    ->where(fn ($query) => $query
                        ->where(fn ($jobs) => $jobs->where('subject_type', $job->getMorphClass())->where('subject_id', $job->id))
                        ->orWhere(fn ($artwork) => $artwork->where('subject_type', (new Artwork)->getMorphClass())->whereIn('subject_id', $job->artworks()->select('id')))
                        ->orWhere(fn ($materials) => $materials->where('subject_type', (new MaterialRequest)->getMorphClass())->whereIn('subject_id', $job->materialRequests()->select('id')))
                        ->orWhere(fn ($dispatches) => $dispatches->where('subject_type', (new Dispatch)->getMorphClass())->whereIn('subject_id', $job->dispatches()->select('id'))))
                    ->with('causer')->latest('id')->limit(50)->get()->map(fn (Activity $activity): array => [
                        'date' => $activity->created_at, 'user' => $activity->causer?->name, 'event' => ucfirst($activity->event ?? $activity->description),
                        'subject' => str($activity->log_name)->headline()->toString(),
                        'status' => data_get($activity->properties, 'attributes.status') ?? (data_get($activity->properties, 'attributes.is_approved') === true ? 'Approved' : (data_get($activity->properties, 'attributes.is_approved') === false ? 'Approval pending' : null)),
                    ])->all())->table([TableColumn::make('Date'), TableColumn::make('By'), TableColumn::make('Record'), TableColumn::make('Event'), TableColumn::make('Status')])->schema([
                        TextEntry::make('date')->dateTime(), TextEntry::make('user')->placeholder('System'), TextEntry::make('subject'), TextEntry::make('event'), TextEntry::make('status')->placeholder('—'),
                    ])->placeholder('No recorded activity'),
            ]),
        ];
    }
}
