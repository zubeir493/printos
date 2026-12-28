<?php

use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\JobOrderComponent;
use App\Services\JobOrderPrintPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('prints a two stock book on one A5 sheet', function (): void {
    $job = JobOrder::factory()->create(['job_type' => 'books', 'quantity' => 50, 'production_due_date' => today()->addDays(2)]);
    $job->components()->sole()->update(['name' => 'Cover', 'colors_front' => 4, 'net_sheets' => 25, 'waste_sheets' => 3, 'inventory_item_id' => InventoryItem::factory()->create(['name' => 'Board 300gsm'])->id]);
    $job->components()->create(['name' => 'Inner Text', 'colors_front' => 1, 'net_sheets' => 200, 'sort' => 2, 'inventory_item_id' => InventoryItem::factory()->create(['name' => 'Offset 80gsm'])->id]);
    $service = app(JobOrderPrintPdf::class);
    $ticket = $service->dataFor($job);
    expect(array_column($ticket['components'], 'stock'))->toBe(['Board 300gsm', 'Offset 80gsm'])
        ->and(array_column($ticket['components'], 'colors'))->toBe(['4/0', '1/0'])
        ->and($ticket['qr'])->toMatch('~^data:image/(png|svg\+xml);base64,~');
    $html = view('job-orders.print', compact('ticket'))->render();
    expect($html)->toContain('Cover', 'Inner Text', '25 + 3', 'Offset 80gsm', 'Board 300gsm');
    $pdf = $service->download($job)->getContent();
    expect($pdf)->toStartWith('%PDF-')
        ->and(preg_match_all('~/Type\s*/Page\b~', $pdf))->toBe(1)
        ->and($pdf)->toMatch('~/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+419\.\d+\s+595\.\d+~');
});

it('allows direct JobOrderComponent creation with job_order_id and polishes empty print tickets', function (): void {
    $job = JobOrder::factory()->create(['job_type' => 'labels', 'quantity' => 100]);
    $job->components()->delete();

    $created = JobOrderComponent::create([
        'job_order_id' => $job->id,
        'name' => 'Sticker Stock',
        'sort' => 1,
        'net_sheets' => 50,
    ]);

    expect($created->job_order_id)->toBe($job->id);

    $job->components()->delete();
    $ticket = app(JobOrderPrintPdf::class)->dataFor($job->fresh());
    $html = view('job-orders.print', compact('ticket'))->render();

    expect($html)->toContain('No components specified.')
        ->and($html)->toContain('.header { margin-bottom: 3mm; }')
        ->and($html)->toContain('width: 33.33%;');
});
