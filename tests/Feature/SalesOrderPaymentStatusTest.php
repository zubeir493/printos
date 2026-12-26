<?php

use App\Models\Partner;
use App\Models\Payment;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Accounting\CreatePaymentJournalEntry;
use App\Services\Accounting\VoidPaymentJournalEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
