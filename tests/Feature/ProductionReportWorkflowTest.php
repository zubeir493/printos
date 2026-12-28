<?php

use App\Filament\Resources\Machines\Widgets\MachinePerformanceWidget;
use App\Filament\Resources\ProductionPlans\Pages\ListProductionPlans;
use App\Filament\Resources\ProductionPlans\Pages\ViewProductionPlan;
use App\Filament\Resources\ProductionPlans\ProductionPlanResource;
use App\Filament\Resources\ProductionReports\Pages\EditProductionReport;
use App\Filament\Resources\ProductionReports\Pages\ListProductionReports;
use App\Filament\Resources\ProductionReports\Pages\ViewProductionReport;
use App\Filament\Resources\ProductionReports\ProductionReportResource;
use App\Models\JobOrder;
use App\Models\Machine;
use App\Models\Partner;
use App\Models\ProductionPlan;
use App\Models\ProductionPlanItem;
use App\Models\ProductionPlanMachine;
use App\Models\ProductionReport;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Production\ProductionReportWorkflowService;
use App\UserRole;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
});

function seedWeeklyPlanFixture(): array
{
    $partner = Partner::factory()->create(['is_customer' => true]);
    $order = SalesOrder::create([
        'partner_id' => $partner->id,
        'order_date' => today(),
        'payment_mode' => 'credit',
        'status' => 'in_production',
        'subtotal' => 10000,
        'tax_amount' => 1500,
        'total' => 11500,
    ]);

    $press4C = Machine::create([
        'name' => 'Press 4C',
        'code' => 'P4C',
        'operation_type' => 'printing',
        'color_units' => 4,
        'hourly_cost' => 100,
        'electricity_cost' => 20,
        'production_speed' => 3000,
        'weekly_capacity_minutes' => 2640,
        'is_active' => true,
    ]);
    $press2C = Machine::create([
        'name' => 'Press 2C',
        'code' => 'P2C',
        'operation_type' => 'printing',
        'color_units' => 2,
        'hourly_cost' => 80,
        'electricity_cost' => 10,
        'production_speed' => 2500,
        'weekly_capacity_minutes' => 2640,
        'is_active' => true,
    ]);

    $book = JobOrder::factory()->create([
        'partner_id' => $partner->id,
        'sales_order_id' => $order->id,
        'name' => 'Handbook',
        'job_type' => 'books',
        'quantity' => 1000,
        'status' => 'production',
    ]);
    $book->components()->delete();
    $cover = $book->components()->create(['name' => 'Cover', 'sort' => 1, 'net_sheets' => 500, 'colors_front' => 4]);
    $text = $book->components()->create(['name' => 'Inner Text', 'sort' => 2, 'net_sheets' => 1000, 'colors_front' => 1, 'colors_back' => 1]);

    $plan = ProductionPlan::create([
        'week_start' => today()->startOfWeek(),
        'week_end' => today()->endOfWeek(),
        'status' => 'draft',
    ]);
    $pm4 = ProductionPlanMachine::create(['production_plan_id' => $plan->id, 'machine_id' => $press4C->id]);
    $pm2 = ProductionPlanMachine::create(['production_plan_id' => $plan->id, 'machine_id' => $press2C->id]);

    $item1 = ProductionPlanItem::create([
        'production_plan_machine_id' => $pm4->id,
        'job_order_id' => $book->id,
        'job_order_component_id' => $cover->id,
        'operation_type' => 'printing',
        'scheduled_date' => today(),
        'planned_quantity' => 550,
        'planned_waste_sheets' => 50,
        'planned_plates' => 4,
        'planned_rounds' => 1,
        'planned_setup_minutes' => 20,
        'planned_run_minutes' => 40,
        'planned_minutes' => 60,
    ]);
    $item2 = ProductionPlanItem::create([
        'production_plan_machine_id' => $pm2->id,
        'job_order_id' => $book->id,
        'job_order_component_id' => $text->id,
        'operation_type' => 'printing',
        'scheduled_date' => today()->addDay(),
        'planned_quantity' => 1100,
        'planned_waste_sheets' => 100,
        'planned_plates' => 2,
        'planned_rounds' => 2,
        'planned_setup_minutes' => 30,
        'planned_run_minutes' => 90,
        'planned_minutes' => 120,
    ]);

    return compact('order', 'book', 'cover', 'text', 'plan', 'press4C', 'press2C', 'item1', 'item2');
}

it('auto-generates a pre-filled weekly production report on plan approval', function (): void {
    $fixture = seedWeeklyPlanFixture();

    Livewire::test(ViewProductionPlan::class, ['record' => $fixture['plan']->id])
        ->callAction('approve')
        ->assertNotified();

    expect($fixture['plan']->fresh()->status)->toBe('approved');
    $report = ProductionReport::query()->where('production_plan_id', $fixture['plan']->id)->sole();
    expect($report->status)->toBe('draft')
        ->and($report->items()->count())->toBe(2);

    Livewire::test(EditProductionReport::class, ['record' => $report->id])
        ->assertSee('Cover')
        ->assertSee('Inner Text')
        ->assertSee('Plan Adherence')
        ->assertSee('Downtime Breakdown by Reason');
});

it('computes adherence, efficiency, downtime breakdown, waste variance, and carries over unfinished items', function (): void {
    $fixture = seedWeeklyPlanFixture();
    $service = app(ProductionReportWorkflowService::class);

    $fixture['plan']->update(['status' => 'approved']);
    $report = $service->generateFromPlan($fixture['plan']);

    $items = $report->items()->orderBy('id')->get();
    $items[0]->update([
        'actual_quantity' => 550,
        'actual_waste_sheets' => 65,
        'plates_used' => 4,
        'rounds' => 1,
        'actual_minutes' => 55,
        'downtime_minutes' => 30,
        'downtime_reason' => 'power_outage',
        'is_completed' => true,
    ]);
    $items[1]->update([
        'actual_quantity' => 400,
        'actual_waste_sheets' => 80,
        'plates_used' => 3,
        'rounds' => 1,
        'actual_minutes' => 70,
        'downtime_minutes' => 15,
        'downtime_reason' => 'paper_jam',
        'is_completed' => false,
    ]);

    $summary = $service->summary($report->fresh());

    expect($summary['adherence']['total_items'])->toBe(2)
        ->and($summary['adherence']['completed_items'])->toBe(1)
        ->and($summary['adherence']['adherence_percent'])->toBe(50.0)
        ->and($summary['adherence']['planned_sheets'])->toBe(1650.0)
        ->and($summary['adherence']['actual_sheets'])->toBe(950.0)
        ->and($summary['waste_summary']['planned_waste'])->toBe(150.0)
        ->and($summary['waste_summary']['actual_waste'])->toBe(145.0)
        ->and($summary['waste_summary']['variance'])->toBe(-5.0)
        ->and($summary['downtime_breakdown'])->toHaveCount(2)
        ->and($summary['downtime_breakdown'][0]['reason'])->toBe('power_outage')
        ->and($summary['downtime_breakdown'][0]['minutes'])->toBe(30)
        ->and($summary['carry_over_items'])->toHaveCount(1)
        ->and($summary['carry_over_items'][0]['remaining_quantity'])->toBe(700.0);

    Livewire::test(ViewProductionReport::class, ['record' => $report->id])
        ->assertSee('50.0%')
        ->assertSee('Power Outage')
        ->assertSee('Paper Jam')
        ->assertSee('700');

    $nextPlan = $service->carryOverToNextWeek($report);
    expect($nextPlan->status)->toBe('draft')
        ->and($nextPlan->items)->toHaveCount(1)
        ->and((float) $nextPlan->items->first()->planned_quantity)->toBe(700.0)
        ->and($nextPlan->items->first()->job_order_component_id)->toBe($fixture['text']->id);

    // Calling carry-over again should not duplicate items in next week's plan
    $service->carryOverToNextWeek($report);
    expect($nextPlan->fresh()->items)->toHaveCount(1);
});

it('transitions job order to ready_for_dispatch and sales order to ready when all operations complete', function (): void {
    $fixture = seedWeeklyPlanFixture();
    $service = app(ProductionReportWorkflowService::class);
    $fixture['plan']->update(['status' => 'approved']);
    $report = $service->generateFromPlan($fixture['plan']);

    $items = $report->items()->orderBy('id')->get();
    // Complete only Cover first -> job stays in production
    $items[0]->update(['actual_quantity' => 550, 'is_completed' => true]);
    $service->submit($report);

    expect((string) $fixture['book']->fresh()->status)->toBe('production')
        ->and($fixture['order']->fresh()->status)->toBe('in_production');

    // Now complete Inner Text too -> rolls up JobOrder -> ready_for_dispatch & SalesOrder -> ready
    $items[1]->update(['actual_quantity' => 1100, 'is_completed' => true]);
    $service->submit($report);

    expect((string) $fixture['book']->fresh()->status)->toBe('ready_for_dispatch')
        ->and($fixture['order']->fresh()->status)->toBe('ready');
});

it('supports the one-click Ran as Planned toggle in the report form', function (): void {
    $fixture = seedWeeklyPlanFixture();
    $fixture['plan']->update(['status' => 'approved']);
    $report = app(ProductionReportWorkflowService::class)->generateFromPlan($fixture['plan']);

    $page = Livewire::test(EditProductionReport::class, ['record' => $report->id]);
    $machineKey = array_key_first($page->get('data.machines'));
    $itemKey = array_key_first($page->get("data.machines.{$machineKey}.items"));

    $page->set("data.machines.{$machineKey}.items.{$itemKey}.ran_as_planned", true)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.actual_quantity", 550)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.actual_waste_sheets", 50)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.plates_used", 4)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.rounds", 1)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.actual_minutes", 60)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.is_completed", true);
});

it('nests Weekly Reports under the exact Production Plan sidebar label', function (): void {
    expect(ProductionReportResource::getNavigationParentItem())
        ->toBe(ProductionPlanResource::getNavigationLabel())
        ->toBe('Production Plan');
});

it('loads weekly reports, plans, and machine performance widget cleanly under strict model mode', function (): void {
    $fixture = seedWeeklyPlanFixture();
    $fixture['plan']->update(['status' => 'approved']);
    $report = app(ProductionReportWorkflowService::class)->generateFromPlan($fixture['plan']);

    $wasStrict = Model::preventsLazyLoading();
    Model::shouldBeStrict();

    try {
        Livewire::test(ListProductionReports::class)
            ->call('loadTable')
            ->assertCanSeeTableRecords([$report])
            ->sortTable('productionPlan.id')
            ->searchTable('1')
            ->assertOk();

        Livewire::test(ViewProductionReport::class, ['record' => $report->id])
            ->assertOk();

        Livewire::test(EditProductionReport::class, ['record' => $report->id])
            ->assertOk();

        $otherPlan = ProductionPlan::create([
            'week_start' => today()->addWeek()->startOfWeek(),
            'week_end' => today()->addWeek()->endOfWeek(),
            'status' => 'approved',
        ]);

        Livewire::test(ListProductionPlans::class)
            ->call('loadTable')
            ->assertCanSeeTableRecords([$fixture['plan'], $otherPlan])
            ->assertActionHidden(TestAction::make('report_week')->table($fixture['plan']))
            ->assertActionVisible(TestAction::make('report_week')->table($otherPlan));

        $widget = Livewire::test(MachinePerformanceWidget::class, ['record' => $fixture['press4C']])
            ->assertOk();
        $data = $widget->invade()->getData();
        // Press 4C has 1 planned round this week (not Press 2C's 2 rounds)
        expect(array_sum($data['datasets'][1]['data']))->toBe(1);
    } finally {
        Model::shouldBeStrict($wasStrict);
    }
});
