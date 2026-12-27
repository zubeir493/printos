<?php

use App\Models\CostEstimate;
use App\Services\JobOrders\TicketSpecification;
use Tests\TestCase;

uses(TestCase::class);

it('combines signature runs without combining different stocks or copying rates', function (): void {
    $estimate = new CostEstimate(['job_type' => 'books', 'quantity' => 100, 'services' => [
        'product' => ['page_count' => 68, 'binding' => 'perfect'],
        'components' => [
            ['name' => 'Inner Text', 'role' => 'text', 'material_id' => 11, 'front_colors' => 1, 'unit_cost_override' => 88],
            ['name' => 'Cover', 'role' => 'cover', 'material_id' => 12, 'front_colors' => 4],
        ],
        'finishing' => [['name' => 'Film', 'basis' => 'sheets', 'component_role' => 'cover', 'rate' => 500]],
    ]]);
    $layout = ['component_index' => 0, 'net_press_sheets' => 100, 'waste_sheets' => 10, 'parent_sheets' => 110, 'ups' => 4, 'machine_name' => 'Press 2'];
    $estimate->forceFill(['calculation_snapshot' => ['layouts' => [$layout, $layout, ['component_index' => 1, ...array_diff_key($layout, ['component_index' => true])]]]]);
    $result = app(TicketSpecification::class)->fromEstimate($estimate);
    expect(array_column($result['components'], 'net_sheets'))->toBe([200, 100])
        ->and(array_column($result['components'], 'inventory_item_id'))->toBe([11, 12])
        ->and($result['components'][1]['finishing_steps'])->toBe(['Film'])
        ->and(json_encode($result))->not->toContain('rate', 'unit_cost', 'commercial');
});
