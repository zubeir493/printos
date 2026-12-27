<?php

use App\Filament\Resources\CostEstimates\Pages\CreateCostEstimate;
use App\Filament\Resources\CostEstimates\Pages\EditCostEstimate;
use App\Filament\Resources\Proformas\Pages\ListProformas;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Models\CostEstimate;
use App\Models\JobOrder;
use App\Models\JobOrderComponent;
use App\Models\Partner;
use App\Models\Proforma;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\Costing\CostEstimateService;
use App\Services\Proformas\ProformaPdfService;
use App\Services\Proformas\ProformaWorkflowService;
use App\UserRole;
use Database\Seeders\CostingDemoSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(CostingDemoSeeder::class);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $this->buyer = Partner::factory()->create(['is_customer' => true, 'tin_number' => '2331245100']);
});

function jobEstimate(string $code, Partner $customer): CostEstimate
{
    $estimate = CostEstimate::where('estimate_number', 'DEMO-CE-'.$code)->firstOrFail();
    $estimate->update(['partner_id' => $customer->id, 'deadline' => today()->addWeek()]);

    return $estimate;
}

it('confirms a walk-in from the estimate once and maps book stocks without commercial fields', function (): void {
    $estimate = jobEstimate('PERFECT', $this->buyer);
    $service = app(ProformaWorkflowService::class);
    $order = $service->confirm($estimate);
    $ticket = $order->jobOrders()->sole();
    expect($service->confirm($estimate)->is($order))->toBeTrue()
        ->and(Proforma::count())->toBe(0)
        ->and($order->status)->toBe('confirmed')
        ->and($order->total)->toBe($estimate->fresh()->total)
        ->and($ticket->sales_order_item_id)->toEqual($order->salesOrderItems()->sole()->id)
        ->and($ticket->components)->toHaveCount(2)
        ->and($ticket->components->pluck('inventory_item_id')->all())->toEqual(array_column(array_values($estimate->services['components']), 'material_id'))
        ->and($ticket->components->min('net_sheets'))->toBeGreaterThan(0)
        ->and($ticket->toJson())->not->toContain('unit_price', 'cost_breakdown', 'commercial', 'profit_percent');
});

it('bundles two estimates and converts repeat approvals to a single balanced sale', function (): void {
    $a = jobEstimate('PERFECT', $this->buyer);
    $b = jobEstimate('LABELS', $this->buyer);
    $service = app(CostEstimateService::class);
    $quote = $service->bundle([$a->id, $b->id], ['payment_terms' => 'Deposit on acceptance']);
    $pdf = app(ProformaPdfService::class)->dataFor($quote);
    $html = view('proformas.pdf', ['proformaData' => $pdf])->render();
    expect($quote->items)->toHaveCount(2)->and($quote->tasks()->count())->toBe(0)
        ->and($quote->items->pluck('cost_estimate_id')->all())->toEqual([$a->id, $b->id])
        ->and($html)->toContain('2331245100', 'Deposit on acceptance', $a->description, $b->description)
        ->and($html)->not->toContain('cost_breakdown', 'margin', 'unit_cost', 'rate_snapshot');
    $workflow = app(ProformaWorkflowService::class);
    $order = $workflow->convert($quote);
    expect($quote->fresh()->status)->toBe('accepted')
        ->and($workflow->convert($quote)->is($order))->toBeTrue()
        ->and($order->salesOrderItems)->toHaveCount(2)
        ->and($order->jobOrders)->toHaveCount(2)
        ->and($order->jobOrders->map(fn ($job) => $job->components()->count())->all())->toBe([2, 1])
        ->and($order->total)->toBe($quote->total)
        ->and($order->tax_amount)->toBe($quote->tax_amount)
        ->and((float) $order->salesOrderItems->sum('total'))->toEqual((float) $quote->subtotal);
});

it('rolls back every line and ticket if the second component insert fails', function (): void {
    $estimate = jobEstimate('PERFECT', $this->buyer);
    $counts = [SalesOrder::count(), SalesOrderItem::count(), JobOrder::count(), JobOrderComponent::count()];
    $original = JobOrderComponent::getEventDispatcher();
    JobOrderComponent::setEventDispatcher(clone $original);
    try {
        JobOrderComponent::creating(function (JobOrderComponent $part): void {
            if ($part->sort === 2) {
                throw new RuntimeException('Component failed');
            }
        });
        expect(fn () => app(ProformaWorkflowService::class)->confirm($estimate))->toThrow(RuntimeException::class, 'Component failed');
    } finally {
        JobOrderComponent::setEventDispatcher($original);
    }
    expect([SalesOrder::count(), SalesOrderItem::count(), JobOrder::count(), JobOrderComponent::count()])->toBe($counts)
        ->and($estimate->fresh()->status)->toBe('draft');
});

it('downloads a customer PDF from the edit screen in one action', function (): void {
    $estimate = jobEstimate('LABELS', $this->buyer);
    Livewire::test(EditCostEstimate::class, ['record' => $estimate->id])->callAction('saveAndDownloadProforma')
        ->assertHasNoFormErrors()->assertNotified('Proforma ready')->assertFileDownloaded();
    expect(Proforma::sole()->items()->sole()->cost_estimate_id)->toEqual($estimate->id);
});

it('confirms from the form and redirects to the linked order', function (): void {
    $estimate = jobEstimate('PERFECT', $this->buyer);
    $page = Livewire::test(EditCostEstimate::class, ['record' => $estimate->id])->callAction('confirmAndCreateOrder')->assertHasNoFormErrors();
    $page->assertRedirect(SalesOrderResource::getUrl('view', ['record' => SalesOrder::sole()]));
    expect(JobOrder::sole()->components)->toHaveCount(2);
});

it('rejects closed and past-due quotations before an order or ticket is inserted', function (string $status, int $days, string $expected): void {
    $quote = app(CostEstimateService::class)->createProforma(jobEstimate('LABELS', $this->buyer));
    $quote->update(['status' => $status, 'issue_date' => today()->subMonth(), 'expiry_date' => today()->addDays($days)]);
    $counts = [SalesOrder::count(), JobOrder::count()];
    expect(fn () => app(ProformaWorkflowService::class)->convert($quote))->toThrow(ValidationException::class);
    expect($quote->fresh()->status)->toBe($expected)
        ->and([SalesOrder::count(), JobOrder::count()])->toBe($counts);
})->with([['draft', -1, 'expired'], ['sent', -1, 'expired'], ['rejected', 2, 'rejected']]);

it('uses a walk-in customer for direct orders and supports repeating the same request', function (): void {
    $estimate = jobEstimate('LABELS', $this->buyer);
    $estimate->update(['partner_id' => null]);
    $workflow = app(ProformaWorkflowService::class);
    $order = $workflow->confirm($estimate);
    expect($order->partner->name)->toBe('Walk-In Customer')
        ->and($workflow->confirm($estimate)->is($order))->toBeTrue()
        ->and($order->jobOrders()->sole()->partner_id)->toEqual($order->partner_id);
});

it('checks customer consistency before converting and protects against partial bundles', function (): void {
    $a = jobEstimate('PERFECT', $this->buyer);
    $b = jobEstimate('LABELS', Partner::factory()->create(['is_customer' => true]));
    $service = app(CostEstimateService::class);
    expect(fn () => $service->bundle([$a->id, $b->id]))->toThrow(ValidationException::class);
    expect($a->refresh()->status)->toBe('draft')->and(Proforma::count())->toBe(0);
    $b->update(['partner_id' => $this->buyer->id]);
    $bundle = $service->bundle([$a->id, $b->id]);
    expect($service->bundle([$a->id, $b->id])->is($bundle))->toBeTrue()
        ->and(fn () => $service->bundle([$a->id]))->toThrow(ValidationException::class)
        ->and(fn () => app(ProformaWorkflowService::class)->confirm($a))->toThrow(ValidationException::class);
});

it('keeps the quote open through the end of its validity date and preserves frozen totals', function (): void {
    $a = jobEstimate('PERFECT', $this->buyer);
    $b = jobEstimate('LABELS', $this->buyer);
    $quote = app(CostEstimateService::class)->bundle([$a->id, $b->id], ['expiry_date' => today()]);
    $quote->update(['status' => 'sent']);
    $quote->items()->where('cost_estimate_id', $b->id)->update(['quantity' => $b->quantity + 1]);
    $counts = [SalesOrder::count(), JobOrder::count(), SalesOrderItem::count()];
    expect(fn () => app(ProformaWorkflowService::class)->convert($quote))->toThrow(ValidationException::class);
    expect([SalesOrder::count(), JobOrder::count(), SalesOrderItem::count()])->toBe($counts)
        ->and($quote->refresh()->status)->toBe('sent');
    $quote->items()->where('cost_estimate_id', $b->id)->update(['quantity' => $b->quantity]);
    $order = app(ProformaWorkflowService::class)->convert($quote);
    expect($order->total)->toBe($quote->total)->and($quote->fresh()->status)->toBe('accepted');
});

it('shows quick presets and keeps handoff actions on the create screen', function (): void {
    $page = Livewire::test(CreateCostEstimate::class)
        ->assertActionVisible('saveAndDownloadProforma')->assertActionVisible('confirmAndCreateOrder')
        ->assertSee('Quick preset')->assertSee('Subtotal before VAT')
        ->call('applyPrintPreset', 'perfect')->assertSet('data.job_type', 'books')
        ->assertSet('data.services.product.width_mm', 148)->assertSet('data.services.product.height_mm', 210);
    expect(array_column(array_values($page->get('data.services.components')), 'role'))->toContain('cover', 'text');
});

it('creates and downloads from new estimate inputs without saving a separate draft first', function (): void {
    $estimate = jobEstimate('LABELS', $this->buyer);
    $payload = $estimate->only(['job_type', 'description', 'partner_id', 'quantity', 'deadline', 'services']);
    $page = Livewire::test(CreateCostEstimate::class)
        ->fillForm([...$payload, 'description' => 'Small batch of address labels'])
        ->callAction('saveAndDownloadProforma')
        ->assertHasNoFormErrors()
        ->assertFileDownloaded();
    $quote = Proforma::query()->where('partner_id', $this->buyer->id)->sole();
    $line = $quote->items()->sole();
    expect($line->cost_estimate_id)->not->toBe($estimate->id)
        ->and($line->description)->toBe('Small batch of address labels')
        ->and($line->quantity)->toEqual($estimate->quantity)
        ->and($line->costEstimate->status)->toBe('converted')
        ->and($quote->payment_terms)->not->toBeEmpty();
});

it('keeps the quoted balance when fractional unit prices cannot represent the exact net total', function (): void {
    $estimate = jobEstimate('LABELS', $this->buyer);
    $service = app(CostEstimateService::class);
    $estimate = $service->finalize($estimate);
    $estimate->updateQuietly(['subtotal' => 100.01, 'total' => 115.01, 'tax_amount' => 15, 'unit_price' => 0.050005]);
    $quote = $service->createProforma($estimate);
    $order = app(ProformaWorkflowService::class)->convert($quote);
    expect((float) $order->salesOrderItems()->sole()->total)->toBe(100.01)
        ->and((float) $order->total)->toBe(115.01)
        ->and((float) $order->tax_amount)->toBe(15.0);
});

it('bundles through the Proforma list and marks the draft as sent and then rejected', function (): void {
    $a = jobEstimate('PERFECT', $this->buyer);
    $b = jobEstimate('LABELS', $this->buyer);
    $page = Livewire::test(ListProformas::class)
        ->callAction('bundleEstimates', ['estimate_ids' => [$a->id, $b->id], 'expiry_date' => today()->addWeek()->toDateString(), 'payment_terms' => 'Thirty days'])
        ->assertHasNoActionErrors()->assertFileDownloaded();
    $quote = Proforma::query()->sole();
    expect($quote->items)->toHaveCount(2)->and($quote->status)->toBe('draft');
    $page->callTableAction('approve', $quote)->assertHasNoTableActionErrors();
    expect($quote->refresh()->status)->toBe('sent');
    $page->callTableAction('reject', $quote)->assertHasNoTableActionErrors();
    expect($quote->refresh()->status)->toBe('rejected')
        ->and($quote->salesOrder)->toBeNull()->and($quote->canCreateJobOrder())->toBeFalse();
});

it('preserves the exact package total on a direct order when the unit price is rounded', function (): void {
    $estimate = app(CostEstimateService::class)->finalize(jobEstimate('PACKAGES', $this->buyer));
    $estimate->updateQuietly(['quantity' => 30000, 'subtotal' => 100.01, 'tax_amount' => 15, 'total' => 115.01]);

    $order = app(ProformaWorkflowService::class)->confirm($estimate);

    expect((float) $order->salesOrderItems()->sole()->total)->toBe(100.01)
        ->and((float) $order->total)->toBe(115.01)
        ->and($order->jobOrders()->sole()->components)->toHaveCount(1);
});
