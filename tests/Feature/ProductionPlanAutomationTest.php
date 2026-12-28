<?php

use App\Filament\Resources\ProductionPlans\Pages\CreateProductionPlan;
use App\Filament\Resources\ProductionPlans\Pages\ListProductionPlans;
use App\Models\JobOrder;
use App\Models\Machine;
use App\Models\ProductionPlan;
use App\Models\ProductionPlanItem;
use App\Models\ProductionPlanMachine;
use App\Models\User;
use App\Services\Production\ProductionTimeCalculator;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
});

it('schedules a book cover on a 4C press and inner text on a 2C press independently in the same plan', function (): void {
    $press4C = Machine::create([
        'name' => 'Heidelberg 4C',
        'code' => 'H4C',
        'operation_type' => 'printing',
        'color_units' => 4,
        'setup_time_minutes' => 20,
        'setup_waste' => 50,
        'run_waste_percent' => 2,
        'production_speed' => 3000,
        'hourly_cost' => 150,
        'electricity_cost' => 30,
        'weekly_capacity_minutes' => 2640,
        'is_active' => true,
    ]);
    $press2C = Machine::create([
        'name' => 'Speedmaster 2C',
        'code' => 'S2C',
        'operation_type' => 'printing',
        'color_units' => 2,
        'setup_time_minutes' => 15,
        'setup_waste' => 40,
        'run_waste_percent' => 3,
        'production_speed' => 2500,
        'hourly_cost' => 100,
        'electricity_cost' => 20,
        'weekly_capacity_minutes' => 2640,
        'is_active' => true,
    ]);

    $book = JobOrder::factory()->create([
        'name' => 'Annual Report',
        'job_type' => 'books',
        'quantity' => 1000,
        'status' => 'production',
        'production_due_date' => today()->addDays(5),
    ]);
    $book->components()->delete();
    $cover = $book->components()->create([
        'name' => 'Cover',
        'sort' => 1,
        'net_sheets' => 500,
        'colors_front' => 4,
        'colors_back' => 0,
    ]);
    $innerText = $book->components()->create([
        'name' => 'Inner Text',
        'sort' => 2,
        'pages' => 64,
        'net_sheets' => 2000,
        'colors_front' => 1,
        'colors_back' => 1,
    ]);

    $calculator = app(ProductionTimeCalculator::class);
    $coverPlan = $calculator->calculate($press4C, $book, $cover, 'printing');
    $textPlan = $calculator->calculate($press2C, $book, $innerText, 'printing');

    $plan = ProductionPlan::create([
        'week_start' => today()->startOfWeek(),
        'week_end' => today()->endOfWeek(),
        'status' => 'draft',
    ]);

    $pm4 = ProductionPlanMachine::create(['production_plan_id' => $plan->id, 'machine_id' => $press4C->id]);
    $pm2 = ProductionPlanMachine::create(['production_plan_id' => $plan->id, 'machine_id' => $press2C->id]);

    $coverItem = ProductionPlanItem::create([
        'production_plan_machine_id' => $pm4->id,
        'job_order_id' => $book->id,
        'job_order_component_id' => $cover->id,
        'scheduled_date' => today()->addDays(2),
        ...collect($coverPlan)->except('duration_label')->all(),
    ]);
    $textItem = ProductionPlanItem::create([
        'production_plan_machine_id' => $pm2->id,
        'job_order_id' => $book->id,
        'job_order_component_id' => $innerText->id,
        'scheduled_date' => today()->addDays(3),
        ...collect($textPlan)->except('duration_label')->all(),
    ]);

    expect($coverItem->production_plan_id)->toBe($plan->id)
        ->and($coverItem->machine_id)->toBe($press4C->id)
        ->and($coverItem->planned_rounds)->toBe(1)
        ->and($coverItem->planned_plates)->toBe(4)
        ->and($textItem->production_plan_id)->toBe($plan->id)
        ->and($textItem->machine_id)->toBe($press2C->id)
        ->and($textItem->planned_rounds)->toBe(8)
        ->and($textItem->planned_plates)->toBe(8)
        ->and((float) $coverItem->planned_machine_cost)->toBe($coverPlan['planned_machine_cost'])
        ->and((float) $textItem->planned_machine_cost)->toBe($textPlan['planned_machine_cost']);
});

it('auto-selects a sole component and populates planned fields reactively in the form', function (): void {
    $press = Machine::create([
        'name' => 'Press 4C',
        'code' => 'P4C',
        'operation_type' => 'printing',
        'color_units' => 4,
        'setup_time_minutes' => 20,
        'setup_waste' => 50,
        'run_waste_percent' => 2,
        'production_speed' => 3000,
        'hourly_cost' => 100,
        'electricity_cost' => 20,
        'weekly_capacity_minutes' => 60,
        'is_active' => true,
    ]);

    $job = JobOrder::factory()->create([
        'name' => 'Soap Labels',
        'job_type' => 'labels',
        'quantity' => 5000,
        'status' => 'production',
        'production_due_date' => today()->subDay(),
    ]);
    $component = $job->components()->firstOrFail();
    $component->update(['name' => 'Main', 'net_sheets' => 1000, 'colors_front' => 4, 'colors_back' => 0]);

    $page = Livewire::test(CreateProductionPlan::class);
    $machineKey = array_key_first($page->get('data.machines'));
    $itemKey = array_key_first($page->get("data.machines.{$machineKey}.items"));

    $page->set("data.machines.{$machineKey}.machine_id", $press->id)
        ->set("data.machines.{$machineKey}.items.{$itemKey}.job_order_id", $job->id)
        ->set("data.machines.{$machineKey}.items.{$itemKey}.scheduled_date", today()->addDays(2)->toDateString())
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.job_order_component_id", $component->id)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.planned_rounds", 1)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.planned_plates", 4)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.planned_waste_sheets", 70)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.planned_quantity", 1070)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.planned_setup_minutes", 20)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.planned_run_minutes", 22)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.planned_minutes", 42)
        ->assertSee('42m')
        ->assertSee('Late Risk');

    $page->set("data.machines.{$machineKey}.items.{$itemKey}.planned_run_minutes", 50)
        ->assertSet("data.machines.{$machineKey}.items.{$itemKey}.planned_minutes", 70)
        ->assertSee('Overbooked');

    $page->call('create')->assertHasNoFormErrors();

    $plan = ProductionPlan::query()->with('items')->sole();
    $savedItem = $plan->items->sole();

    expect($savedItem->job_order_component_id)->toBe($component->id)
        ->and($savedItem->machine_id)->toBe($press->id)
        ->and($savedItem->planned_minutes)->toBe(70)
        ->and((float) $savedItem->planned_machine_cost)->toBe(140.0);

    Livewire::test(ListProductionPlans::class)->loadTable()
        ->assertCanSeeTableRecords([$plan])
        ->assertSee('Overbooked')
        ->assertSee('Late Risk');
});

it('recalculates planned_minutes and cost when setup or run minutes are updated unless overridden', function (): void {
    $press = Machine::create([
        'name' => 'Heidelberg Update Press',
        'code' => 'HUP',
        'operation_type' => 'printing',
        'color_units' => 4,
        'hourly_cost' => 100,
        'electricity_cost' => 20,
        'weekly_capacity_minutes' => 2640,
        'is_active' => true,
    ]);
    $job = JobOrder::factory()->create(['status' => 'production']);
    $plan = ProductionPlan::create([
        'week_start' => today()->startOfWeek(),
        'week_end' => today()->endOfWeek(),
        'status' => 'draft',
    ]);
    $pm = ProductionPlanMachine::create(['production_plan_id' => $plan->id, 'machine_id' => $press->id]);
    $item = ProductionPlanItem::create([
        'production_plan_machine_id' => $pm->id,
        'job_order_id' => $job->id,
        'scheduled_date' => today(),
        'planned_quantity' => 500,
        'planned_setup_minutes' => 20,
        'planned_run_minutes' => 40,
    ]);

    expect($item->planned_minutes)->toBe(60)
        ->and((float) $item->planned_machine_cost)->toBe(120.0);

    $item->update(['planned_run_minutes' => 70]);
    expect($item->fresh()->planned_minutes)->toBe(90)
        ->and((float) $item->fresh()->planned_machine_cost)->toBe(180.0);

    $item->update(['planned_setup_minutes' => 30]);
    expect($item->fresh()->planned_minutes)->toBe(100)
        ->and((float) $item->fresh()->planned_machine_cost)->toBe(200.0);

    $item->update(['planned_run_minutes' => 80, 'planned_minutes' => 150]);
    expect($item->fresh()->planned_minutes)->toBe(150)
        ->and((float) $item->fresh()->planned_machine_cost)->toBe(300.0);
});
