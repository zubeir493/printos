<?php

use App\Filament\Resources\InventoryItems\InventoryItemResource;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Models\CostEstimate;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\JobOrderPrintPdf;
use App\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('keeps commercial data outside production and prepress access', function (UserRole $role): void {
    $user = User::factory()->create(['role' => $role]);
    $this->actingAs($user);
    $job = JobOrder::factory()->create(['designer_id' => $user->id, 'status' => 'production']);
    DB::table('job_orders')->where('id', $job->id)->update(['total' => 89321.45, 'subtotal' => 77670.83, 'cost_calc_file' => 'confidential-estimate.pdf', 'actual_production_costs' => json_encode(['materials' => 78333.75])]);
    $job->refresh();
    expect($job->getAttributes())->not->toHaveKeys(['subtotal', 'total', 'actual_production_costs', 'cost_calc_file'])
        ->and($job->total)->toBeNull()->and($job->actual_production_costs)->toBeNull();
    expect($user->can('viewAny', SalesOrder::class))->toBeFalse()
        ->and($user->can('viewAny', Payment::class))->toBeFalse()
        ->and($user->can('viewAny', CostEstimate::class))->toBeFalse()
        ->and($user->can('editCostWorksheet', [$job, 'record_actual_costs']))->toBeFalse()
        ->and($user->can('reviewProductionCost', [$job, 'receive_finished_stock']))->toBeFalse()
        ->and($user->can('recordPayment', [$job, 'pay']))->toBeFalse();
    $stock = InventoryItem::factory()->create(['price' => 89321.45]);
    expect(InventoryItemResource::getGlobalSearchResultDetails($stock))->not->toHaveKey('Price');
    $ticket = app(JobOrderPrintPdf::class)->dataFor($job);
    foreach ([$job->toJson(), view('job-orders.print', compact('ticket'))->render()] as $payload) {
        expect($payload)->not->toContain('89321', '77670', '78333', 'confidential-estimate', 'unit_price', 'tax_amount', 'advance_amount', 'payment_status');
    }
})->with([UserRole::Production, UserRole::Design, UserRole::Warehouse]);

it('shows an operator a technical view and an authorized PDF', function (): void {
    $user = User::factory()->create(['role' => UserRole::Production]);
    $this->actingAs($user);
    $job = JobOrder::factory()->create(['status' => 'production']);
    $this->get(JobOrderResource::getUrl('view', ['record' => $job]))
        ->assertOk()->assertSee('Main')->assertDontSee('Payment Progress')->assertDontSee('Production costing')->assertDontSee('Unit price')->assertDontSee('Balance Due');
    $this->get(route('job-orders.print', $job))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->get(SalesOrderResource::getUrl('index'))->assertRedirect();
});
