<?php

use App\Filament\Finance\Widgets\HighRiskReceivables;
use App\Filament\Resources\ActivityLogs\ActivityLogResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\SalesOrders\Actions\SalesOrderActions;
use App\Mail\CustomerReminderMail;
use App\Models\EmailLog;
use App\Models\Invoice;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Notifications\GoodsReceiptPostedNotification;
use App\Notifications\LeaveRequestDecisionNotification;
use App\Notifications\PaymentReceivedNotification;
use App\Notifications\PurchaseOrderApprovedNotification;
use App\Notifications\SalesOrderCreatedNotification;
use App\Services\InvoiceGeneratorService;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('standalone invoice issuance and legacy document screens are retired', function (): void {
    expect(class_exists(InvoiceResource::class, false) || is_file(app_path('Filament/Resources/Invoices/InvoiceResource.php')))->toBeFalse();
    expect(is_file(app_path('Filament/Resources/Invoices/Pages/ListInvoices.php')))->toBeFalse();
});

test('orders expose their fiscal receipt and linked payments instead of customer invoice generation', function (): void {
    $order = releaseInvoiceOrder(Partner::factory()->create(['is_customer' => true]));
    $order->update(['fiscal_receipt_number' => 'FISC-1001']);
    expect($order->fresh()->fiscal_receipt_number)->toBe('FISC-1001')
        ->and(method_exists(SalesOrderActions::class, 'invoice'))->toBeFalse();
});

test('an order reference is stored without queuing an invoice email', function (): void {
    Mail::fake();
    $order = releaseInvoiceOrder(Partner::factory()->create(['is_customer' => true]));
    $order->update(['fiscal_receipt_number' => 'FS-0224']);
    Mail::assertNothingSent();
    Mail::assertNothingQueued();
});

test('the retired invoice edit page cannot change status', function (): void {
    $invoice = releaseDraftInvoice(['is_customer' => true]);
    expect(is_file(app_path('Filament/Resources/Invoices/Pages/EditInvoice.php')))->toBeFalse()->and($invoice->fresh()->status)->toBe('draft');
});

test('retiring customer billing leaves archived documents available for historical queries', function (): void {
    $invoice = releaseDraftInvoice(['is_customer' => true]);
    expect(Invoice::findOrFail($invoice->id)->invoice_number)->toBe($invoice->invoice_number);
});

test('invoice table email actions are retired for all roles', function (): void {
    expect(is_file(app_path('Filament/Resources/Invoices/Tables/InvoicesTable.php')))->toBeFalse();
});
test('invoice download urls use the stored file path when present', function (): void {
    $url = app(InvoiceGeneratorService::class)->getInvoiceDownloadUrl(
        'custom/manuals/manual-invoice.pdf',
        'manual-invoice.pdf',
    );

    expect($url)->toContain('custom/manuals/manual-invoice.pdf')
        ->not->toContain('invoices/manual-invoice.pdf');
});

function releaseInvoiceOrder(Partner $partner): SalesOrder
{
    return SalesOrder::create([
        'partner_id' => $partner->id,
        'warehouse_id' => Warehouse::factory()->create()->id,
        'order_date' => today(),
        'subtotal' => 100,
        'total' => 100,
        'status' => SalesOrder::STATUS_SUBMITTED,
    ]);
}

/** @param array{email: string} $partnerAttributes */
function releaseDraftInvoice(array $partnerAttributes): Invoice
{
    $partner = Partner::factory()->create($partnerAttributes);

    return Invoice::create([
        'invoice_type' => 'sales',
        'partner_id' => $partner->id,
        'order_type' => 'sales_order',
        'order_id' => releaseInvoiceOrder($partner)->id,
        'invoice_date' => today(),
        'due_date' => today()->addDays(30),
        'subtotal' => 100,
        'tax_amount' => 0,
        'total_amount' => 100,
        'filename' => 'draft-invoice.pdf',
        'file_path' => 'invoices/draft-invoice.pdf',
        'status' => 'draft',
        'email_recipient' => null,
        'emailed_at' => null,
    ]);
}

test('high risk receivables aggregates multiple order balances without full group by errors', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());

    $this->actingAs(User::factory()->create([
        'role' => UserRole::Finance,
    ]));

    $partner = Partner::create([
        'name' => 'Multi Order Customer',
        'email' => 'multi@example.com',
        'is_customer' => true,
    ]);

    $warehouse = Warehouse::factory()->create();

    $firstOrder = SalesOrder::create([
        'warehouse_id' => $warehouse->id,
        'partner_id' => $partner->id,
        'order_date' => now()->subDays(70),
        'subtotal' => 1000,
        'tax_amount' => 0,
        'total' => 1000,
        'status' => 'completed',
    ]);

    SalesOrder::create([
        'warehouse_id' => $warehouse->id,
        'partner_id' => $partner->id,
        'order_date' => now()->subDays(55),
        'subtotal' => 500,
        'tax_amount' => 0,
        'total' => 500,
        'status' => 'completed',
    ]);

    Payment::withoutEvents(fn () => Payment::create([
        'payment_number' => 'PAY-000001',
        'partner_id' => $partner->id,
        'payment_date' => now()->subDays(10),
        'amount' => 300,
        'direction' => 'inbound',
        'method' => 'cash',
        'payable_type' => SalesOrder::class,
        'payable_id' => $firstOrder->id,
    ]));

    Livewire::test(HighRiskReceivables::class)
        ->assertCanSeeTableRecords([$partner])
        ->assertTableColumnStateSet('total_balance', '1200.0000', $partner);
});

test('the high risk receivables reminder action sends a reminder email to the customer', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());

    $this->actingAs(User::factory()->create([
        'role' => UserRole::Finance,
    ]));

    Mail::fake();

    $partner = Partner::create([
        'name' => 'Aging Customer',
        'email' => 'aging@example.com',
        'phone' => '0922222222',
        'address' => 'Old Road',
        'is_customer' => true,
    ]);

    SalesOrder::create([
        'warehouse_id' => Warehouse::factory()->create()->id,
        'partner_id' => $partner->id,
        'order_date' => now()->subDays(60),
        'subtotal' => 200,
        'total' => 200,
        'status' => 'completed',
    ]);

    Livewire::test(HighRiskReceivables::class)
        ->callTableAction('remind', $partner);

    Mail::assertQueued(CustomerReminderMail::class, function (CustomerReminderMail $mail) use ($partner): bool {
        return $mail->hasTo($partner->email);
    });

    expect(EmailLog::count())->toBe(1);
});

test('activity logs are visible only to admins', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());

    $this->actingAs(User::factory()->create([
        'role' => UserRole::Finance,
    ]));

    expect(ActivityLogResource::canViewAny())->toBeFalse();

    $this->actingAs(User::factory()->create([
        'role' => UserRole::Admin,
    ]));

    expect(ActivityLogResource::canViewAny())->toBeTrue();
});

test('release workflow notifications are queued after database commits', function (string $notificationClass): void {
    expect((new ReflectionClass($notificationClass))->newInstanceWithoutConstructor())
        ->toBeInstanceOf(ShouldQueueAfterCommit::class);
})->with([
    SalesOrderCreatedNotification::class,
    PurchaseOrderApprovedNotification::class,
    PaymentReceivedNotification::class,
    GoodsReceiptPostedNotification::class,
    LeaveRequestDecisionNotification::class,
]);
