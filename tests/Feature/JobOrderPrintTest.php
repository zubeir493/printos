<?php

use App\Models\JobOrder;
use App\Models\User;
use App\Services\JobOrderPrintPdf;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps commercial snapshots out of the press ticket', function (): void {
    $job = JobOrder::factory()->create(['spec_snapshot' => ['unit_price' => 77888], 'services' => ['selling_price' => true]]);
    expect(json_encode(app(JobOrderPrintPdf::class)->dataFor($job)))->not->toContain('77888', 'selling_price', 'cost_calc_file');
});
it('downloads the print pdf for users who can view job orders', function () {
    $user = User::factory()->create([
        'role' => UserRole::Production,
    ]);

    $jobOrder = JobOrder::factory()->create();

    $this->actingAs($user)
        ->get(route('job-orders.print', $jobOrder))
        ->assertSuccessful()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename=job-ticket-'.strtolower($jobOrder->job_order_number).'.pdf');
});
