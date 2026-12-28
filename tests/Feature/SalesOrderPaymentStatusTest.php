<?php

use App\Models\Partner;
use App\Models\Payment;
use App\Models\Proforma;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\CreatePaymentJournalEntry;
use App\Services\Accounting\VoidPaymentJournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('posts advances and final receipts once and reopens the balance on reversal', function (): void {
    $order = SalesOrder::create(['warehouse_id' => Warehouse::factory()->create()->id, 'partner_id' => Partner::factory()->customer()->create()->id, 'payment_mode' => 'credit', 'order_date' => today(), 'total' => 125, 'subtotal' => 125, 'status' => 'draft']);
    expect($order->refresh()->payment_status)->toBe('unpaid');
    foreach ([25 => 'partial', 100 => 'paid'] as $amount => $status) {
        $receipt = Payment::create(['sales_order_id' => $order->id, 'payment_date' => today(), 'amount' => $amount, 'method' => 'cash']);
        $journal = $receipt->journalEntries()->sole();
        expect($order->refresh()->payment_status)->toBe($status)
            ->and($receipt->payable->is($order))->toBeTrue()
            ->and((float) $journal->journalItems()->sum('debit'))->toBe((float) $amount)
            ->and((float) $journal->journalItems()->sum('credit'))->toBe((float) $amount);
    }
    app(VoidPaymentJournalEntry::class)->handle($receipt, 'Duplicated reference', User::factory()->create());
    expect($order->refresh()->payment_status)->toBe('partial')->and($order->balance)->toEqual(100);
});
it('reverts a receipt and its status on posting failure', function (): void {
    $order = SalesOrder::create(['warehouse_id' => Warehouse::factory()->create()->id, 'partner_id' => Partner::factory()->customer()->create()->id, 'payment_mode' => 'credit', 'order_date' => today(), 'total' => 125, 'subtotal' => 125, 'status' => 'draft']);
    $this->mock(CreatePaymentJournalEntry::class)->shouldReceive('handle')->once()->andThrow(new RuntimeException('Posting failed'));
    expect(fn () => Payment::create(['sales_order_id' => $order->id, 'payment_date' => today(), 'amount' => 25, 'method' => 'cash']))->toThrow(RuntimeException::class, 'Posting failed');
    expect($order->refresh()->payment_status)->toBe('unpaid')->and($order->payments()->exists())->toBeFalse();
});

it('accepts Ethiopian 2% WHT on full order settlement, rejects invalid WHT or overpayment, and casts foreign keys as integers', function (): void {
    $user = User::factory()->create();
    $partner = Partner::factory()->customer()->create();
    $proforma = Proforma::create([
        'partner_id' => $partner->id,
        'job_type' => 'labels',
        'issue_date' => today(),
        'expiry_date' => today()->addDays(15),
        'subtotal' => 1000,
        'tax_amount' => 0,
        'total' => 1000,
        'status' => 'draft',
    ]);
    $order = SalesOrder::create([
        'warehouse_id' => Warehouse::factory()->create()->id,
        'partner_id' => $partner->id,
        'proforma_id' => (string) $proforma->id,
        'created_by' => (string) $user->id,
        'payment_mode' => 'credit',
        'order_date' => today(),
        'total' => 1000,
        'subtotal' => 1000,
        'status' => 'draft',
    ]);

    expect($order->proforma_id)->toBeInt()->toBe($proforma->id)
        ->and($order->created_by)->toBeInt()->toBe($user->id);

    expect(fn () => Payment::create([
        'sales_order_id' => $order->id,
        'payment_date' => today(),
        'amount' => 1000.01,
        'withholding_amount' => 20.00,
        'method' => 'cash',
    ]))->toThrow(ValidationException::class);

    expect(fn () => Payment::create([
        'sales_order_id' => $order->id,
        'payment_date' => today(),
        'amount' => 1000.00,
        'withholding_amount' => -1.00,
        'method' => 'cash',
    ]))->toThrow(ValidationException::class);

    expect(fn () => Payment::create([
        'sales_order_id' => $order->id,
        'payment_date' => today(),
        'amount' => 500.00,
        'withholding_amount' => 600.00,
        'method' => 'cash',
    ]))->toThrow(ValidationException::class);

    $payment = Payment::create([
        'sales_order_id' => (string) $order->id,
        'payment_date' => today(),
        'amount' => 1000.00,
        'withholding_amount' => 20.00,
        'method' => 'cash',
    ]);

    expect($payment->sales_order_id)->toBeInt()->toBe($order->id)
        ->and($order->refresh()->balance)->toBe(0.0)
        ->and($order->payment_status)->toBe('paid');
});
