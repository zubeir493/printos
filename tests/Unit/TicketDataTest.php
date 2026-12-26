<?php

use App\Models\JobOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use Tests\TestCase;

uses(TestCase::class);

it('discards legacy money attributes on both hydration and assignment', function (): void {
    $job = new JobOrder;
    $job->setRawAttributes(['id' => 15, 'quantity' => 30, 'subtotal' => 100, 'actual_production_costs' => '{"labor":123}'], true);
    $job->forceFill(['unit_price' => 15, 'advance_amount' => 45, 'cost_calc_file' => 'estimate.pdf']);
    expect($job->getAttributes())->toEqual(['id' => 15, 'quantity' => 30])
        ->and($job->getRawOriginal())->toEqual(['id' => 15, 'quantity' => 30])
        ->and($job->isDirty())->toBeFalse();
});

it('keeps sheet counts and stock ids while filtering commercial data embedded in line specs', function (): void {
    $job = new JobOrder;
    $paper = [['inventory_item_id' => 9, 'required_quantity' => 45, 'unit_price' => 83456]];
    $job->setRawAttributes(['paper' => json_encode($paper, JSON_THROW_ON_ERROR)]);
    $job->spec_snapshot = ['paper' => $paper, 'costs' => ['press' => 12], 'total_pages' => 32];
    $job->setRelation('salesOrder', new SalesOrder(['total' => 94000]));
    $job->setRelation('salesOrderItem', new SalesOrderItem(['unit_price' => 83456]));
    $technical = [['inventory_item_id' => 9, 'required_quantity' => 45]];
    expect($job->paper)->toBe($technical)
        ->and($job->spec_snapshot)->toBe(['paper' => $technical, 'total_pages' => 32])
        ->and($job->toArray())->not->toHaveKeys(['sales_order', 'sales_order_item'])
        ->and($job->toJson())->not->toContain('83456', '94000');
});
