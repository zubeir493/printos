<?php

use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Machine;
use App\Services\Production\ProductionTimeCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

function makePress(array $attributes = []): Machine
{
    return Machine::create([
        'name' => $attributes['name'] ?? 'Offset Press',
        'code' => $attributes['code'] ?? 'PRS-'.fake()->unique()->numberBetween(10, 999),
        'operation_type' => $attributes['operation_type'] ?? 'printing',
        'color_units' => $attributes['color_units'] ?? 4,
        'setup_time_minutes' => $attributes['setup_time_minutes'] ?? 20,
        'setup_waste' => $attributes['setup_waste'] ?? 50,
        'run_waste_percent' => $attributes['run_waste_percent'] ?? 2,
        'production_speed' => $attributes['production_speed'] ?? 3000,
        'hourly_cost' => $attributes['hourly_cost'] ?? 100,
        'electricity_cost' => $attributes['electricity_cost'] ?? 20,
        'weekly_capacity_minutes' => $attributes['weekly_capacity_minutes'] ?? 2640,
        'daily_capacity_minutes' => $attributes['daily_capacity_minutes'] ?? 480,
        'max_sheet_width_mm' => $attributes['max_sheet_width_mm'] ?? 700,
        'max_sheet_height_mm' => $attributes['max_sheet_height_mm'] ?? 1000,
        'supported_materials' => $attributes['supported_materials'] ?? null,
        'is_active' => $attributes['is_active'] ?? true,
    ]);
}

it('calculates passes, plates, waste, time, and cost across 1C, 2C, and 4C presses', function (int $colorUnits, int $front, int $back, int $expectedPasses, int $expectedPlates): void {
    $press = makePress([
        'color_units' => $colorUnits,
        'setup_time_minutes' => 15,
        'setup_waste' => 50,
        'run_waste_percent' => 2,
        'production_speed' => 3000,
        'hourly_cost' => 100,
        'electricity_cost' => 20,
    ]);

    $job = JobOrder::factory()->create(['job_type' => 'labels', 'quantity' => 10000, 'reuse_tooling' => false]);
    $component = $job->components()->firstOrFail();
    $component->update([
        'name' => 'Main',
        'net_sheets' => 1000,
        'colors_front' => $front,
        'colors_back' => $back,
        'pages' => null,
    ]);

    $result = app(ProductionTimeCalculator::class)->calculate($press, $job, $component, 'printing');

    $expectedWaste = round((50 * $expectedPasses) + (1000 * 0.02), 2);
    $expectedQty = round(1000 + $expectedWaste, 2);
    $expectedSetup = 15 * $expectedPasses;
    $expectedRun = (int) ceil((($expectedQty * $expectedPasses) / 3000) * 60);
    $expectedTotal = $expectedSetup + $expectedRun;
    $expectedCost = round(($expectedTotal / 60) * 120, 2);

    expect($result['planned_rounds'])->toBe($expectedPasses)
        ->and($result['planned_plates'])->toBe($expectedPlates)
        ->and($result['planned_waste_sheets'])->toBe($expectedWaste)
        ->and($result['planned_quantity'])->toBe($expectedQty)
        ->and($result['planned_setup_minutes'])->toBe($expectedSetup)
        ->and($result['planned_run_minutes'])->toBe($expectedRun)
        ->and($result['planned_minutes'])->toBe($expectedTotal)
        ->and($result['planned_machine_cost'])->toBe($expectedCost);
})->with([
    '1C press 1/1' => [1, 1, 1, 2, 2],
    '1C press 4/0' => [1, 4, 0, 4, 4],
    '2C press 4/4' => [2, 4, 4, 4, 8],
    '4C press 4/0' => [4, 4, 0, 1, 4],
    '4C press 4/4' => [4, 4, 4, 2, 8],
]);

it('multiplies plates by signatures for multi-signature book text components', function (): void {
    $press = makePress(['color_units' => 2]);
    $job = JobOrder::factory()->create(['job_type' => 'books', 'quantity' => 1000, 'reuse_tooling' => false]);
    $text = $job->components()->firstOrFail();
    $text->update(['name' => 'Inner Text', 'pages' => 64, 'net_sheets' => 2000, 'colors_front' => 1, 'colors_back' => 1]);

    $result = app(ProductionTimeCalculator::class)->calculate($press, $job, $text, 'printing');

    expect($result['planned_plates'])->toBe(8)
        ->and($result['planned_rounds'])->toBe(8)
        ->and($result['planned_setup_minutes'])->toBe(160)
        ->and($result['planned_waste_sheets'])->toBe(440.0)
        ->and($result['planned_quantity'])->toBe(2440.0)
        ->and($result['planned_run_minutes'])->toBe(98);
});

it('respects perfecting_colors_per_side without double-counting front and back passes', function (): void {
    $perfector = makePress([
        'color_units' => 8,
        'setup_time_minutes' => 20,
        'setup_waste' => 50,
        'run_waste_percent' => 2,
        'production_speed' => 3000,
    ]);
    $perfector->update(['perfecting_colors_per_side' => 4]);

    $job = JobOrder::factory()->create(['job_type' => 'labels', 'quantity' => 1000, 'reuse_tooling' => false]);
    $part = $job->components()->firstOrFail();
    $part->update(['net_sheets' => 1000, 'colors_front' => 4, 'colors_back' => 4, 'pages' => null]);

    $calc = app(ProductionTimeCalculator::class);
    $perfectResult = $calc->calculate($perfector, $job, $part, 'printing');

    expect($perfectResult['planned_rounds'])->toBe(1)
        ->and($perfectResult['planned_plates'])->toBe(8)
        ->and($perfectResult['planned_setup_minutes'])->toBe(20);

    $perfector->update(['perfecting_colors_per_side' => 2]);
    $sheetwiseFallback = $calc->calculate($perfector->fresh(), $job, $part, 'printing');

    expect($sheetwiseFallback['planned_rounds'])->toBe(2)
        ->and($sheetwiseFallback['planned_setup_minutes'])->toBe(40);
});

it('normalizes speed_unit and enforces minimum_run_minutes floor', function (): void {
    $laminator = makePress([
        'name' => 'Roll Laminator',
        'operation_type' => 'laminating',
        'color_units' => null,
        'setup_time_minutes' => 10,
        'setup_waste' => 0,
        'run_waste_percent' => 0,
        'production_speed' => 100,
    ]);
    $laminator->update([
        'speed_unit' => 'm2_per_hour',
        'minimum_run_minutes' => 0,
    ]);

    $job = JobOrder::factory()->create(['quantity' => 100]);
    $part = $job->components()->firstOrFail();
    $part->update(['net_sheets' => 1000, 'flat_width' => 500, 'flat_height' => 700, 'colors_front' => 0, 'colors_back' => 0]);

    $calc = app(ProductionTimeCalculator::class);
    // 1000 sheets * (0.5 * 0.7 = 0.35 m2) = 350 m2 at 100 m2/h = 210 min
    $m2Result = $calc->calculate($laminator, $job, $part, 'lamination');
    expect($m2Result['planned_run_minutes'])->toBe(210);

    $laminator->update([
        'speed_unit' => 'sheets_per_minute',
        'production_speed' => 1000,
        'minimum_run_minutes' => 30,
    ]);
    $floorResult = $calc->calculate($laminator->fresh(), $job, $part, 'lamination');
    expect($floorResult['planned_run_minutes'])->toBe(30)
        ->and($floorResult['planned_minutes'])->toBe(40);
});

it('sets planned_plates to zero for repeat jobs reusing tooling and non-printing ops', function (): void {
    $press = makePress(['color_units' => 4]);
    $binder = makePress(['name' => 'Perfect Binder', 'operation_type' => 'perfect_binding', 'color_units' => null, 'setup_waste' => 10, 'run_waste_percent' => 1, 'production_speed' => 500]);
    $job = JobOrder::factory()->create(['job_type' => 'packages', 'quantity' => 2000, 'reuse_tooling' => true]);
    $part = $job->components()->firstOrFail();
    $part->update(['net_sheets' => 500, 'colors_front' => 4, 'colors_back' => 0]);

    $printResult = app(ProductionTimeCalculator::class)->calculate($press, $job, $part, 'printing');
    $bindResult = app(ProductionTimeCalculator::class)->calculate($binder, $job, null, 'binding');

    expect($printResult['planned_plates'])->toBe(0)
        ->and($bindResult['planned_plates'])->toBe(0)
        ->and($bindResult['planned_rounds'])->toBe(1)
        ->and($bindResult['planned_waste_sheets'])->toBe(0.0)
        ->and($bindResult['planned_quantity'])->toBe(2000.0);
});

it('guards against division by zero when machine production_speed is zero', function (): void {
    $press = makePress(['production_speed' => 0, 'setup_time_minutes' => 25]);
    $job = JobOrder::factory()->create(['quantity' => 500]);
    $part = $job->components()->firstOrFail();
    $part->update(['net_sheets' => 500, 'colors_front' => 4, 'colors_back' => 0]);

    $result = app(ProductionTimeCalculator::class)->calculate($press, $job, $part, 'printing');

    expect($result['planned_run_minutes'])->toBe(0)
        ->and($result['planned_setup_minutes'])->toBe(25)
        ->and($result['planned_minutes'])->toBe(25)
        ->and($result['duration_label'])->toBe('25m');
});

it('filters compatible machines by supported materials and sheet dimensions', function (): void {
    $board = InventoryItem::factory()->create(['category' => 'board']);
    $paper = InventoryItem::factory()->create(['category' => 'paper']);

    $smallPaperPress = makePress(['name' => 'Small Paper Press', 'supported_materials' => ['paper'], 'max_sheet_width_mm' => 350, 'max_sheet_height_mm' => 500]);
    $largeBoardPress = makePress(['name' => 'Large Board Press', 'supported_materials' => ['board'], 'max_sheet_width_mm' => 720, 'max_sheet_height_mm' => 1020]);
    $anyPress = makePress(['name' => 'Any Substrate Press', 'supported_materials' => null, 'max_sheet_width_mm' => 700, 'max_sheet_height_mm' => 1000]);

    $job = JobOrder::factory()->create();
    $component = $job->components()->create([
        'name' => 'Box Blank',
        'inventory_item_id' => $board->id,
        'flat_width' => 650,
        'flat_height' => 480,
        'net_sheets' => 500,
    ]);

    $matches = app(ProductionTimeCalculator::class)->compatibleMachines($component, 'printing');
    expect($matches->pluck('name')->all())->toEqualCanonicalizing(['Large Board Press', 'Any Substrate Press']);

    $component->update(['inventory_item_id' => $paper->id, 'flat_width' => 450, 'flat_height' => 320]);
    $paperMatches = app(ProductionTimeCalculator::class)->compatibleMachines($component->fresh('inventoryItem'), 'printing');
    expect($paperMatches->pluck('name')->all())->toEqualCanonicalizing(['Small Paper Press', 'Any Substrate Press']);
});

it('computes weekly capacity usage, overbooking, late risk, and formats durations', function (): void {
    $press = makePress(['name' => 'Heidelberg 4C', 'weekly_capacity_minutes' => 600]);
    $job = JobOrder::factory()->create(['production_due_date' => today()->addDays(2)]);

    $summary = app(ProductionTimeCalculator::class)->capacitySummary(
        [$press],
        [
            ['machine_id' => $press->id, 'planned_minutes' => 400, 'job_order_id' => $job->id, 'scheduled_date' => today()->addDay()->toDateString()],
            ['machine_id' => $press->id, 'planned_minutes' => 300, 'job_order_id' => $job->id, 'scheduled_date' => today()->addDays(4)->toDateString()],
        ],
    );

    expect($summary)->toHaveCount(1)
        ->and($summary[0]['booked_minutes'])->toBe(700)
        ->and($summary[0]['is_overbooked'])->toBeTrue()
        ->and($summary[0]['late_risk_count'])->toBe(1)
        ->and($summary[0]['percent'])->toBeGreaterThan(100.0)
        ->and(ProductionTimeCalculator::formatMinutes(160))->toBe('2h 40m')
        ->and(ProductionTimeCalculator::formatMinutes(120))->toBe('2h')
        ->and(ProductionTimeCalculator::formatMinutes(45))->toBe('45m');
});
