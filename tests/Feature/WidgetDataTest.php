<?php

use App\Filament\Design\Widgets\ArtworkPipelineWidget;
use App\Filament\Design\Widgets\DesignSLAStats;
use App\Filament\Finance\Widgets\CashflowActivityWidget;
use App\Filament\Production\Widgets\FloorEfficiencyStats;
use App\Filament\Resources\PurchaseOrders\Pages\ListPurchaseOrders;
use App\Filament\Retail\Widgets\RetailCounterStats;
use App\Filament\Widgets\AdminHealthStats;
use App\Filament\Widgets\BankBalanceMixWidget;
use App\Filament\Widgets\JobOrdersStatsWidget;
use App\Filament\Widgets\OperationalBottlenecksWidget;
use App\Models\Artwork;
use App\Models\Bank;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function invokeWidgetMethod(object $widget, string $method): mixed
{
    $reflection = new ReflectionMethod($widget, $method);
    $reflection->setAccessible(true);

    return $reflection->invoke($widget);
}

function widgetStatsByLabel(object $widget): array
{
    return collect(invokeWidgetMethod($widget, 'getStats'))
        ->mapWithKeys(fn ($stat): array => [$stat->getLabel() => $stat])
        ->all();
}

test('design stats use design task queue data instead of active job orders', function () {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $activeJobOrder = JobOrder::factory()->create(['status' => 'design']);
    JobOrder::factory()->create(['status' => 'draft']);

    tap($activeJobOrder, fn (JobOrder $record) => $record->updateQuietly([

        'name' => 'Needs artwork',
        'quantity' => 1,
        'subtotal' => 100,
        'status' => 'design',
    ]));

    JobOrder::factory()->create(array_merge($activeJobOrder->only(['cost_calc_file', 'partner_id', 'job_type', 'production_mode', 'services', 'submission_date', 'due_date', 'remarks']), [

        'name' => 'Already complete',
        'quantity' => 1,
        'subtotal' => 100,
        'status' => 'completed',
    ]));

    $stats = widgetStatsByLabel(new DesignSLAStats);

    expect($stats['In design']->getValue())->toBe(1);
    expect($stats)->toHaveKeys(['Proofs due today', 'Overdue proofs', 'Artwork approvals']);
    expect($stats)->not->toHaveKey('Pending Internal Approval');
});

test('artwork pipeline separates missing uploads from approval stages', function () {
    $jobOrder = JobOrder::factory()->create(['status' => 'design']);

    tap($jobOrder, fn (JobOrder $record) => $record->updateQuietly([

        'name' => 'Waiting upload',
        'quantity' => 1,
        'subtotal' => 100,
        'status' => 'design',
    ]));

    $pendingTask = JobOrder::factory()->create(array_merge($jobOrder->only(['cost_calc_file', 'partner_id', 'job_type', 'production_mode', 'services', 'submission_date', 'due_date', 'remarks']), [

        'name' => 'Pending approval',
        'quantity' => 1,
        'subtotal' => 100,
        'status' => 'design',
    ]));

    $approvedTask = JobOrder::factory()->create(array_merge($jobOrder->only(['cost_calc_file', 'partner_id', 'job_type', 'production_mode', 'services', 'submission_date', 'due_date', 'remarks']), [

        'name' => 'Approved artwork',
        'quantity' => 1,
        'subtotal' => 100,
        'status' => 'production',
    ]));

    Artwork::create([
        'job_order_id' => $pendingTask->id,
        'filename' => 'pending.pdf',
        'is_approved' => false,
    ]);

    Artwork::create([
        'job_order_id' => $approvedTask->id,
        'filename' => 'approved.pdf',
        'is_approved' => true,
    ]);

    $data = invokeWidgetMethod(new ArtworkPipelineWidget, 'getData')->toArray();

    expect(collect($data['items'])->pluck('value', 'label')->all())->toBe([
        'Waiting upload' => 1.0,
        'Awaiting approval' => 1.0,
        'Approved' => 1.0,
    ]);
});

test('bank balance mix widget reports active bank balances and is available to administrators and finance users', function () {
    Bank::create([
        'name' => 'Main',
        'code' => 'MAIN',
        'account_number' => '1001',
        'account_holder_name' => 'PrintOS',
        'bank_name' => 'Awash',
        'current_balance' => 1500,
        'status' => 'active',
    ]);

    Bank::create([
        'name' => 'Savings',
        'code' => 'SAVE',
        'account_number' => '1002',
        'account_holder_name' => 'PrintOS',
        'bank_name' => 'CBE',
        'current_balance' => 2500,
        'status' => 'active',
    ]);

    Bank::create([
        'name' => 'Closed',
        'code' => 'CLOSED',
        'account_number' => '1003',
        'account_holder_name' => 'PrintOS',
        'bank_name' => 'Inactive Bank',
        'current_balance' => 9000,
        'status' => 'closed',
    ]);

    $data = invokeWidgetMethod(new BankBalanceMixWidget, 'getData')->toArray();
    $items = collect($data['items'])->pluck('value', 'label')->all();

    expect($items)->toBe([
        'Savings' => 2500.0,
        'Main' => 1500.0,
    ]);

    expect(Filament::getDefaultPanel()->getWidgets())->toContain(BankBalanceMixWidget::class);
    expect(config('permissions.dashboard_widgets.admin'))->toContain(BankBalanceMixWidget::class);
    expect(config('permissions.dashboard_widgets.finance'))->toContain(BankBalanceMixWidget::class);
});

test('production queue stat counts task statuses that actually represent production queue work', function () {
    $jobOrder = JobOrder::factory()->create(['status' => 'design']);

    tap($jobOrder, fn (JobOrder $record) => $record->updateQuietly([

        'name' => 'Ready',
        'quantity' => 1,
        'subtotal' => 100,
        'status' => 'production',
    ]));

    JobOrder::factory()->create(array_merge($jobOrder->only(['cost_calc_file', 'partner_id', 'job_type', 'production_mode', 'services', 'submission_date', 'due_date', 'remarks']), [

        'name' => 'Legacy pending',
        'quantity' => 1,
        'subtotal' => 100,
        'status' => 'draft',
    ]));

    JobOrder::factory()->create(array_merge($jobOrder->only(['cost_calc_file', 'partner_id', 'job_type', 'production_mode', 'services', 'submission_date', 'due_date', 'remarks']), [

        'name' => 'Done',
        'quantity' => 1,
        'subtotal' => 100,
        'status' => 'completed',
    ]));

    $stats = widgetStatsByLabel(new FloorEfficiencyStats);

    expect($stats['Tasks in Queue']->getValue())->toBe(1);
});

test('admin and retail stats do not display synthetic or duplicated sparkline charts', function () {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $adminStats = widgetStatsByLabel(new AdminHealthStats);
    $retailStats = widgetStatsByLabel(new RetailCounterStats);

    expect(array_keys($adminStats))->toBe(['Active jobs', 'Due today', 'Overdue jobs', 'Artwork approvals']);
    foreach ($adminStats as $stat) {
        expect($stat->getChart())->toBeNull();
    }
    expect($retailStats['Counter Sales Today']->getChart())->toBeNull();
});

test('operational bottlenecks widget counts open purchase orders using valid workflow statuses', function () {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

    $supplier = Partner::create([
        'name' => 'Widget Supplier',
        'is_supplier' => true,
    ]);

    PurchaseOrder::create([
        'po_number' => 'PO-WIDGET-001',
        'partner_id' => $supplier->id,
        'order_date' => now(),
        'status' => 'draft',
        'subtotal' => 100,
        'total' => 100,
    ]);

    PurchaseOrder::create([
        'po_number' => 'PO-WIDGET-002',
        'partner_id' => $supplier->id,
        'order_date' => now(),
        'status' => 'approved',
        'subtotal' => 200,
        'total' => 200,
    ]);

    PurchaseOrder::create([
        'po_number' => 'PO-WIDGET-003',
        'partner_id' => $supplier->id,
        'order_date' => now(),
        'status' => 'received',
        'subtotal' => 300,
        'total' => 300,
    ]);

    $items = collect(invokeWidgetMethod(new OperationalBottlenecksWidget, 'getData')->toArray()['items'])
        ->pluck('value', 'label')
        ->all();

    expect($items['Open purchase orders'])->toBe(2.0);

    $open = PurchaseOrder::whereIn('status', ['draft', 'approved'])->get();
    $paid = PurchaseOrder::where('status', 'received')->sole();
    Payment::factory()->createQuietly(['direction' => 'outbound', 'payable_id' => $paid->id, 'payable_type' => PurchaseOrder::class, 'amount' => 300]);
    Payment::factory()->createQuietly(['direction' => 'outbound', 'payable_id' => $open->first()->id, 'payable_type' => PurchaseOrder::class, 'amount' => 100, 'voided_at' => now()]);

    Livewire::withQueryParams(['filters' => ['open' => ['isActive' => 1]]])->test(ListPurchaseOrders::class)
        ->loadTable()->assertCountTableRecords(2)->assertCanSeeTableRecords($open)
        ->removeTableFilters()->filterTable('unpaid')
        ->assertCanSeeTableRecords($open)->assertCanNotSeeTableRecords([$paid]);
});

test('cashflow activity heatmap counts daily inbound and outbound payments', function () {
    Payment::factory()->create([
        'payment_date' => today(),
        'amount' => 321,
        'direction' => 'inbound',
    ]);

    Payment::factory()->create([
        'payment_date' => today(),
        'amount' => 99,
        'direction' => 'outbound',
    ]);

    Payment::factory()->create([
        'payment_date' => today(),
        'amount' => 50,
        'direction' => 'outbound',
        'voided_at' => now(),
    ]);

    $data = invokeWidgetMethod(new CashflowActivityWidget, 'getData')->toArray();

    expect($data['entries'][today()->toDateString()])->toBe(420.0);
});

test('the shared dashboard has widget groups for existing workspaces', function () {
    $expectations = [
        'admin' => ['ExecutivePulseWidget::class', 'OperationalBottlenecksWidget::class', 'BankBalanceMixWidget::class'],
        'finance' => ['BankBalanceMixWidget::class', 'ReceivablesRiskWidget::class', 'InvoiceCollectionRateWidget::class', 'CashflowActivityWidget::class'],
        'sales' => ['SalesMomentumWidget::class', 'SalesStageMixWidget::class', 'SalesCompletionRateWidget::class'],
        'production' => ['MachineOutputPaceWidget::class', 'MachineLoadMixWidget::class', 'ProductionCompletionWidget::class'],
        'warehouse' => ['LogisticsActivityWidget::class', 'WipAvailabilityWidget::class', 'StockMovementPulseWidget::class'],
        'design' => ['ArtworkPipelineWidget::class', 'DesignQueueWidget::class', 'DesignCompletionRateWidget::class'],
        'hr' => ['WorkforceMixWidget::class', 'AttendanceActivityWidget::class', 'LeaveApprovalRateWidget::class'],
        'retail' => ['CounterDemandWidget::class', 'RefillPressureWidget::class'],
        'operations' => ['JobPipelineMixWidget::class', 'PriorityJobValueWidget::class'],
    ];

    foreach ($expectations as $role => $widgets) {
        $registered = array_map(fn (string $widget): string => class_basename($widget).'::class', config("permissions.dashboard_widgets.{$role}"));

        expect($registered)->toContain(...$widgets);
    }
});

test('dashboard table widgets disable the global search bar', function () {
    $filamentPath = app_path('Filament');
    $missing = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($filamentPath)) as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = file_get_contents($file->getPathname());

        if (! str_contains($contents, 'TableWidget as BaseWidget')) {
            continue;
        }

        if (! str_contains($contents, '->searchable(false)')) {
            $missing[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());
        }
    }

    expect($missing)->toBeEmpty();
});

test('production dashboards count manufacturing completed today separately from open work', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Production]));
    JobOrder::factory()->create(['status' => 'production', 'production_due_date' => today()->subDay()]);
    JobOrder::factory()->create(['status' => 'completed', 'production_completed_at' => now()]);
    JobOrder::factory()->create(['status' => 'production', 'production_completed_at' => now(), 'production_due_date' => today()->subWeek()]);
    $stats = widgetStatsByLabel(new JobOrdersStatsWidget);
    expect($stats['Active Jobs']->getValue())->toBe(1)->and($stats['Late Job Orders']->getValue())->toBe(1)
        ->and($stats['Completed Today']->getValue())->toBe(2);
});
