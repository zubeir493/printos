<?php

use App\Filament\Resources\Dispatches\Pages\CreateDispatch;
use App\Filament\Resources\Dispatches\Pages\ViewDispatch;
use App\Filament\Resources\SalesOrders\Pages\ViewSalesOrder;
use App\Filament\Widgets\TrialBalanceDifferenceWidget;
use App\Models\CostEstimate;
use App\Models\Dispatch;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Machine;
use App\Models\Partner;
use App\Models\ProductionPlan;
use App\Models\ProductionPlanItem;
use App\Models\ProductionPlanMachine;
use App\Models\ProductionReport;
use App\Models\ProductionReportMachine;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\SalesOrders\JobProfitabilityService;
use App\Support\DispatchPaymentGate;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('warns about unpaid balance on dispatch without exposing prices to storekeepers', function (): void {
    $warehouse = Warehouse::factory()->create();
    $partner = Partner::factory()->create(['is_customer' => true]);
    $order = SalesOrder::create([
        'partner_id' => $partner->id,
        'order_date' => today(),
        'payment_mode' => 'credit',
        'status' => 'ready',
        'subtotal' => 5000,
        'tax_amount' => 750,
        'total' => 5750,
    ]);
    $job = JobOrder::factory()->create([
        'partner_id' => $partner->id,
        'sales_order_id' => $order->id,
        'quantity' => 1000,
        'status' => 'ready_for_dispatch',
    ]);
    $dispatch = Dispatch::create([
        'job_order_id' => $job->id,
        'warehouse_id' => $warehouse->id,
        'delivery_date' => today(),
        'status' => 'pending',
    ]);
    $dispatch->dispatchItems()->create(['job_order_id' => $job->id, 'quantity' => 400]);

    // Admin sees exact balance due
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin);
    $adminGate = DispatchPaymentGate::forJobOrder($job);
    expect($adminGate)->not->toBeNull()
        ->and($adminGate['is_authorized'])->toBeTrue()
        ->and($adminGate['balance'])->toBe(5750.0);

    Livewire::test(ViewDispatch::class, ['record' => $dispatch->id])
        ->assertSee('Unpaid Balance Warning')
        ->assertSee('5,750.00')
        ->assertSee('400 / 1,000');

    Livewire::test(CreateDispatch::class)
        ->set('data.job_order_id', $job->id)
        ->assertSee('Unpaid Balance Warning')
        ->assertSee('5,750.00');

    // Warehouse user only sees generic finance clearance hold (zero amounts!)
    $storekeeper = User::factory()->create(['role' => UserRole::Warehouse]);
    $storekeeper->warehouses()->attach($warehouse->id);
    $this->actingAs($storekeeper);
    $keeperGate = DispatchPaymentGate::forJobOrder($job);
    expect($keeperGate)->not->toBeNull()
        ->and($keeperGate['is_authorized'])->toBeFalse()
        ->and($keeperGate['balance'])->toBeNull();

    Livewire::test(ViewDispatch::class, ['record' => $dispatch->id])
        ->assertSee('Finance clearance required before releasing goods.')
        ->assertDontSee('5,750.00');

    // Once marked paid, warning disappears
    $order->forceFill(['payment_status' => 'paid'])->saveQuietly();
    $this->actingAs($admin);
    expect(DispatchPaymentGate::forJobOrder($job))->toBeNull();
});

it('calculates profitability for estimated and direct orders and restricts visibility to owner and finance', function (): void {
    $warehouse = Warehouse::factory()->create();
    $partner = Partner::factory()->create(['is_customer' => true]);
    $paper = InventoryItem::factory()->create(['average_cost' => 10, 'category' => 'paper']);
    $machine = Machine::create([
        'name' => 'Heidelberg 4C',
        'code' => 'H4C',
        'operation_type' => 'printing',
        'hourly_cost' => 100,
        'electricity_cost' => 20,
        'production_speed' => 3000,
        'is_active' => true,
    ]);

    $estimate = CostEstimate::factory()->create([
        'partner_id' => $partner->id,
        'quantity' => 1000,
        'subtotal' => 2000,
        'overhead_amount' => 200,
        'tax_amount' => 450,
        'total' => 3450,
        'status' => 'converted',
    ]);

    $order = SalesOrder::create([
        'partner_id' => $partner->id,
        'order_date' => today(),
        'payment_mode' => 'credit',
        'status' => 'in_production',
        'subtotal' => 3000,
        'tax_amount' => 450,
        'total' => 3450,
    ]);
    $order->salesOrderItems()->create([
        'cost_estimate_id' => $estimate->id,
        'description' => 'Brochure',
        'quantity' => 1000,
        'unit_price' => 3,
    ]);
    $job = JobOrder::factory()->create([
        'partner_id' => $partner->id,
        'sales_order_id' => $order->id,
        'cost_estimate_id' => $estimate->id,
        'quantity' => 1000,
        'status' => 'production',
    ]);

    // Bypass Observer overriding total from estimate for clean arithmetic test
    $order->updateQuietly(['subtotal' => 3000, 'tax_amount' => 450, 'total' => 3450]);

    // Seed opening stock then issue paper movement: 100 sheets * 10 = 1000
    InventoryBalance::create([
        'inventory_item_id' => $paper->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => 100,
    ]);
    StockMovement::create([
        'inventory_item_id' => $paper->id,
        'warehouse_id' => $warehouse->id,
        'type' => 'consumption',
        'reference_type' => JobOrder::class,
        'reference_id' => $job->id,
        'quantity' => -100,
        'unit_cost' => 10,
        'total_cost' => -1000,
        'movement_date' => today(),
    ]);

    $plan = ProductionPlan::create(['week_start' => today(), 'week_end' => today()->addDays(6), 'status' => 'approved']);
    $pm = ProductionPlanMachine::create(['production_plan_id' => $plan->id, 'machine_id' => $machine->id]);
    $planItem = ProductionPlanItem::create([
        'production_plan_machine_id' => $pm->id,
        'job_order_id' => $job->id,
        'planned_quantity' => 500,
        'planned_waste_sheets' => 20,
        'planned_plates' => 4,
        'planned_rounds' => 1,
        'planned_minutes' => 120,
    ]);
    $report = ProductionReport::create(['production_plan_id' => $plan->id, 'status' => 'submitted']);
    $rm = ProductionReportMachine::create(['production_report_id' => $report->id, 'production_plan_machine_id' => $pm->id]);
    $rm->items()->create([
        'production_plan_item_id' => $planItem->id,
        'date' => today(),
        'actual_quantity' => 500,
        'actual_waste_sheets' => 20,
        'plates_used' => 4,
        'rounds' => 1,
        'actual_minutes' => 150, // 2.5h * 120 = 300
        'is_completed' => true,
    ]);

    $profitability = app(JobProfitabilityService::class)->forSalesOrder($order->fresh());

    expect($profitability['is_direct_order'])->toBeFalse()
        ->and($profitability['agreed_revenue'])->toBe(3000.0)
        ->and($profitability['estimated_cost'])->toBe(2200.0)
        ->and($profitability['actual_material_cost'])->toBe(1000.0)
        ->and($profitability['actual_machine_cost'])->toBe(300.0)
        ->and($profitability['actual_cost'])->toBe(1300.0)
        ->and($profitability['actual_gross_margin'])->toBe(1700.0)
        ->and($profitability['variance_vs_estimate'])->toBe(-900.0);

    // Owner/Admin sees Profitability section
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    Livewire::test(ViewSalesOrder::class, ['record' => $order->id])
        ->assertSee('Profitability')
        ->assertSee('1,700.00');

    // Sales role cannot see Profitability section
    $this->actingAs(User::factory()->create(['role' => UserRole::Sales]));
    Livewire::test(ViewSalesOrder::class, ['record' => $order->id])
        ->assertDontSee('Actual Gross Margin')
        ->assertDontSee('Estimated Cost');

    // Direct Order with no CostEstimate shows "— (Direct Order)"
    $directOrder = SalesOrder::create([
        'partner_id' => $partner->id,
        'order_date' => today(),
        'payment_mode' => 'credit',
        'status' => 'confirmed',
        'subtotal' => 2500,
        'tax_amount' => 375,
        'total' => 2875,
    ]);
    $direct = app(JobProfitabilityService::class)->forSalesOrder($directOrder);
    expect($direct['is_direct_order'])->toBeTrue()
        ->and($direct['estimated_cost'])->toBeNull()
        ->and($direct['variance_vs_estimate'])->toBeNull();

    $this->actingAs(User::factory()->create(['role' => UserRole::Finance]));
    Livewire::test(ViewSalesOrder::class, ['record' => $directOrder->id])
        ->assertSee('— (Direct Order)');
});

it('computes extra waste cost with component inventory items under strict mode and renders trial balance widget', function (): void {
    $partner = Partner::factory()->create(['is_customer' => true]);
    $paper = InventoryItem::factory()->create(['category' => 'paper', 'average_cost' => 15.0]);
    $machine = Machine::create([
        'name' => 'Strict Press',
        'code' => 'SP1',
        'operation_type' => 'printing',
        'hourly_cost' => 100,
        'electricity_cost' => 0,
        'is_active' => true,
    ]);
    $order = SalesOrder::create([
        'partner_id' => $partner->id,
        'order_date' => today(),
        'payment_mode' => 'credit',
        'status' => 'in_production',
        'subtotal' => 2000,
        'tax_amount' => 0,
        'total' => 2000,
    ]);
    $job = JobOrder::factory()->create([
        'partner_id' => $partner->id,
        'sales_order_id' => $order->id,
        'quantity' => 500,
        'status' => 'production',
    ]);
    $job->components()->delete();
    $component = $job->components()->create([
        'name' => 'Cover',
        'sort' => 1,
        'inventory_item_id' => $paper->id,
        'net_sheets' => 500,
    ]);

    $plan = ProductionPlan::create(['week_start' => today(), 'week_end' => today()->addDays(6), 'status' => 'approved']);
    $pm = ProductionPlanMachine::create(['production_plan_id' => $plan->id, 'machine_id' => $machine->id]);
    $planItem = ProductionPlanItem::create([
        'production_plan_machine_id' => $pm->id,
        'job_order_id' => $job->id,
        'job_order_component_id' => $component->id,
        'planned_quantity' => 500,
        'planned_waste_sheets' => 20,
        'planned_plates' => 4,
        'planned_rounds' => 1,
        'planned_minutes' => 60,
    ]);
    $report = ProductionReport::create(['production_plan_id' => $plan->id, 'status' => 'submitted']);
    $rm = ProductionReportMachine::create(['production_report_id' => $report->id, 'production_plan_machine_id' => $pm->id]);
    $rm->items()->create([
        'production_plan_item_id' => $planItem->id,
        'date' => today(),
        'actual_quantity' => 500,
        'actual_waste_sheets' => 30,
        'plates_used' => 4,
        'rounds' => 1,
        'actual_minutes' => 60,
        'is_completed' => true,
    ]);

    $wasStrict = Model::preventsLazyLoading();
    Model::shouldBeStrict();

    try {
        $result = app(JobProfitabilityService::class)->forSalesOrder($order->fresh());
        expect($result['actual_extra_cost'])->toBe(150.0);

        Livewire::test(TrialBalanceDifferenceWidget::class)
            ->assertOk()
            ->assertSee('Trial Balance Difference');
    } finally {
        Model::shouldBeStrict($wasStrict);
    }
});
