<?php

use App\Filament\Resources\ProductionReports\ProductionReportResource;
use App\Models\ProductionReport;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoPortfolioSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([DatabaseSeeder::class, DemoPortfolioSeeder::class]);
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    Livewire::withoutLazyLoading();
});

test('each seeded role can open the populated dashboard', function (string $role): void {
    $this->actingAs(User::where('role', $role)->firstOrFail());
    $this->get('/')->assertOk()->assertSee('Dashboard');
})->with(['admin', 'design', 'finance', 'warehouse', 'operations', 'hr', 'production']);

test('a submitted production report renders all job rows with lazy loading disabled', function (): void {
    $this->actingAs(User::where('role', 'admin')->firstOrFail());
    $report = ProductionReport::with('productionPlan.machines.items.jobOrder')->sole();
    $plannedMachine = $report->productionPlan->machines->sole();
    $machine = $report->machines()->create(['production_plan_machine_id' => $plannedMachine->id]);
    expect($plannedMachine->items->count())->toBeGreaterThan(1);
    foreach ($plannedMachine->items as $item) {
        $machine->items()->create([
            'production_plan_item_id' => $item->id,
            'date' => $report->productionPlan->week_start,
            'actual_quantity' => $item->planned_quantity,
            'plates_used' => $item->planned_plates,
            'rounds' => $item->planned_rounds,
        ]);
    }

    $wasPreventingLazyLoading = Model::preventsLazyLoading();
    Model::preventLazyLoading();
    try {
        $this->withoutExceptionHandling()
            ->get(ProductionReportResource::getUrl('view', ['record' => $report]))
            ->assertOk()
            ->assertSee($plannedMachine->items->pluck('jobOrder.name')->all());
    } finally {
        Model::preventLazyLoading($wasPreventingLazyLoading);
    }
});
