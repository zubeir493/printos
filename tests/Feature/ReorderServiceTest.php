<?php

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Filament\Resources\CostEstimates\Pages\EditCostEstimate;
use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Resources\JobOrders\Pages\ListJobOrders;
use App\Filament\Resources\JobOrders\Pages\ViewJobOrder;
use App\Filament\Resources\Partners\Pages\ViewPartner;
use App\Filament\Resources\Partners\RelationManagers\JobOrdersRelationManager;
use App\Filament\Resources\SalesOrders\Pages\ViewSalesOrder;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Models\Artwork;
use App\Models\CostEstimate;
use App\Models\Dieline;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Machine;
use App\Models\Partner;
use App\Models\Proforma;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Costing\CostEstimateService;
use App\Services\JobOrders\ReorderService;
use App\Services\Proformas\ProformaWorkflowService;
use App\UserRole;
use Database\Seeders\CostingDemoSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(CostingDemoSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $this->buyer = Partner::factory()->create(['is_customer' => true, 'name' => 'Selam Publishers']);
});

function completedJobFromDemo(string $code, Partner $buyer): JobOrder
{
    $estimate = CostEstimate::where('estimate_number', 'DEMO-CE-'.$code)->firstOrFail();
    $estimate->update(['partner_id' => $buyer->id, 'deadline' => today()->addWeek()]);

    $order = app(ProformaWorkflowService::class)->confirm($estimate);
    $job = $order->jobOrders()->with('components')->sole();

    $artwork = Artwork::create([
        'job_order_id' => $job->id,
        'filename' => "artworks/{$code}.pdf",
        'deliverable' => 'Print-ready artwork',
        'is_approved' => true,
        'uploaded_by' => auth()->id(),
    ]);

    $dieline = Dieline::factory()->create([
        'name' => "{$code} Die",
        'job_order_id' => $job->id,
        'created_by' => auth()->id(),
    ]);

    $job->updateQuietly([
        'artwork_id' => $artwork->id,
        'dieline_id' => $dieline->id,
        'proof_status' => 'approved',
        'status' => 'completed',
        'completed_at' => now()->subDay(),
    ]);

    foreach ($job->components as $index => $component) {
        $component->update([
            'plate_reference' => "PLT-{$code}-".($index + 1),
            'dieline_id' => $dieline->id,
        ]);
    }

    return $job->fresh(['components', 'costEstimate', 'salesOrder', 'salesOrderItem', 'artwork', 'dieline']);
}

it('re-quotes with live component paper prices and machine rates and renders the comparison banner', function (): void {
    $job = completedJobFromDemo('PERFECT', $this->buyer);
    $originalEstimate = $job->costEstimate;
    $originalUnitPrice = (float) $job->salesOrderItem->unit_price;

    $firstComponentMaterialId = $job->components->first()->inventory_item_id;
    $paper = InventoryItem::findOrFail($firstComponentMaterialId);
    $originalPaperCost = (float) $paper->average_cost;
    $paper->update(['average_cost' => round($originalPaperCost * 1.5, 4)]);

    $pressId = collect($originalEstimate->services['components'])->pluck('machine_id')->filter()->first();
    $press = Machine::findOrFail($pressId);
    $press->update(['hourly_cost' => (float) $press->hourly_cost + 200]);

    $requote = app(ReorderService::class)->createRequoteEstimate($job, ['reuse_tooling' => false]);

    expect($requote->status)->toBe('draft')
        ->and($requote->parent_job_order_id)->toBe($job->id)
        ->and($requote->reuse_tooling)->toBeFalse()
        ->and($requote->artwork_id)->toBe($job->artwork_id)
        ->and($requote->dieline_id)->toBe($job->dieline_id)
        ->and((float) $requote->unit_price)->toBeGreaterThan($originalUnitPrice)
        ->and(collect($requote->services['components'])->pluck('plate_reference')->all())
        ->toEqual($job->components->pluck('plate_reference')->all());

    $summary = $requote->priceComparisonSummary();
    expect($summary)->not->toBeNull()
        ->and($summary['previous_job_order_number'])->toBe($job->job_order_number)
        ->and($summary['previous_unit_price'])->toBe($originalUnitPrice)
        ->and($summary['current_unit_price'])->toBe((float) $requote->unit_price)
        ->and($summary['material_delta_percent'])->toBeGreaterThan(0.0);

    Livewire::test(EditCostEstimate::class, ['record' => $requote->id])
        ->assertSee('Previous unit price:')
        ->assertSee('Current cost-adjusted unit price:')
        ->assertSee('Material delta:')
        ->assertSee($job->job_order_number)
        ->assertSee('Artwork #'.$job->artwork_id.' linked')
        ->assertSee($job->dieline->name);
});

it('zeroes plate and die tooling setup costs when reuse_tooling is enabled and restores them when toggled off', function (): void {
    $job = completedJobFromDemo('PACKAGES', $this->buyer);
    $service = app(ReorderService::class);

    $freshTooling = $service->createRequoteEstimate($job, ['reuse_tooling' => false]);
    $reusedTooling = $service->createRequoteEstimate($job, ['reuse_tooling' => true]);

    $plateLinesFresh = $freshTooling->lines->filter(fn ($line): bool => ($line->snapshot['line_type'] ?? null) === 'plate');
    $plateLinesReused = $reusedTooling->lines->filter(fn ($line): bool => ($line->snapshot['line_type'] ?? null) === 'plate');
    $dieLinesFresh = $freshTooling->lines->where('category', 'Tooling');
    $dieLinesReused = $reusedTooling->lines->where('category', 'Tooling');

    expect($plateLinesFresh)->not->toBeEmpty()
        ->and((float) $plateLinesFresh->sum('total'))->toBeGreaterThan(0.0)
        ->and((float) $plateLinesReused->sum('total'))->toBe(0.0)
        ->and($plateLinesReused->every(fn ($line): bool => ($line->snapshot['cost_source'] ?? null) === 'reuse_tooling'))->toBeTrue()
        ->and($dieLinesFresh)->not->toBeEmpty()
        ->and((float) $dieLinesFresh->sum('total'))->toBeGreaterThan(0.0)
        ->and((float) $dieLinesReused->sum('total'))->toBe(0.0)
        ->and($dieLinesReused->every(fn ($line): bool => ($line->snapshot['cost_source'] ?? null) === 'reuse_tooling'))->toBeTrue()
        ->and((float) $reusedTooling->subtotal)->toBeLessThan((float) $freshTooling->subtotal);

    Livewire::test(EditCostEstimate::class, ['record' => $reusedTooling->id])
        ->fillForm(['reuse_tooling' => false])
        ->call('save')
        ->assertHasNoFormErrors();

    $reusedTooling->refresh();
    expect($reusedTooling->reuse_tooling)->toBeFalse()
        ->and((float) $reusedTooling->lines->filter(fn ($line): bool => str_ends_with($line->label, ' · plates'))->sum('total'))->toBeGreaterThan(0.0)
        ->and((float) $reusedTooling->lines->where('category', 'Tooling')->sum('total'))->toBeGreaterThan(0.0);

    $reusedTooling->update(['reuse_tooling' => true]);
    $reusedTooling = app(CostEstimateService::class)->recalculate($reusedTooling);
    $order = app(ProformaWorkflowService::class)->confirm($reusedTooling);
    $repeatTicket = $order->jobOrders()->with('components')->sole();

    expect($repeatTicket->is_repeat)->toBeTrue()
        ->and($repeatTicket->reuse_tooling)->toBeTrue()
        ->and($repeatTicket->parent_job_order_id)->toBe($job->id)
        ->and($repeatTicket->artwork_id)->toBe($job->artwork_id)
        ->and($repeatTicket->dieline_id)->toBe($job->dieline_id)
        ->and($repeatTicket->proof_status)->toBe('approved')
        ->and($repeatTicket->components->pluck('plate_reference')->all())
        ->toEqual($job->components->pluck('plate_reference')->all());
});

it('creates a direct repeat order with last agreed pricing and preserves job links and components', function (): void {
    $job = completedJobFromDemo('PERFECT', $this->buyer);
    $lastAgreedUnitPrice = (float) $job->salesOrderItem->unit_price;
    $proformaCount = Proforma::count();

    $paper = InventoryItem::findOrFail($job->components->first()->inventory_item_id);
    $paper->update(['average_cost' => (float) $paper->average_cost * 2]);

    $repeatOrder = app(ReorderService::class)->createDirectRepeatOrder($job, [
        'pricing_mode' => 'last_agreed',
        'quantity' => $job->quantity * 2,
        'reuse_tooling' => true,
        'artwork_unchanged' => true,
        'promised_delivery_date' => today()->addDays(10),
    ]);

    $repeatItem = $repeatOrder->salesOrderItems()->sole();
    $repeatJob = $repeatOrder->jobOrders()->with('components')->sole();

    expect(Proforma::count())->toBe($proformaCount)
        ->and($repeatOrder->status)->toBe('confirmed')
        ->and($repeatOrder->partner_id)->toBe($this->buyer->id)
        ->and((float) $repeatItem->unit_price)->toBe($lastAgreedUnitPrice)
        ->and((int) $repeatItem->quantity)->toBe($job->quantity * 2)
        ->and($repeatJob->is_repeat)->toBeTrue()
        ->and($repeatJob->reuse_tooling)->toBeTrue()
        ->and($repeatJob->parent_job_order_id)->toBe($job->id)
        ->and($repeatJob->artwork_id)->toBe($job->artwork_id)
        ->and($repeatJob->dieline_id)->toBe($job->dieline_id)
        ->and($repeatJob->proof_status)->toBe('approved')
        ->and($repeatJob->components)->toHaveCount(2)
        ->and($repeatJob->components->pluck('plate_reference')->all())
        ->toEqual($job->components->pluck('plate_reference')->all())
        ->and($repeatJob->components->pluck('dieline_id')->all())
        ->toEqual($job->components->pluck('dieline_id')->all())
        ->and((int) $repeatJob->components->first()->net_sheets)
        ->toBe((int) $job->components->first()->net_sheets * 2);
});

it('creates a direct repeat order with live recalculated pricing when paper prices rise', function (): void {
    $job = completedJobFromDemo('PERFECT', $this->buyer);
    $originalUnitPrice = (float) $job->salesOrderItem->unit_price;
    $proformaCount = Proforma::count();

    $paper = InventoryItem::findOrFail($job->components->last()->inventory_item_id);
    $paper->update(['average_cost' => (float) $paper->average_cost * 1.8]);

    $repeatOrder = app(ReorderService::class)->createDirectRepeatOrder($job, [
        'pricing_mode' => 'recalculated',
        'quantity' => $job->quantity,
        'reuse_tooling' => false,
        'artwork_unchanged' => false,
    ]);

    $repeatItem = $repeatOrder->salesOrderItems()->sole();
    $repeatJob = $repeatOrder->jobOrders()->with('components')->sole();

    expect(Proforma::count())->toBe($proformaCount)
        ->and($repeatOrder->status)->toBe('confirmed')
        ->and((float) $repeatItem->unit_price)->toBeGreaterThan($originalUnitPrice)
        ->and($repeatItem->cost_estimate_id)->not->toBe($job->cost_estimate_id)
        ->and($repeatJob->is_repeat)->toBeTrue()
        ->and($repeatJob->parent_job_order_id)->toBe($job->id)
        ->and($repeatJob->artwork_id)->toBe($job->artwork_id)
        ->and($repeatJob->dieline_id)->toBe($job->dieline_id)
        ->and($repeatJob->proof_status)->toBe('pending')
        ->and($repeatJob->components)->toHaveCount(2);
});

it('creates a draft sheetfed re-quote even when the source job order had no cost estimate', function (): void {
    $job = JobOrder::factory()->create([
        'partner_id' => $this->buyer->id,
        'job_type' => 'labels',
        'quantity' => 2500,
        'status' => 'completed',
    ]);
    $artwork = Artwork::create([
        'job_order_id' => $job->id,
        'filename' => 'artworks/direct.pdf',
        'deliverable' => 'Main artwork',
        'is_approved' => true,
        'uploaded_by' => auth()->id(),
    ]);
    $dieline = Dieline::factory()->create(['job_order_id' => $job->id, 'created_by' => auth()->id()]);
    $job->updateQuietly(['artwork_id' => $artwork->id, 'dieline_id' => $dieline->id]);

    $requote = app(ReorderService::class)->createRequoteEstimate($job);

    expect($requote->parent_job_order_id)->toBe($job->id)
        ->and($requote->formula_version)->toBe('sheetfed-v2')
        ->and($requote->artwork_id)->toBe($artwork->id)
        ->and($requote->dieline_id)->toBe($dieline->id)
        ->and($requote->quantity)->toBe(2500);
});

it('exposes the reorder modal on job orders list, view page, and partner job history tab', function (): void {
    $job = completedJobFromDemo('LABELS', $this->buyer);

    $listPage = Livewire::test(ListJobOrders::class)->loadTable()
        ->assertCanSeeTableRecords([$job])
        ->callAction(TestAction::make('reorder')->table($job), [
            'mode' => 'requote',
            'quantity' => $job->quantity,
            'reuse_tooling' => true,
        ])
        ->assertHasNoActionErrors();

    $requote = CostEstimate::query()->where('parent_job_order_id', $job->id)->sole();
    $listPage->assertRedirect(CostEstimateResource::getUrl('edit', ['record' => $requote]));

    $viewPage = Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionVisible('reorder')
        ->callAction('reorder', [
            'mode' => 'direct',
            'quantity' => $job->quantity,
            'reuse_tooling' => true,
            'pricing_mode' => 'last_agreed',
            'artwork_unchanged' => true,
            'promised_delivery_date' => today()->addWeek()->toDateString(),
        ])
        ->assertHasNoActionErrors();

    $repeatOrder = SalesOrder::query()
        ->where('id', '!=', $job->sales_order_id)
        ->where('partner_id', $this->buyer->id)
        ->sole();
    $viewPage->assertRedirect(SalesOrderResource::getUrl('view', ['record' => $repeatOrder]));

    Livewire::test(JobOrdersRelationManager::class, [
        'ownerRecord' => $this->buyer,
        'pageClass' => ViewPartner::class,
    ])
        ->assertSee('Job History / Reorder')
        ->assertCanSeeTableRecords([$job])
        ->assertActionVisible(TestAction::make('reorder')->table($job));
});

it('hides reorder from shop-floor roles without commercial permissions', function (UserRole $role): void {
    $job = completedJobFromDemo('LABELS', $this->buyer);
    $user = User::factory()->create(['role' => $role]);
    $job->updateQuietly(['designer_id' => $user->id]);
    $this->actingAs($user);

    $action = JobOrderActions::reorder()->record($job);
    expect($action->isVisible())->toBeFalse()
        ->and($action->isAuthorized())->toBeFalse();

    if ($role !== UserRole::Production) {
        Livewire::test(ViewJobOrder::class, ['record' => $job->id])
            ->assertActionHidden('reorder');
    }
})->with([UserRole::Production, UserRole::Design, UserRole::Warehouse]);

it('allows operations to access estimates, orders, and reorder while keeping profitability owner-only', function (): void {
    $job = completedJobFromDemo('LABELS', $this->buyer);
    $ops = User::factory()->create(['role' => UserRole::Operations]);
    $this->actingAs($ops);

    expect($ops->can('create', CostEstimate::class))->toBeTrue()
        ->and($ops->can('create', SalesOrder::class))->toBeTrue()
        ->and(JobOrderActions::reorder()->record($job)->isVisible())->toBeTrue();

    Livewire::test(ViewSalesOrder::class, ['record' => $job->sales_order_id])
        ->assertDontSee('Actual Gross Margin')
        ->assertDontSee('Estimated Cost');
});

it('preserves component tooling on non-sheetfed re-quotes, keeps setup waste fixed on repeat scaling, and filters comparison lines canonically', function (): void {
    $job = completedJobFromDemo('PACKAGES', $this->buyer);
    $dieline = $job->dieline;
    $source = $job->costEstimate;

    // 1. Legacy non-sheetfed estimate preserves component plate_reference and dieline_id
    $legacySource = CostEstimate::create([
        'job_type' => 'packages',
        'partner_id' => $this->buyer->id,
        'description' => 'Legacy Box',
        'quantity' => $job->quantity,
        'deadline' => today()->addWeek(),
        'formula_version' => 'legacy-v1',
        'status' => 'finalized',
        'unit_price' => 10,
        'total' => 10 * $job->quantity,
        'services' => ['costing_version' => 'legacy-v1', 'paper_cost' => 100],
    ]);
    $job->updateQuietly(['cost_estimate_id' => $legacySource->id]);
    $legacyRequote = app(ReorderService::class)->createRequoteEstimate($job->fresh(['components', 'costEstimate.lines', 'salesOrderItem', 'artworks', 'dielines']));
    expect($legacyRequote->services['components'])->not->toBeEmpty()
        ->and($legacyRequote->services['components'][0]['plate_reference'])->toBe($job->components->first()->plate_reference)
        ->and($legacyRequote->services['components'][0]['dieline_id'])->toBe($dieline->id);

    // 2. Canonical comparison filtering ignores brittle ' · plates' suffix on paper and excludes canonical plate/die lines
    $legacySource->lines()->delete();
    $legacySource->lines()->createMany([
        [
            'category' => 'Material',
            'label' => 'Art Board · plates',
            'quantity' => 10,
            'unit' => 'sheet',
            'unit_cost' => 50,
            'total' => 500,
            'sort' => 1,
            'snapshot' => ['inventory' => ['category' => 'board']],
        ],
        [
            'category' => 'Material',
            'label' => 'Offset Plate Set',
            'quantity' => 4,
            'unit' => 'plate',
            'unit_cost' => 250,
            'total' => 1000,
            'sort' => 2,
            'snapshot' => ['inventory' => ['category' => 'plate'], 'line_type' => 'plate'],
        ],
    ]);
    $comparisonRequote = app(ReorderService::class)->createRequoteEstimate($job->fresh(['components', 'costEstimate.lines', 'salesOrderItem', 'artworks', 'dielines']));
    expect((float) $comparisonRequote->price_comparison['previous_material_cost'])->toBe(500.0);

    // 3. Direct repeat keeps fixed makeready/setup waste constant and scales only variable run waste
    $job->updateQuietly(['cost_estimate_id' => $source->id]);
    $part = $job->components->first();
    $part->update(['net_sheets' => 1000, 'waste_sheets' => 120]);
    $ops = $source->calculation_snapshot['operations'] ?? [];
    foreach ($ops as &$op) {
        if (array_key_exists('setup_waste_per_pass', $op)) {
            $op['setup_waste_per_pass'] = 50;
            $op['passes_per_form'] = 2;
            $op['forms'] = 1;
        }
    }
    unset($op);
    $snapshot = $source->calculation_snapshot ?? [];
    $snapshot['operations'] = $ops;
    $source->updateQuietly(['calculation_snapshot' => $snapshot]);

    $repeatOrder = app(ReorderService::class)->createDirectRepeatOrder($job->fresh(['components', 'costEstimate.lines', 'salesOrder', 'salesOrderItem', 'artworks', 'dielines']), [
        'pricing_mode' => 'last_agreed',
        'quantity' => $job->quantity * 2,
        'reuse_tooling' => true,
        'artwork_unchanged' => true,
    ]);
    $repeatPart = $repeatOrder->jobOrders()->with('components')->sole()->components->first();
    // fixed setup = 50 * 2 * 1 = 100, variable = 120 - 100 = 20, doubled = 100 + 40 = 140
    expect((int) $repeatPart->net_sheets)->toBe(2000)
        ->and((int) $repeatPart->waste_sheets)->toBe(140);

    // 4. CostEstimateService::recalculate() zeroes both plate and die-cut setup fees when reuse_tooling === true
    $recalcEstimate = CostEstimate::create([
        'job_type' => $source->job_type,
        'partner_id' => $this->buyer->id,
        'parent_job_order_id' => $job->id,
        'reuse_tooling' => true,
        'description' => 'Recalc reuse tooling',
        'quantity' => $source->quantity,
        'deadline' => today()->addWeek(),
        'services' => $source->services,
        'formula_version' => 'sheetfed-v2',
        'status' => 'draft',
    ]);
    $recalculated = app(CostEstimateService::class)->recalculate($recalcEstimate);
    $plateLines = $recalculated->lines->filter(fn ($line): bool => ($line->snapshot['line_type'] ?? null) === 'plate');
    $dieLines = $recalculated->lines->filter(fn ($line): bool => $line->category === 'Tooling' || ($line->snapshot['line_type'] ?? null) === 'die');

    expect($plateLines)->not->toBeEmpty()
        ->and((float) $plateLines->sum('total'))->toBe(0.0)
        ->and($dieLines)->not->toBeEmpty()
        ->and((float) $dieLines->sum('total'))->toBe(0.0);
});
