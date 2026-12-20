<?php

use App\Filament\Resources\JobOrders\Pages\CreateJobOrder;
use App\Filament\Resources\JobOrders\Pages\EditJobOrder;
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
        ->and($proformaJob->size)->toBe('350 x 250 mm')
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
    expect((float) $board['available'])->toBe(600.0)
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

    $calc->applyEstimateToDraft($mismatchJob, $estimate, ['allow_conflict' => true]);
    expect($mismatchJob->fresh()->cost_estimate_id)->toBe($estimate->id);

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
