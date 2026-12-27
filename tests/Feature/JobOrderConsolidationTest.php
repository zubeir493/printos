<?php

use App\Models\Artwork;
use App\Models\Dispatch;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\JournalEntry;
use App\Models\LegacyJobOrderGroup;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\Proforma;
use App\Models\ProformaItem;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use App\Policies\JobOrderPolicy;
use App\Services\Accounting\VoidPaymentJournalEntry;
use App\Services\JobOrders\JobOrderWorkflow;
use App\Services\JobOrders\LogJobOrderProduction;
use App\Services\Proformas\ProformaWorkflowService;
use App\Services\SaveDispatch;
use App\UserRole;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

it('creates one order and one production ticket per quoted line and reconciles VAT', function () {
    $proforma = Proforma::factory()->create(['status' => 'sent', 'subtotal' => 0.03, 'tax_amount' => 0.01, 'total' => 0.04]);
    ProformaItem::factory()->for($proforma)->count(3)->create(['total' => 0.01, 'unit_price' => 0.01, 'quantity' => 1]);
    $jobs = app(ProformaWorkflowService::class)->createJobOrders($proforma);
    $order = $jobs->first()->salesOrder;
    expect($jobs)->toHaveCount(3)->and($jobs->pluck('sales_order_id')->unique()->all())->toBe([$order->id])
        ->and($order->salesOrderItems)->toHaveCount(3)
        ->and((float) $order->subtotal)->toBe(0.03)
        ->and((float) $order->tax_amount)->toBe(0.01)->and((float) $order->total)->toBe(0.04)->and($jobs->pluck('job_order_number')->unique())->toHaveCount(3)
        ->and(app(ProformaWorkflowService::class)->createJobOrders($proforma)->modelKeys())->toBe($jobs->modelKeys());
    expect(Schema::hasTable('job_order_tasks'))->toBeFalse();
    foreach (['artworks', 'text_files', 'dielines', 'material_requests', 'production_plan_items', 'dispatch_items'] as $table) {
        expect(Schema::hasColumn($table, 'job_order_id'))->toBeTrue()
            ->and(Schema::hasColumn($table, 'job_order_task_id'))->toBeFalse();
    }
});

it('rolls back an invalid multi-line conversion', function () {
    $proforma = Proforma::factory()->create(['status' => 'sent']);
    ProformaItem::factory()->for($proforma)->create(['quantity' => 1, 'unit_price' => 500, 'total' => 500]);
    expect(fn () => app(ProformaWorkflowService::class)->createJobOrders($proforma))->toThrow(ValidationException::class);
    expect(JobOrder::count())->toBe(0)->and($proforma->fresh()->status)->toBe('sent');
});

it('starts typist work and requires all deliverables before production', function () {
    $typist = User::factory()->create(['role' => UserRole::Typist]);
    $job = JobOrder::factory()->create(['deliverables' => [['type' => 'artwork', 'label' => 'Cover']]]);
    $job->update(['typist_id' => $typist->id]);
    expect((string) $job->fresh()->status)->toBe('design');
    expect(fn () => app(JobOrderWorkflow::class)->transition($job, 'production'))->toThrow(ValidationException::class);
    Artwork::create(['job_order_id' => $job->id, 'filename' => 'cover.pdf', 'deliverable' => 'Cover', 'is_approved' => true]);
    expect((string) $job->fresh()->status)->toBe('production');
});

it('completes client jobs in either production and payment order with one sale journal', function (bool $paidFirst) {
    $job = JobOrder::factory()->create(['status' => 'production', 'production_mode' => 'make_to_order', 'quantity' => 10]);
    $order = confirmedPrintOrder($job->partner_id ?? Partner::factory()->customer()->create()->id, 100);
    $job->update(['sales_order_id' => $order->id]);
    Notification::fake();
    $pay = fn () => Payment::factory()->create([
        'sales_order_id' => $order->id, 'partner_id' => $job->partner_id,
        'amount' => 100, 'withholding_amount' => 0, 'direction' => 'inbound', 'method' => 'cash', 'transaction_type' => 'customer_receipt',
    ]);
    if ($paidFirst) {
        $pay();
    }
    app(LogJobOrderProduction::class)->handle($job, Warehouse::factory()->create()->id, 10);
    if (! $paidFirst) {
        expect((string) $job->fresh()->status)->toBe('completed')->and($job->fresh()->production_completed_at)->not->toBeNull();
        $pay();
    }
    $job->syncCompletionStatus();
    expect((string) $job->fresh()->status)->toBe('completed')
        ->and(JournalEntry::where('source_type', SalesOrder::class)->where('source_id', $order->id)->count())->toBe(1);
    $journal = JournalEntry::where('source_type', SalesOrder::class)->firstOrFail();
    expect($journal->journalItems->sum('debit'))->toBe(100.0)->and($journal->journalItems->sum('credit'))->toBe(100.0);
})->with([true, false]);

it('completes an internal job without payments or a sales journal and uses selected output identity', function () {
    $job = JobOrder::factory()->create(['status' => 'production', 'production_mode' => 'make_to_stock', 'partner_id' => null, 'quantity' => 2]);
    $item = InventoryItem::factory()->create(['type' => 'finished_good', 'name' => 'Reusable Product']);
    app(LogJobOrderProduction::class)->handle($job, Warehouse::factory()->create()->id, 2, $item->id);
    expect($job->fresh()->sales_order_id)->toBeNull();
    expect((string) $job->fresh()->status)->toBe('completed')->and($job->fresh()->output_inventory_item_id)->toBe($item->id)
        ->and(JournalEntry::where('source_type', JobOrder::class)->count())->toBe(0);
});

it('reverses dispatch stock correctly when quantities and warehouses change and on deletion', function () {
    $job = JobOrder::factory()->create(['status' => 'production', 'production_mode' => 'make_to_order', 'quantity' => 10]);
    $first = Warehouse::factory()->create();
    $second = Warehouse::factory()->create();
    app(LogJobOrderProduction::class)->handle($job, $first->id, 5);
    app(LogJobOrderProduction::class)->handle($job, $second->id, 5);
    $dispatch = Dispatch::factory()->create(['job_order_id' => $job->id, 'warehouse_id' => $first->id]);
    app(SaveDispatch::class)->handle($dispatch, 3);
    $dispatch->update(['warehouse_id' => $second->id]);
    app(SaveDispatch::class)->handle($dispatch, 4);
    expect((float) InventoryBalance::where('warehouse_id', $first->id)->where('inventory_item_id', $job->fresh()->output_inventory_item_id)->value('quantity_on_hand'))->toBe(5.0)
        ->and((float) InventoryBalance::where('warehouse_id', $second->id)->where('inventory_item_id', $job->fresh()->output_inventory_item_id)->value('quantity_on_hand'))->toBe(1.0);
    $dispatch->delete();
    expect((float) InventoryBalance::where('warehouse_id', $second->id)->where('inventory_item_id', $job->fresh()->output_inventory_item_id)->value('quantity_on_hand'))->toBe(5.0);
});

it('blocks negative output, manual premature completion and changing an output product', function () {
    $job = JobOrder::factory()->create(['status' => 'production', 'production_mode' => 'make_to_stock', 'quantity' => 10]);
    $warehouse = Warehouse::factory()->create();
    expect(fn () => app(LogJobOrderProduction::class)->handle($job, $warehouse->id, -1))->toThrow(ValidationException::class);
    expect(fn () => app(JobOrderWorkflow::class)->transition($job, 'completed'))->toThrow(ValidationException::class);
    app(LogJobOrderProduction::class)->handle($job, $warehouse->id, 1);
    $differentItem = InventoryItem::factory()->create(['type' => 'finished_good']);
    expect(fn () => app(LogJobOrderProduction::class)->handle($job, $warehouse->id, 1, $differentItem->id))->toThrow(ValidationException::class);
});

it('reopens a completed job when a required approval is revoked', function () {
    $job = JobOrder::factory()->create(['status' => 'design', 'quantity' => 2, 'production_mode' => 'make_to_stock', 'deliverables' => [['type' => 'artwork', 'label' => 'Cover']]]);
    $artwork = Artwork::create(['job_order_id' => $job->id, 'filename' => 'cover.pdf', 'deliverable' => 'Cover', 'is_approved' => true]);
    $warehouse = Warehouse::factory()->create();
    app(LogJobOrderProduction::class)->handle($job, $warehouse->id, 2);
    expect((string) $job->fresh()->status)->toBe('completed');
    $artwork->update(['is_approved' => false]);
    expect((string) $job->fresh()->status)->toBe('production')->and($job->fresh()->completed_at)->toBeNull();
    expect(fn () => app(LogJobOrderProduction::class)->handle($job, $warehouse->id, 1))->toThrow(ValidationException::class);
    $artwork->update(['is_approved' => true]);
    expect((string) $job->fresh()->status)->toBe('completed');
});

it('rolls back dispatch edits that exceed warehouse stock', function () {
    $job = JobOrder::factory()->create(['status' => 'production', 'quantity' => 10]);
    $warehouse = Warehouse::factory()->create();
    app(LogJobOrderProduction::class)->handle($job, $warehouse->id, 5);
    $dispatch = Dispatch::factory()->create(['job_order_id' => $job->id, 'warehouse_id' => $warehouse->id]);
    app(SaveDispatch::class)->handle($dispatch, 3);
    expect(fn () => app(SaveDispatch::class)->handle($dispatch, 6))->toThrow(ValidationException::class);
    expect((float) $dispatch->dispatchItems()->sum('quantity'))->toBe(3.0)
        ->and((float) InventoryBalance::where('warehouse_id', $warehouse->id)->where('inventory_item_id', $job->fresh()->output_inventory_item_id)->value('quantity_on_hand'))->toBe(2.0);
});

it('preserves accepted source prices when VAT settings change', function () {
    $proforma = Proforma::factory()->create(['status' => 'sent', 'subtotal' => 100, 'tax_amount' => 15, 'total' => 115]);
    ProformaItem::factory()->for($proforma)->create(['total' => 100, 'unit_price' => 100, 'quantity' => 1]);
    $job = app(ProformaWorkflowService::class)->createJobOrders($proforma)->first();
    Setting::getSettings()->update(['vat_enabled' => false]);
    $job->update(['instructions' => 'Approved copy']);
    expect((float) $job->salesOrder->total)->toBe(115.0);
    expect($job->isFillable('subtotal'))->toBeFalse()->and($job->toArray())->not->toHaveKey('total');
});

it('limits assigned staff to their jobs and reserves stock and billing actions', function () {
    $designer = User::factory()->create(['role' => UserRole::Design]);
    $typist = User::factory()->create(['role' => UserRole::Typist]);
    $job = JobOrder::factory()->create(['designer_id' => $designer->id, 'typist_id' => $typist->id]);
    $policy = new JobOrderPolicy;
    expect($policy->view($designer, $job))->toBeTrue()->and($policy->view($typist, $job))->toBeTrue()
        ->and($policy->view(User::factory()->create(['role' => UserRole::Design]), $job))->toBeFalse()
        ->and($designer->can('recordPayment', [$job, 'pay']))->toBeFalse()->and($policy->logProduction($typist, $job))->toBeFalse();
});

it('reopens the balance of a paid order after payment voiding and does not duplicate its sale on repayment', function () {
    $job = JobOrder::factory()->create(['status' => 'production', 'quantity' => 1]);
    app(LogJobOrderProduction::class)->handle($job, Warehouse::factory()->create()->id, 1);
    $order = confirmedPrintOrder($job->partner_id ?? Partner::factory()->customer()->create()->id, 100);
    $job->update(['sales_order_id' => $order->id]);
    $attributes = ['sales_order_id' => $order->id, 'partner_id' => $job->partner_id,
        'amount' => 100, 'withholding_amount' => 0, 'direction' => 'inbound', 'method' => 'cash', 'transaction_type' => 'customer_receipt'];
    $payment = Payment::factory()->create($attributes);
    expect((string) $job->fresh()->status)->toBe('completed');
    app(VoidPaymentJournalEntry::class)->handle($payment, 'Correction');
    expect((string) $job->fresh()->status)->toBe('completed')->and($order->fresh()->balance)->toBe(100.0);
    Payment::factory()->create($attributes);
    expect((string) $job->fresh()->status)->toBe('completed')
        ->and(JournalEntry::where('source_type', SalesOrder::class)->where('source_id', $order->id)->count())->toBe(1);
});

it('converts legacy tasks while retaining parent billing and task references', function (): void {
    $job = JobOrder::factory()->create([
        'subtotal' => 100,
        'tax_amount' => 15,
        'total' => 115,
        'advance_amount' => 10,
        'advance_paid' => true,
    ]);
    DB::table('job_orders')->where('id', $job->id)->update(['subtotal' => 100, 'tax_amount' => 15, 'total' => 115, 'advance_amount' => 10, 'advance_paid' => true]);
    $tasklessParent = JobOrder::factory()->create(['subtotal' => 25, 'tax_amount' => 0, 'total' => 25]);

    if (Schema::hasTable('legacy_job_order_tasks')) {
        Schema::disableForeignKeyConstraints();
        Schema::drop('legacy_job_order_tasks');
        Schema::enableForeignKeyConstraints();
    }

    Schema::create('job_order_tasks', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('job_order_id')->constrained()->cascadeOnDelete();
        $table->string('name');
        $table->integer('quantity');
        $table->decimal('task_cost', 12, 2);
        $table->json('paper')->nullable();
        $table->json('deliverables')->nullable();
        $table->string('status')->default('draft');
        $table->string('size')->nullable();
        $table->text('instructions')->nullable();
        $table->foreignId('designer_id')->nullable()->constrained('users')->nullOnDelete();
        $table->foreignId('typist_id')->nullable()->constrained('users')->nullOnDelete();
        $table->timestamps();
    });

    foreach (['dispatch_items', 'artworks'] as $tableName) {
        if (! Schema::hasColumn($tableName, 'legacy_job_order_task_id')) {
            Schema::table($tableName, function (Blueprint $table): void {
                $table->unsignedBigInteger('legacy_job_order_task_id')->nullable();
            });
        }
    }

    $firstTaskId = DB::table('job_order_tasks')->insertGetId([
        'job_order_id' => $job->id, 'name' => 'Cover design', 'quantity' => 1, 'task_cost' => 40,
        'status' => 'design', 'size' => 'A4', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $secondTaskId = DB::table('job_order_tasks')->insertGetId([
        'job_order_id' => $job->id, 'name' => 'Book printing', 'quantity' => 500, 'task_cost' => 60,
        'status' => 'production', 'size' => 'A4', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $dispatch = Dispatch::factory()->create([
        'job_order_id' => $job->id,
        'warehouse_id' => Warehouse::factory()->create()->id,
    ]);
    $dispatchItemId = DB::table('dispatch_items')->insertGetId([
        'dispatch_id' => $dispatch->id, 'job_order_id' => $job->id, 'legacy_job_order_task_id' => $secondTaskId,
        'quantity' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $artworkId = DB::table('artworks')->insertGetId([
        'job_order_id' => $job->id, 'legacy_job_order_task_id' => $secondTaskId,
        'filename' => 'legacy-cover.pdf', 'is_approved' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $payment = Payment::factory()->create(['amount' => 30, 'partner_id' => $job->partner_id, 'direction' => 'inbound', 'method' => 'cash']);
    DB::table('payments')->where('id', $payment->id)->update([
        'payable_type' => JobOrder::class,
        'payable_id' => $job->id,
    ]);

    $migration = require database_path('migrations/2026_10_13_121614_consolidate_job_order_tasks.php');
    $migration->up();

    $group = LegacyJobOrderGroup::query()->where('legacy_parent_id', $job->id)->firstOrFail();
    $jobs = JobOrder::query()->where('legacy_job_order_group_id', $group->id)->orderBy('id')->get();
    $convertedSecondTask = JobOrder::query()->where('name', 'Book printing')->firstOrFail();
    expect($jobs)->toHaveCount(2)
        ->and($convertedSecondTask->id)->not->toBe($secondTaskId)
        ->and($convertedSecondTask->quantity)->toBe(500)
        ->and((float) DB::table('job_orders')->whereIn('id', $jobs->modelKeys())->sum('subtotal'))->toBe(100.0)
        ->and((float) DB::table('job_orders')->whereIn('id', $jobs->modelKeys())->sum('tax_amount'))->toBe(15.0)
        ->and((float) DB::table('legacy_job_order_payment_allocations')->where('payment_id', $payment->id)->sum('amount'))->toBe(30.0)
        ->and((float) $group->original_data['total'])->toBe(115.0)
        ->and(DB::table('legacy_job_order_items')->where('legacy_task_id', $firstTaskId)->value('job_order_id'))->toBe($job->id)
        ->and(DB::table('dispatch_items')->where('id', $dispatchItemId)->value('job_order_id'))->toBe($convertedSecondTask->id)
        ->and(DB::table('artworks')->where('id', $artworkId)->value('job_order_id'))->toBe($convertedSecondTask->id)
        ->and(Schema::hasTable('job_order_tasks'))->toBeFalse()
        ->and(Schema::hasTable('legacy_job_order_tasks'))->toBeTrue()
        ->and(JobOrder::findOrFail($tasklessParent->id)->name)->toBe('Legacy order '.$tasklessParent->job_order_number);
});

function confirmedPrintOrder(?int $partnerId, float $amount): SalesOrder
{
    $order = SalesOrder::create(['order_date' => today(), 'warehouse_id' => Warehouse::factory()->create()->id, 'partner_id' => $partnerId, 'subtotal' => $amount, 'total' => $amount, 'status' => 'draft', 'payment_mode' => 'credit']);
    $order->update(['status' => 'confirmed']);

    return $order;
}
