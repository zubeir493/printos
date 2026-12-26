<?php

use App\Filament\Resources\Payments\Pages\CreatePayment;
use App\Filament\Resources\SalesOrders\Pages\CreateSalesOrder;
use App\Filament\Resources\SalesOrders\Pages\ViewSalesOrder;
use App\Filament\Resources\SalesOrders\RelationManagers\PaymentsRelationManager;
use App\Filament\Resources\SalesOrders\RelationManagers\SalesOrderItemsRelationManager;
use App\Models\JobOrder;
use App\Models\JournalEntry;
use App\Models\Partner;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\JobOrders\CreateJobTicket;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function directPrintLine(): SalesOrderItem
{
    $order = SalesOrder::create(['partner_id' => Partner::factory()->customer()->create()->id, 'order_date' => today(), 'warehouse_id' => Warehouse::factory()->create()->id, 'payment_mode' => 'credit', 'status' => 'draft']);

    return $order->salesOrderItems()->create(['description' => 'Field guide', 'unit_price' => 125.50, 'quantity' => 100]);
}

it('issues a single linked ticket from a custom line without stock or a quotation', function (): void {
    $item = directPrintLine();
    $creator = app(CreateJobTicket::class);
    $job = $creator->handle($item);
    expect($job->sales_order_id)->toEqual($item->sales_order_id)
        ->and($job->sales_order_item_id)->toEqual($item->id)
        ->and($job->cost_estimate_id)->toBeNull()
        ->and($job->salesOrder->proforma_id)->toBeNull()
        ->and($job->components->sole()->name)->toBe('Main')
        ->and($job->quantity)->toBe(100)
        ->and($creator->handle($item)->is($job))->toBeTrue()
        ->and(JournalEntry::where('source_type', SalesOrder::class)->count())->toBe(1)
        ->and(StockMovement::where('reference_type', SalesOrder::class)->exists())->toBeFalse();
});

it('rolls back confirmation, posting and the first part if a subsequent part is invalid', function (): void {
    $item = directPrintLine();
    expect(fn () => app(CreateJobTicket::class)->handle($item, ['components' => [['name' => 'Cover', 'net_sheets' => 100], ['name' => '', 'net_sheets' => 100]]]))->toThrow(ValidationException::class);
    expect($item->salesOrder->fresh()->status)->toBe('draft')
        ->and(JobOrder::count())->toBe(0)
        ->and(JournalEntry::where('source_type', SalesOrder::class)->count())->toBe(0);
});

it('takes a direct print order through the Orders screen, issues its ticket and records a deposit', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $customer = Partner::factory()->create(['is_customer' => true]);
    Livewire::test(CreateSalesOrder::class)->fillForm([
        'partner_id' => $customer->id,
        'payment_mode' => 'credit',
        'order_date' => today()->toDateString(),
        'due_date' => today()->addMonth()->toDateString(),
        'salesOrderItems' => [
            ['description' => 'Field guide', 'quantity' => 100, 'unit_price' => 125.50, 'total' => 12550],
        ],
    ])->call('create')->assertHasNoFormErrors();
    $order = SalesOrder::sole();
    $line = $order->salesOrderItems()->sole();
    expect($order->status)->toBe('confirmed')->and((float) $order->total)->toBe(14432.5);
    $manager = ['ownerRecord' => $order, 'pageClass' => ViewSalesOrder::class];
    $part = ['net_sheets' => 100, 'waste_sheets' => 5, 'ups' => 1, 'colors_front' => 4, 'colors_back' => 1];
    Livewire::test(SalesOrderItemsRelationManager::class, $manager)
        ->assertTableActionVisible('createJobTicket', $line)
        ->callTableAction('createJobTicket', $line, [
            'job_type' => 'books', 'priority' => 'urgent', 'size' => 'A5',
            'production_due_date' => today()->addWeek()->toDateString(),
            'components' => [['name' => 'Cover', ...$part], ['name' => 'Text', ...$part]],
        ])->assertHasNoTableActionErrors();
    $job = $order->jobOrders()->sole();
    expect($job->sales_order_item_id)->toEqual($line->id)
        ->and($job->components->pluck('name')->all())->toBe(['Cover', 'Text']);
    Livewire::test(PaymentsRelationManager::class, $manager)
        ->assertTableActionVisible('create')
        ->callTableAction('create', data: ['amount' => 500, 'method' => 'cash', 'payment_date' => today()->toDateString(), 'withholding_amount' => 0])
        ->assertHasNoTableActionErrors();
    expect($order->refresh()->payment_status)->toBe('partial')->and($order->payments()->sole()->sales_order_id)->toEqual($order->id);
});

it('applies a receipt entered in Finance to the selected customer order', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Finance]));
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $line = directPrintLine();
    $order = $line->salesOrder;
    Livewire::test(CreatePayment::class)
        ->fillForm([
            'partner_id' => $order->partner_id, 'sales_order_id' => $order->id,
            'amount' => 50, 'method' => 'cash', 'payment_date' => today()->toDateString(),
        ])->call('create')->assertHasNoFormErrors();
    expect($order->fresh()->payment_status)->toBe('partial')
        ->and($order->payments()->sole()->journalEntries()->count())->toBe(1);
});
