<?php

use App\Enums\PaymentTransactionType;
use App\Filament\Resources\JobOrders\Actions\JobOrderActions;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\PurchaseOrders\Actions\PurchaseOrderActions;
use App\Filament\Resources\SalesOrders\Actions\SalesOrderActions;
use App\Filament\Resources\SalesOrders\Pages\ListSalesOrders;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\UserRole;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('file uploads are globally protected against submitted path tampering', function (): void {
    expect(file_get_contents(app_path('Providers/AppServiceProvider.php')))
        ->toContain('FileUpload::configureUsing')
        ->toContain('preventFilePathTampering()');
});

test('posted financial records cannot be bulk deleted from list tables', function (string $page): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());

    $this->actingAs(User::factory()->create([
        'role' => UserRole::Finance,
    ]));

    Livewire::test($page)
        ->assertActionDoesNotExist(TestAction::make('delete')->table()->bulk());
})->with([
    'payments' => [ListPayments::class],
    'orders' => [ListSalesOrders::class],
]);

test('core order list tables do not expose destructive bulk deletes', function (string $path): void {
    expect(file_get_contents(base_path($path)))
        ->not->toContain('DeleteBulkAction::make');
})->with([
    'job orders' => ['app/Filament/Resources/JobOrders/Tables/JobOrdersTable.php'],
    'sales orders' => ['app/Filament/Resources/SalesOrders/Tables/SalesOrdersTable.php'],
    'purchase orders' => ['app/Filament/Resources/PurchaseOrders/Tables/PurchaseOrdersTable.php'],
]);

test('payment void audit metadata is persisted', function (): void {
    $payment = Payment::factory()->create();
    $user = User::factory()->create();

    $payment->update([
        'voided_at' => now(),
        'voided_by' => $user->id,
        'void_reason' => 'Compliance reversal',
    ]);

    expect($payment->fresh())
        ->voided_by->toBe($user->id)
        ->void_reason->toBe('Compliance reversal');
});

test('order payment status is computed and protected from manual editing', function (): void {
    expect((new SalesOrder)->isFillable('payment_status'))->toBeFalse()
        ->and(method_exists(JobOrderActions::class, 'pay'))->toBeFalse()
        ->and(method_exists(JobOrderActions::class, 'invoice'))->toBeFalse();
});
test('high-risk uploads declare type and size limits', function (string $path): void {
    $contents = file_get_contents(base_path($path));

    expect($contents)
        ->toContain('FileUpload::make')
        ->toContain('acceptedFileTypes')
        ->toContain('maxSize');
})->with([
    'artworks' => ['app/Filament/Resources/Artworks/Schemas/ArtworkForm.php'],
    'bids' => ['app/Filament/Resources/Bids/Schemas/BidForm.php'],
    'journal attachments' => ['app/Filament/Resources/JournalEntries/Schemas/JournalEntryForm.php'],
]);

test('attendance imports declare csv file validation limits', function (): void {
    expect(file_get_contents(base_path('app/Filament/Resources/AttendanceSegments/Pages/ManageAttendanceSegments.php')))
        ->toContain("ImportAction::make('importAttendanceCsv')")
        ->toContain('fileRules')
        ->toContain("File::types(['csv', 'txt'])->max(10240)");
});

test('order payment actions reject payments above the current balance even with a stale record', function (string $kind): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $partner = Partner::factory()->create(['is_customer' => true, 'is_supplier' => true]);
    if ($kind === 'job') {
        expect(method_exists(JobOrderActions::class, 'pay'))->toBeFalse();

        return;
    } elseif ($kind === 'purchase') {
        $record = PurchaseOrder::withoutEvents(fn () => PurchaseOrder::create([
            'po_number' => 'PO-STALE', 'partner_id' => $partner->id, 'order_date' => today(), 'subtotal' => 100, 'total' => 100, 'status' => 'approved',
        ]));
        $action = PurchaseOrderActions::pay();
    } else {
        $record = SalesOrder::withoutEvents(fn () => SalesOrder::create([
            'order_number' => 'SO-STALE', 'partner_id' => $partner->id, 'warehouse_id' => Warehouse::factory()->create()->id,
            'order_date' => today(), 'subtotal' => 100, 'total' => 100, 'status' => 'submitted', 'payment_mode' => 'credit',
        ]));
        $action = SalesOrderActions::pay();
    }
    Payment::factory()->create(['transaction_type' => $kind === 'purchase' ? PaymentTransactionType::SUPPLIER_PAYMENT->value : PaymentTransactionType::CUSTOMER_RECEIPT->value, 'payable_type' => $record::class, 'payable_id' => $record->id, 'amount' => 80,
        'partner_id' => $record->partner_id, 'direction' => $kind === 'purchase' ? 'outbound' : 'inbound', 'method' => 'cash']);
    $record->setAttribute('payments_sum_amount', 0);
    ($action->getActionFunction())($record, ['amount' => 30, 'method' => 'cash', 'payment_date' => today()->toDateString()]);
    expect(Payment::query()->where('payable_type', $record::class)->where('payable_id', $record->id)->count())->toBe(1);
    expect((float) $record->fresh()->balance)->toBe(20.0);
})->with(['job tickets reject billing actions' => 'job', 'sales order table payments' => 'sale', 'sales order view payments' => 'sale-view', 'purchase order table payments' => 'purchase']);
