<?php

use App\Filament\Resources\JobOrders\Pages\CreateJobOrder;
use App\Filament\Resources\JobOrders\Pages\EditJobOrder;
use App\Filament\Resources\JobOrders\Pages\ViewJobOrder;
use App\Models\CostEstimate;
use App\Models\Dieline;
use App\Models\DielineImposition;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Machine;
use App\Models\Partner;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Costing\CostEstimateService;
use App\Services\Costing\EstimateArithmetic;
use App\Services\Costing\EstimatorRequestContext;
use App\Services\Costing\SheetfedCostCalculator;
use App\Services\JobOrderPrintPdf;
use App\Services\JobOrders\JobOrderCalculationService;
use App\Services\Proformas\ProformaWorkflowService;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function cartonFixtureA(int $quantity = 5000): array
{
    Setting::getSettings()->update(['vat_enabled' => true, 'vat_rate' => 15, 'currency_code' => 'ETB']);
    $warehouse = Warehouse::factory()->create(['is_default' => true]);
    $customer = Partner::factory()->create(['is_customer' => true]);

    $board = InventoryItem::factory()->create([
        'name' => 'FBB 350gsm 70x100',
        'type' => 'raw_material',
        'category' => 'board',
        'unit' => 'sheet',
        'average_cost' => 10,
        'width' => 70,
        'height' => 100,
        'gsm' => 350,
        'printable_sides' => 2,
        'grain_direction' => 'long',
        'default_waste_percent' => 0,
    ]);
    InventoryBalance::create([
        'inventory_item_id' => $board->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => 600,
    ]);

    $plate = InventoryItem::factory()->create(['type' => 'raw_material', 'category' => 'plate', 'unit' => 'piece', 'average_cost' => 5]);
    $ink = InventoryItem::factory()->create(['type' => 'raw_material', 'category' => 'ink', 'unit' => 'kg', 'average_cost' => 100, 'consumption_grams_per_m2' => 2]);
    $die = InventoryItem::factory()->create(['type' => 'raw_material', 'category' => 'die', 'unit' => 'piece', 'average_cost' => 50]);

    $press = Machine::create([
        'name' => 'Carton Press 70x50',
        'operation_type' => 'printing',
        'hourly_cost' => 100,
        'production_speed' => 1000,
        'speed_unit' => 'sheets_per_hour',
        'color_units' => 4,
        'setup_time_minutes' => 30,
        'setup_waste' => 30,
        'run_waste_percent' => 2,
        'min_sheet_width_mm' => 400,
        'min_sheet_height_mm' => 400,
        'max_sheet_width_mm' => 700,
        'max_sheet_height_mm' => 500,
        'max_print_width_mm' => 700,
        'max_print_height_mm' => 500,
        'side_margin_mm' => 0,
        'gripper_margin_mm' => 0,
        'trailing_margin_mm' => 0,
        'costing_configured' => true,
        'is_active' => true,
    ]);
    $cutter = Machine::create([
        'name' => 'Parent Cutter',
        'operation_type' => 'cutting',
        'hourly_cost' => 20,
        'production_speed' => 2000,
        'speed_unit' => 'sheets_per_hour',
        'setup_time_minutes' => 0,
        'setup_waste' => 0,
        'run_waste_percent' => 0,
        'max_sheet_width_mm' => 1000,
        'max_sheet_height_mm' => 1000,
        'costing_configured' => true,
        'is_active' => true,
    ]);
    $dieCutter = Machine::create([
        'name' => 'Die Cutter',
        'operation_type' => 'die_cutting',
        'hourly_cost' => 40,
        'production_speed' => 1000,
        'speed_unit' => 'sheets_per_hour',
        'setup_time_minutes' => 0,
        'setup_waste' => 0,
        'run_waste_percent' => 0,
        'max_sheet_width_mm' => 700,
        'max_sheet_height_mm' => 500,
        'costing_configured' => true,
        'is_active' => true,
    ]);

    $data = [
        'job_type' => 'packages',
        'partner_id' => $customer->id,
        'description' => 'Fixture A Folding Carton',
        'quantity' => $quantity,
        'services' => [
            'spec_version' => 1,
            'costing_version' => 'sheetfed-v2',
            'product' => [
                'artwork_source' => 'print_ready',
                'dieline_source' => 'new',
                'measured_blank_width_mm' => 350,
                'measured_blank_height_mm' => 250,
                'blank_dimensions_confirmed' => true,
                'requires_gluing' => false,
                'consumables_confirmed' => true,
            ],
            'components' => [[
                'role' => 'stock',
                'name' => 'Carton board',
                'material_id' => $board->id,
                'machine_id' => $press->id,
                'precut_machine_id' => $cutter->id,
                'width_mm' => 350,
                'height_mm' => 250,
                'bleed_mm' => 0,
                'gap_mm' => 0,
                'grain_axis' => 'any',
                'print_sides' => 'one',
                'front' => ['types' => ['cmyk'], 'process' => ['C', 'M', 'Y', 'K'], 'mode' => 'cmyk'],
                'front_colors' => 4,
                'back_colors' => 0,
                'ink_item_id' => $ink->id,
                'plate_item_id' => $plate->id,
                'ink_coverage_percent' => 25,
                'blank_dimensions_confirmed' => true,
                'layout_confirmed' => true,
                'material_waste_percent' => 0,
            ]],
            'finishing' => [
                ['name' => 'Die cutting', 'machine_id' => $dieCutter->id, 'basis' => 'sheets', 'component_role' => 'stock'],
            ],
            'consumables' => [
                ['name' => 'Cutting die', 'material_id' => $die->id, 'quantity_per_basis' => 1, 'basis' => 'fixed'],
            ],
            'commercial' => [
                'pricing_mode' => 'margin',
                'profit_percent' => 25,
            ],
        ],
    ];

    return compact('data', 'warehouse', 'customer', 'board', 'plate', 'ink', 'die', 'press', 'cutter', 'dieCutter');
}

it('matches Reference Fixture A sheet counts and shortages at 5,000 and 10,000 cartons', function (
    int $quantity,
    int $goodPress,
    int $grossPress,
    int $parentSheets,
    int $shortage,
): void {
    $fixture = cartonFixtureA($quantity);
    $preview = app(JobOrderCalculationService::class)->preview($fixture['data']);

    expect($preview['diagnostics'])->toBe([])
        ->and($preview['layouts'][0]['ups'])->toBe(4)
        ->and($preview['layouts'][0]['cuts_per_parent'])->toBe(2)
        ->and($preview['layouts'][0]['net_press_sheets'])->toBe($goodPress)
        ->and($preview['layouts'][0]['gross_press_sheets'])->toBe($grossPress)
        ->and($preview['layouts'][0]['parent_sheets'])->toBe($parentSheets);

    $boardAvailability = collect($preview['availability'])->firstWhere('inventory_item_id', $fixture['board']->id);
    expect((float) $boardAvailability['available'])->toBe(600.0)
        ->and((float) $boardAvailability['shortage'])->toBe((float) $shortage);
})->with([
    '5,000 cartons' => [5000, 1250, 1306, 653, 53],
    '10,000 cartons' => [10000, 2500, 2582, 1291, 691],
]);

it('agrees across estimator, direct job calculation, Apply estimate, and single-line proforma conversion', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $fixture = cartonFixtureA(5000);
    $calc = app(JobOrderCalculationService::class);
    $estimateService = app(CostEstimateService::class);

    $directPreview = $calc->preview($fixture['data']);
    $estimate = $estimateService->finalize(CostEstimate::factory()->create($fixture['data']));

    $manualDraft = JobOrder::factory()->create([
        'job_type' => 'packages',
        'partner_id' => $fixture['customer']->id,
        'quantity' => 5000,
        'status' => 'draft',
        'uses_production_ticket' => true,
        'paper' => [],
        'deliverables' => [],
        'subtotal' => 0,
        'tax_amount' => 0,
        'total' => 0,
    ]);
    $appliedJob = $calc->applyEstimateToDraft($manualDraft, $estimate);

    $proforma = $estimateService->createProforma($estimate, ['partner_id' => $fixture['customer']->id]);
    $proforma->update(['status' => 'approved']);
    $proformaJob = app(ProformaWorkflowService::class)->createJobOrders($proforma)->sole();

    $expectedNet = (float) $directPreview['subtotal'];
    $expectedTax = (float) $directPreview['tax_amount'];
    $expectedTotal = (float) $directPreview['total'];

    expect((float) $estimate->tax_amount)->toBe($expectedTax)
        ->and((float) $estimate->total)->toBe($expectedTotal)
        ->and((float) $appliedJob->subtotal)->toBe($expectedNet)
        ->and((float) $appliedJob->tax_amount)->toBe($expectedTax)
        ->and((float) $appliedJob->total)->toBe($expectedTotal)
        ->and((float) $proformaJob->subtotal)->toBe($expectedNet)
        ->and((float) $proformaJob->tax_amount)->toBe($expectedTax)
        ->and((float) $proformaJob->total)->toBe($expectedTotal)
        ->and($appliedJob->estimated_production_costs)->toBe($proformaJob->estimated_production_costs)
        ->and($appliedJob->paper[0]['inventory_item_id'])->toBe($proformaJob->paper[0]['inventory_item_id'])
        ->and((float) $appliedJob->paper[0]['required_quantity'])->toBe((float) $proformaJob->paper[0]['required_quantity'])
        ->and($appliedJob->machine_plan)->toHaveCount(count($proformaJob->machine_plan))
        ->and($proformaJob->size)->toBeNull()
        ->and($proformaJob->deliverables)->not->toBeEmpty();
});

it('keeps valid sheet counts visible when ink rate is missing', function (): void {
    $fixture = cartonFixtureA(5000);
    $fixture['ink']->update(['average_cost' => 0]);

    $preview = app(JobOrderCalculationService::class)->preview($fixture['data']);

    expect($preview['is_complete'])->toBeFalse()
        ->and(implode(' ', $preview['diagnostics']))->toContain('average cost is missing')
        ->and($preview['layouts'][0]['parent_sheets'])->toBe(653)
        ->and($preview['layouts'][0]['gross_press_sheets'])->toBe(1306)
        ->and((float) $preview['total'])->toBe(0.0);
});

it('calculates margin, markup, agreed net total, pending margin, and negative margin accurately', function (): void {
    expect(EstimateArithmetic::sellingPrice(750, 25, 'margin'))->toBe(1000.0)
        ->and(EstimateArithmetic::sellingPrice(750, 25, 'markup'))->toBe(937.50)
        ->and(EstimateArithmetic::marginPercent(750, 900))->toBe(16.67);

    $fixture = cartonFixtureA(5000);
    $fixture['ink']->update(['average_cost' => 0]);
    $fixture['data']['services']['commercial'] = [
        'pricing_mode' => 'agreed',
        'agreed_net_total' => 900,
    ];

    $preview = app(JobOrderCalculationService::class)->preview($fixture['data']);
    expect($preview['is_complete'])->toBeFalse()
        ->and((float) $preview['subtotal'])->toBe(900.0)
        ->and((float) $preview['total'])->toBe(1035.0)
        ->and($preview['commercial']['margin_pending'])->toBeTrue()
        ->and($preview['commercial']['margin_percent'])->toBeNull();

    $fixture['ink']->update(['average_cost' => 100]);
    $fixture['data']['services']['commercial'] = [
        'pricing_mode' => 'agreed',
        'agreed_net_total' => 100,
    ];
    $negativePreview = app(JobOrderCalculationService::class)->preview($fixture['data']);
    expect($negativePreview['commercial']['negative_margin'])->toBeTrue()
        ->and(implode(' ', $negativePreview['warnings']))->toContain('negative margin');
});

it('excludes unauthorized warehouses and strips financial details for unauthorized roles', function (): void {
    $fixture = cartonFixtureA(5000);
    $unauthorizedWarehouse = Warehouse::factory()->create(['is_default' => false]);
    InventoryBalance::create([
        'inventory_item_id' => $fixture['board']->id,
        'warehouse_id' => $unauthorizedWarehouse->id,
        'quantity_on_hand' => 1000,
    ]);

    $warehouseUser = User::factory()->create(['role' => UserRole::Warehouse]);
    $warehouseUser->warehouses()->attach($fixture['warehouse']);
    $this->actingAs($warehouseUser);

    $preview = app(JobOrderCalculationService::class)->preview($fixture['data']);
    $board = collect($preview['availability'])->firstWhere('inventory_item_id', $fixture['board']->id);
    $item = app(EstimatorRequestContext::class)->item($fixture['board']->id);
    expect((float) $item->inventory_balances_sum_quantity_on_hand)->toBe(600.0)
        ->and((float) $board['available'])->toBe(600.0)
        ->and((float) $board['shortage'])->toBe(53.0);

    $projected = app(JobOrderCalculationService::class)->projectForRole($preview, canSeeMoney: false);
    expect($projected)->not->toHaveKeys(['estimated_production_costs', 'subtotal', 'tax_amount', 'total', 'commercial', 'result'])
        ->and($projected['machine_plan'][0])->not->toHaveKeys(['hourly_rate', 'total']);
});

it('revokes layout confirmation when board stock changes and preserves source_estimate_id on quantity changes', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $fixture = cartonFixtureA(5000);
    $secondBoard = InventoryItem::factory()->create(['type' => 'raw_material', 'category' => 'board', 'unit' => 'sheet', 'width' => 70, 'height' => 100, 'gsm' => 300, 'printable_sides' => 2]);
    $estimate = CostEstimate::factory()->create([...$fixture['data'], 'status' => 'finalized', 'finalized_at' => now()]);

    $job = JobOrder::factory()->create([
        'job_type' => 'packages',
        'partner_id' => $fixture['customer']->id,
        'quantity' => 5000,
        'status' => 'draft',
        'uses_production_ticket' => true,
        'cost_estimate_id' => $estimate->id,
        'source_estimate_id' => $estimate->id,
        'services' => $fixture['data']['services'],
    ]);

    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->assertFormSet(['services.components.0.layout_confirmed' => true])
        ->set('data.services.components.0.material_id', $secondBoard->id)
        ->assertFormSet(['services.components.0.layout_confirmed' => false]);

    $job->update(['quantity' => 10000]);
    expect($job->fresh()->source_estimate_id)->toBe($estimate->id);
});

it('blocks overwriting accepted jobs and requires explicit conflict override for mismatched estimates', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $fixture = cartonFixtureA(5000);
    $estimate = app(CostEstimateService::class)->finalize(CostEstimate::factory()->create($fixture['data']));
    $calc = app(JobOrderCalculationService::class);

    $mismatchJob = JobOrder::factory()->create([
        'job_type' => 'packages',
        'partner_id' => $fixture['customer']->id,
        'quantity' => 2000,
        'status' => 'draft',
        'uses_production_ticket' => true,
    ]);
    expect(fn () => $calc->applyEstimateToDraft($mismatchJob, $estimate))
        ->toThrow(ValidationException::class, 'Quantity differs');

    expect(fn () => $calc->applyEstimateToDraft($mismatchJob, $estimate, ['allow_conflict' => true]))
        ->toThrow(ValidationException::class, 'Quantity differs');
    expect($mismatchJob->fresh()->cost_estimate_id)->toBeNull();

    $lockedJob = JobOrder::factory()->create([
        'job_type' => 'packages',
        'partner_id' => $fixture['customer']->id,
        'quantity' => 5000,
        'status' => 'draft',
        'uses_production_ticket' => true,
    ]);
    $lockedJob->updateQuietly(['status' => 'production']);
    expect(fn () => $calc->applyEstimateToDraft($lockedJob, $estimate))
        ->toThrow(ValidationException::class, 'cannot be overwritten');
});

it('prefills a carton draft when starting from a completed dieline imposition', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Operations]));
    $customer = Partner::factory()->create(['is_customer' => true]);
    $dieline = Dieline::factory()->create(['name' => 'Soap Carton']);
    $imposition = DielineImposition::factory()->create([
        'dieline_id' => $dieline->id,
        'name' => 'Soap Carton 4-up',
        'status' => 'completed',
        'copies' => 4,
        'paper_width' => 700,
        'paper_height' => 500,
        'source_geometry' => ['bounds' => ['width' => 300, 'height' => 200]],
    ]);

    Livewire::withQueryParams([
        'dieline_imposition_id' => $imposition->id,
        'partner_id' => $customer->id,
        'quantity' => 2500,
    ])->test(CreateJobOrder::class)
        ->assertFormSet([
            'job_type' => 'packages',
            'name' => 'Soap Carton',
            'partner_id' => $customer->id,
            'quantity' => 2500,
            'size' => '160 x 50 x 90 mm',
            'services.components.0.dieline_imposition_id' => $imposition->id,
            'services.components.0.blank_dimensions_confirmed' => true,
        ]);
});

it('saves and refreshes direct carton demand without an apply action', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $fixture = cartonFixtureA();
    $boardId = $fixture['board']->id;
    Livewire::test(CreateJobOrder::class)
        ->fillForm(['name' => 'Coffee carton', 'production_due_date' => today()->addWeek()->toDateString(),
            'partner_id' => $fixture['customer']->id, 'quantity' => 5000])
        ->assertSee('Confirm the sheet layout')->assertDontSee('Missing costing inputs')
        ->assertActionVisible('reviewEstimate')->call('reviewEstimate')
        ->fillForm(['services' => $fixture['data']['services']])
        ->call('useEstimateInputs')->assertHasNoFormErrors()
        ->assertDontSee('Subtotal')->assertSee('653 parent sheets')
        ->call('create')->assertHasNoFormErrors();
    $job = JobOrder::query()->sole();
    $check = function (int $sheets, int $short) use ($job, $boardId): void {
        $job->refresh();
        $row = collect($job->paper)->firstWhere('inventory_item_id', $boardId);
        expect((int) ($row['required_quantity'] ?? 0))->toBe($sheets)
            ->and((int) $row['reserve_quantity'])->toBe(0)
            ->and((int) $job->calculation_snapshot['layouts'][0]['parent_sheets'])->toBe($sheets)
            ->and((int) collect($job->materialsSummaryFor())->firstWhere('inventory_item_id', $boardId)['shortage'])->toBe($short);
        $ticket = app(JobOrderPrintPdf::class)->dataFor($job);
        expect(implode(' ', $ticket['services']))->toContain('4 pieces per press sheet')
            ->and((int) collect($ticket['tasks'][0]['materials'])->firstWhere('material_name', 'FBB 350gsm 70x100')['required_quantity'])->toBe($sheets);
    };
    $check(653, 53);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->set('data.quantity', 10000)->call('save')->assertHasNoFormErrors();
    $check(1291, 691);
    $fixture['board']->update(['height' => 99]);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])->call('save')->assertHasNoFormErrors();
    expect($job->refresh()->paper)->toBe([])->and($job->machine_plan)->toBe([])
        ->and(implode(' ', $job->calculation_snapshot['diagnostics']))->toContain('dimensions changed');
});

it('retains an agreed unit price through a cancelled review and a completed layout', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $fixture = cartonFixtureA();
    Livewire::test(CreateJobOrder::class)->fillForm([
        'partner_id' => $fixture['customer']->id, 'name' => 'Custom carton', 'quantity' => 5000, 'unit_price' => 8,
    ])->assertSee('Confirm the sheet layout')->call('create')->assertHasNoFormErrors();
    $job = JobOrder::sole();
    expect($job->paper)->toBe([])->and($job->machine_plan)->toBe([])
        ->and($job->calculation_snapshot['commercial']['margin_pending'])->toBeTrue()
        ->and((float) $job->subtotal)->toBe(40000.0)->and((float) $job->tax_amount)->toBe(6000.0)
        ->and((float) $job->total)->toBe(46000.0)->and($job->productionReleaseIssues())->not->toBeEmpty();
    $page = Livewire::test(EditJobOrder::class, ['record' => $job->id])->set('data.instructions', 'Keep this note')
        ->call('reviewEstimate')->assertSet('data.quantity', 5000)->assertSet('data.description', 'Custom carton')
        ->assertSet('data.services.commercial.agreed_unit_price', 8)
        ->set('data.services.product.requires_gluing', false);
    expect(collect($page->get('data.services.finishing'))->pluck('name')->all())->toBe(['Die cutting'])
        ->and(collect($page->get('data.services.consumables'))->pluck('name')->all())->toBe(['Cutting die']);
    $page->set('data.quantity', 6)->call('cancelEstimate')->assertSet('data.instructions', 'Keep this note')
        ->assertSet('data.quantity', 5000)->call('reviewEstimate');
    $technical = $fixture['data']['services'];
    unset($technical['commercial']);
    $page->fillForm(['services' => [...$technical, 'commercial' => $page->get('data.services.commercial')]])
        ->call('useEstimateInputs')->assertHasNoFormErrors()->call('save')->assertHasNoFormErrors();
    $job->refresh();
    expect((float) $job->total)->toBe(46000.0)->and($job->instructions)->toBe('Keep this note')
        ->and($job->calculation_snapshot['diagnostics'])->toBe([])
        ->and((float) $job->calculation_snapshot['commercial']['net_sell'])->toBe(40000.0)
        ->and($job->calculation_snapshot['commercial']['margin_pending'])->toBeFalse()
        ->and($job->calculation_snapshot['commercial']['margin_percent'])->toEqual(EstimateArithmetic::marginPercent($job->calculation_snapshot['commercial']['production_cost'], 40000));
});

it('previews a repeat without writing and reprices at current rates in one save', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $fixture = cartonFixtureA();
    $source = JobOrder::factory()->create([...collect($fixture['data'])->except('description')->all(),
        'name' => 'Coffee carton', 'status' => 'completed', 'subtotal' => 40000, 'uses_production_ticket' => true,
        'paper' => [['inventory_item_id' => $fixture['board']->id, 'required_quantity' => 653]],
        'machine_plan' => [['machine_id' => 999]], 'calculation_snapshot' => ['old' => true],
    ]);
    $source->updateQuietly(['cost_reviewed_at' => now(), 'cost_reviewed_by' => auth()->id()]);
    $open = fn () => Livewire::withQueryParams(['reorder' => $source->id])->test(CreateJobOrder::class);
    $open()->assertSee($source->job_order_number)->assertSee('653 parent sheets')->assertSet('data.unit_price', null);
    $open()->set('data.services.components.0.front.mode', 'black')
        ->assertSee('Confirm the production setup')->assertDontSee('Missing costing inputs')
        ->assertSet('data.services.product.consumables_confirmed', false);
    expect(JobOrder::count())->toBe(1);
    $fixture['press']->update(['hourly_cost' => 200]);
    $expected = app(JobOrderCalculationService::class)->preview([...$fixture['data'], 'quantity' => 10000]);
    $open()->set('data.quantity', 10000)->set('data.production_due_date', today()->addWeek()->toDateString())
        ->assertSee('1,291 parent sheets')->assertSee('691 short')->call('create')->assertHasNoFormErrors();
    $repeat = JobOrder::where('status', 'draft')->sole();
    expect(JobOrder::count())->toBe(2)->and($repeat->services['product']['repeat_of'])->toBe($source->id)
        ->and($repeat->cost_reviewed_at)->toBeNull()->and($repeat->cost_reviewed_by)->toBeNull()
        ->and($repeat->machine_plan)->not->toBe($source->machine_plan)->and($repeat->calculation_snapshot)->not->toHaveKey('old')
        ->and((float) $repeat->estimated_production_costs['press'])->toBe((float) $expected['estimated_production_costs']['press'])
        ->and((int) collect($repeat->paper)->firstWhere('inventory_item_id', $fixture['board']->id)['required_quantity'])->toBe(1291);
});

it('applies the same frozen estimate from both controls and forks only the changed run', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $fixture = cartonFixtureA();
    $fixture['data']['services']['commercial']['discount_percent'] = 10;
    $estimate = app(CostEstimateService::class)->finalize(CostEstimate::factory()->create($fixture['data']));
    $brief = ['name' => 'Coffee carton', 'partner_id' => $fixture['customer']->id, 'quantity' => 5000];
    Livewire::test(CreateJobOrder::class)->fillForm($brief)->set('data.cost_estimate_id', $estimate->id)
        ->call('create')->assertHasNoFormErrors();
    $linked = JobOrder::sole();
    Livewire::test(CreateJobOrder::class)->fillForm($brief)->call('create')->assertHasNoFormErrors();
    $second = JobOrder::latest('id')->first();
    Livewire::test(ViewJobOrder::class, ['record' => $second->id])
        ->callAction('link_cost_estimate', ['cost_estimate_id' => $estimate->id])->assertHasNoFormErrors();
    $second->refresh();
    expect($linked->cost_estimate_id)->toBe($estimate->id)->and($second->cost_estimate_id)->toBe($estimate->id)
        ->and($linked->paper)->toBe($second->paper)->and($linked->size)->toBe($second->size)
        ->and($linked->machine_plan)->toBe($second->machine_plan)->and($linked->total)->toBe($second->total)
        ->and($linked->calculation_snapshot['commercial'])->toBe($second->calculation_snapshot['commercial']);
    Livewire::test(EditJobOrder::class, ['record' => $linked->id])->set('data.quantity', 10000)
        ->call('save')->assertHasNoFormErrors();
    expect($linked->refresh()->cost_estimate_id)->toBeNull()->and($linked->source_estimate_id)->toBe($estimate->id)
        ->and($linked->calculation_snapshot['quantity'])->toBe(10000)
        ->and($linked->calculation_snapshot['layouts'][0]['parent_sheets'])->toBe(1291);
    Livewire::test(CreateJobOrder::class)->fillForm($brief)->set('data.cost_estimate_id', $estimate->id)
        ->set('data.quantity', 10000)->assertSet('data.cost_estimate_id', null)
        ->assertSee('1,291 parent sheets')->call('create')->assertHasNoFormErrors();
    $fork = JobOrder::latest('id')->firstOrFail();
    expect($fork->cost_estimate_id)->toBeNull()->and($fork->source_estimate_id)->toBe($estimate->id)
        ->and($fork->calculation_snapshot['layouts'][0]['parent_sheets'])->toBe(1291);
    $offer = app(CostEstimateService::class)->createProforma($estimate, ['partner_id' => $fixture['customer']->id]);
    $offer->update(['status' => 'approved']);
    $quoted = app(ProformaWorkflowService::class)->createJobOrders($offer, today()->addDay()->toDateString())->sole();
    expect((float) $quoted->subtotal)->toBe((float) $second->subtotal)->and((float) $quoted->total)->toBe((float) $second->total);
    $frozen = $quoted->only(['subtotal', 'tax_amount', 'total', 'paper', 'calculation_snapshot']);
    Livewire::test(EditJobOrder::class, ['record' => $quoted->id])->set('data.unit_price', 0)->set('data.remarks', 'Deliver Friday')
        ->call('save')->assertHasNoFormErrors();
    expect($quoted->refresh()->only(array_keys($frozen)))->toBe($frozen)->and($quoted->remarks)->toBe('Deliver Friday');
});

it('keeps reserves, manual extras and valid sheets with missing rates, then withdraws an invalid layout', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $fixture = cartonFixtureA();
    $board = $fixture['board'];
    $extra = InventoryItem::factory()->create(['type' => 'raw_material']);
    $calc = app(JobOrderCalculationService::class);
    $snapshot = $calc->preview($fixture['data']);
    $job = JobOrder::factory()->create([...collect($fixture['data'])->except('description')->all(),
        'status' => 'draft', 'uses_production_ticket' => true, 'production_due_date' => today()->addWeek(),
        'paper' => [['inventory_item_id' => $board->id, 'required_quantity' => 653, 'reserve_quantity' => 5, 'source' => 'calculation'],
            ['inventory_item_id' => $extra->id, 'required_quantity' => 10, 'reserve_quantity' => 1]],
        'calculation_snapshot' => $snapshot['calculation_snapshot'], 'estimated_production_costs' => $snapshot['estimated_production_costs'],
    ]);
    $fixture['ink']->update(['average_cost' => 0]);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])->set('data.quantity', 10000)
        ->call('save')->assertHasNoFormErrors();
    $paper = collect($job->refresh()->paper)->keyBy('inventory_item_id');
    expect((int) $paper[$board->id]['required_quantity'])->toBe(1291)
        ->and((int) $paper[$board->id]['reserve_quantity'])->toBe(5)
        ->and((int) $paper[$extra->id]['required_quantity'])->toBe(10)
        ->and($job->estimated_production_costs)->toBeNull()
        ->and($job->calculation_snapshot['commercial']['price_pending'])->toBeTrue();
    $newBoard = $board->replicate();
    $newBoard->sku = 'REPLACEMENT';
    $newBoard->save();
    Livewire::test(EditJobOrder::class, ['record' => $job->id])->set('data.services.components.0.material_id', $newBoard->id)
        ->call('save')->assertHasNoFormErrors();
    $paper = collect($job->refresh()->paper);
    expect($paper->where('source', 'calculation'))->toBeEmpty()->and($job->machine_plan)->toBe([])
        ->and($paper->sum('required_quantity'))->toEqual(10)->and($paper->sum('reserve_quantity'))->toEqual(6)
        ->and($job->calculation_snapshot['layout_verified'])->toBeFalse();
    expect(fn () => $calc->reconcilePaper([['inventory_item_id' => $board->id, 'required_quantity' => 123]], $snapshot['paper']))
        ->toThrow(ValidationException::class, 'older manual requirement');
});

it('does not expose or accept commercial fields without money visibility', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $fixture = cartonFixtureA();
    $this->actingAs(User::factory()->create(['role' => UserRole::Operations, 'permission_overrides' => ['data-visibility' => ['money' => 'deny']]]));
    Livewire::test(CreateJobOrder::class)->assertFormFieldDoesNotExist('unit_price')->assertDontSee('Review estimate')
        ->fillForm(['name' => 'No pricing', 'quantity' => 100, 'partner_id' => $fixture['customer']->id])
        ->set('data.unit_price', 999)->set('data.subtotal', 999)->call('create')->assertHasNoFormErrors();
    $job = JobOrder::sole();
    expect((float) $job->total)->toBe(0.0);
    $job->updateQuietly(['services' => $fixture['data']['services'], 'subtotal' => 999, 'total' => 1148.85]);
    $page = Livewire::test(EditJobOrder::class, ['record' => $job->id]);
    expect($page->get('data'))->not->toHaveKeys(['subtotal', 'total', 'estimated_production_costs', 'calculation_snapshot', 'machine_plan'])
        ->and($page->get('data.services'))->not->toHaveKey('commercial');
    $page->set('data.unit_price', 888)->call('save')->assertHasNoFormErrors();
    expect((float) $job->refresh()->subtotal)->toBe(999.0);
});

it('compares full costs across presses and preserves an intentional zero price', function (): void {
    $fixture = cartonFixtureA();
    $higher = $fixture['press']->replicate();
    $higher->name = 'Higher rate press';
    $higher->hourly_cost = 500;
    $higher->save();
    $options = app(SheetfedCostCalculator::class)->cartonOptions($fixture['data']);
    expect($options[0]['machine_id'])->toBe($fixture['press']->id)
        ->and(collect($options)->pluck('machine_id')->unique())->toHaveCount(2)
        ->and($options[0]['cost'])->toBeLessThan(collect($options)->firstWhere('machine_id', $higher->id)['cost']);
    $fixture['data']['services']['commercial'] = ['pricing_mode' => 'agreed', 'agreed_unit_price' => 0];
    $preview = app(JobOrderCalculationService::class)->preview($fixture['data']);
    expect($preview['commercial']['price_pending'])->toBeFalse()->and($preview['commercial']['negative_margin'])->toBeTrue();
});
