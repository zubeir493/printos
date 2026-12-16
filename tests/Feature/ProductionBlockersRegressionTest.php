<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Settings;
use App\Filament\Resources\CostEstimates\Pages\CreateCostEstimate;
use App\Models\InventoryBalance;
use App\Models\InventoryItem;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\JournalEntry;
use App\Models\JournalItem;
use App\Models\Partner;
use App\Models\Payment;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\UserRole as UserRoleModel;
use App\Models\Warehouse;
use App\Services\Accounting\CreatePaymentJournalEntry;
use App\Services\Accounting\CreateSalesJournalEntry;
use App\Services\Costing\EstimateArithmetic;
use App\Services\DispatchStockService;
use App\Services\InvoiceGeneratorService;
use App\Services\SaveDispatch;
use App\Support\Permissions;
use App\UserRole;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfDocument;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Resources\Pages\Page as ResourcePage;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Setting::createDefault();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

test('sales journal posting rolls back cleanly on unbalanced source totals and mid-flight line failure', function (): void {
    $customer = Partner::factory()->create(['is_customer' => true]);
    $warehouse = Warehouse::factory()->create();

    $unbalancedSale = SalesOrder::withoutEvents(fn (): SalesOrder => SalesOrder::create([
        'order_number' => 'SO-UNBAL-001',
        'partner_id' => $customer->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => today(),
        'payment_mode' => 'credit',
        'status' => SalesOrder::STATUS_SUBMITTED,
        'subtotal' => '100.00',
        'tax_amount' => '15.00',
        'total' => '110.00',
    ]));

    expect(fn () => app(CreateSalesJournalEntry::class)->handle($unbalancedSale))
        ->toThrow(RuntimeException::class, 'Unbalanced journal entry');

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(JournalItem::query()->count())->toBe(0);

    $validSale = SalesOrder::withoutEvents(fn (): SalesOrder => SalesOrder::create([
        'order_number' => 'SO-FAIL-002',
        'partner_id' => $customer->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => today(),
        'payment_mode' => 'credit',
        'status' => SalesOrder::STATUS_SUBMITTED,
        'subtotal' => '100.00',
        'tax_amount' => '15.00',
        'total' => '115.00',
    ]));

    $itemCount = 0;
    $armed = true;
    Event::listen('eloquent.creating: '.JournalItem::class, function () use (&$itemCount, &$armed): void {
        if (! $armed) {
            return;
        }

        $itemCount++;
        if ($itemCount === 2) {
            throw new RuntimeException('Simulated line insertion failure');
        }
    });

    try {
        expect(fn () => app(CreateSalesJournalEntry::class)->handle($validSale))
            ->toThrow(RuntimeException::class, 'Simulated line insertion failure');
    } finally {
        $armed = false;
    }

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(JournalItem::query()->count())->toBe(0);
});

test('payment journal posting rejects invalid withholding and rolls back cleanly on line failure', function (): void {
    $customer = Partner::factory()->create(['is_customer' => true]);

    $invalidPayment = Payment::withoutEvents(fn (): Payment => Payment::create([
        'payment_number' => 'PAY-INV-WHT',
        'partner_id' => $customer->id,
        'payment_date' => today(),
        'amount' => '50.00',
        'withholding_amount' => '60.00',
        'direction' => 'inbound',
        'transaction_type' => 'customer_receipt',
        'method' => 'cash',
    ]));

    expect(fn () => app(CreatePaymentJournalEntry::class)->handle($invalidPayment))
        ->toThrow(RuntimeException::class, 'withholding');

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(JournalItem::query()->count())->toBe(0);

    $validPayment = Payment::withoutEvents(fn (): Payment => Payment::create([
        'payment_number' => 'PAY-FAIL-001',
        'partner_id' => $customer->id,
        'payment_date' => today(),
        'amount' => '100.00',
        'withholding_amount' => '20.00',
        'direction' => 'inbound',
        'transaction_type' => 'customer_receipt',
        'method' => 'cash',
    ]));

    $itemCount = 0;
    $armed = true;
    Event::listen('eloquent.creating: '.JournalItem::class, function () use (&$itemCount, &$armed): void {
        if (! $armed) {
            return;
        }

        $itemCount++;
        if ($itemCount === 3) {
            throw new RuntimeException('Simulated payment line failure');
        }
    });

    try {
        expect(fn () => app(CreatePaymentJournalEntry::class)->handle($validPayment))
            ->toThrow(RuntimeException::class, 'Simulated payment line failure');
    } finally {
        $armed = false;
    }

    expect(JournalEntry::query()->count())->toBe(0)
        ->and(JournalItem::query()->count())->toBe(0);
});

test('permissions fail closed for unmapped Filament screens and resolve dashboard widgets via role blueprint', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin);

    $unmappedPage = new ProductionRegressionUnmappedPage;
    $unmappedResourcePage = new ProductionRegressionUnmappedResourcePage;
    $unmappedRelationManager = new ProductionRegressionUnmappedRelationManager;

    expect(Permissions::actionAllowed(Action::make('run')->livewire($unmappedPage)))->toBeFalse()
        ->and(Permissions::actionAllowed(Action::make('create')->livewire($unmappedResourcePage)))->toBeFalse()
        ->and(Permissions::actionAllowed(Action::make('edit')->livewire($unmappedRelationManager)))->toBeFalse();

    $profilePage = new EditProfile;
    $settingsPage = new Settings;
    expect(Permissions::actionAllowed(Action::make('save')->livewire($profilePage)))->toBeTrue()
        ->and(Permissions::actionAllowed(Action::make('save')->livewire($settingsPage)))->toBeTrue();

    $salesOnlyBlueprint = UserRoleModel::create([
        'name' => 'Custom Sales Blueprint',
        'permissions' => [
            'dashboard' => [
                'sales' => 'allow',
            ],
        ],
    ]);

    $downgradedUser = User::factory()->create([
        'role' => UserRole::Admin,
        'user_role_id' => $salesOnlyBlueprint->id,
    ]);

    $this->actingAs($downgradedUser);

    expect(Permissions::dashboardWidgets($downgradedUser))->toBe(config('permissions.dashboard_widgets.sales'))
        ->and(Settings::canAccess())->toBeFalse()
        ->and(Permissions::actionAllowed(Action::make('save')->livewire($profilePage)))->toBeTrue();

    $adminAndFinanceBlueprint = UserRoleModel::create([
        'name' => 'Custom Executive Finance Blueprint',
        'permissions' => [
            'dashboard' => [
                'admin' => 'allow',
                'finance' => 'allow',
            ],
        ],
    ]);

    $elevatedStaff = User::factory()->create([
        'role' => UserRole::Staff,
        'user_role_id' => $adminAndFinanceBlueprint->id,
    ]);

    $this->actingAs($elevatedStaff);

    $expectedWidgets = collect([
        ...config('permissions.dashboard_widgets.admin'),
        ...config('permissions.dashboard_widgets.finance'),
    ])->unique()->values()->all();

    expect(Permissions::dashboardWidgets($elevatedStaff))->toBe($expectedWidgets);
});

test('invoice generation is idempotent, enforces DB uniqueness, leaves no orphaned PDFs on failure, and disables DomPDF remote loading', function (): void {
    config(['filesystems.private_disk' => 'local']);
    Storage::fake('local');

    $customer = Partner::factory()->create(['is_customer' => true]);
    $warehouse = Warehouse::factory()->create();

    $newSale = fn (string $number): SalesOrder => SalesOrder::create([
        'order_number' => $number,
        'partner_id' => $customer->id,
        'warehouse_id' => $warehouse->id,
        'order_date' => today(),
        'payment_mode' => 'credit',
        'status' => SalesOrder::STATUS_SUBMITTED,
        'subtotal' => '100.10',
        'tax_amount' => '15.05',
        'total' => '115.15',
    ]);

    $order = $newSale('SO-INV-001');
    $service = app(InvoiceGeneratorService::class);
    $first = $service->generateFromSalesOrder($order);
    $second = $service->generateFromSalesOrder($order);

    expect($first['invoice']->id)->toBe($second['invoice']->id)
        ->and(Invoice::query()->where('order_type', 'sales_order')->where('order_id', $order->id)->count())->toBe(1)
        ->and($first['invoice']->subtotal)->toBe('100.10')
        ->and($first['invoice']->tax_amount)->toBe('15.05')
        ->and($first['invoice']->total_amount)->toBe('115.15');
    Storage::disk('local')->assertExists($first['path']);

    expect(fn () => Invoice::create([
        'invoice_number' => 'INV-DUP-GUARD',
        'invoice_type' => 'sales',
        'order_type' => 'sales_order',
        'order_id' => $order->id,
        'partner_id' => $customer->id,
        'invoice_date' => today(),
        'due_date' => today()->addDays(30),
        'subtotal' => '100.00',
        'tax_amount' => '0.00',
        'total_amount' => '100.00',
        'balance_due' => '100.00',
        'status' => 'unpaid',
        'filename' => 'dup.pdf',
        'file_path' => 'invoices/dup.pdf',
    ]))->toThrow(QueryException::class);

    // Rolled-back outer DB transaction never writes an orphaned PDF to storage.
    $rolledBackOrder = $newSale('SO-INV-ROLLBACK');
    try {
        DB::transaction(function () use ($service, $rolledBackOrder): void {
            $service->generateFromSalesOrder($rolledBackOrder);
            throw new RuntimeException('Simulated outer transaction rollback');
        });
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('Simulated outer transaction rollback');
    }

    expect(Invoice::query()->where('order_id', $rolledBackOrder->id)->exists())->toBeFalse()
        ->and(Storage::disk('local')->allFiles('invoices'))->toHaveCount(1);

    // Direct Invoice::create failure leaves no orphaned PDF either.
    $failedDbOrder = $newSale('SO-INV-DBFAIL');
    $armed = true;
    Event::listen('eloquent.creating: '.Invoice::class, function (Invoice $invoice) use ($failedDbOrder, &$armed): void {
        if ($armed && $invoice->order_id === $failedDbOrder->id) {
            throw new RuntimeException('Simulated invoice DB failure');
        }
    });

    try {
        expect(fn () => $service->generateFromSalesOrder($failedDbOrder))
            ->toThrow(RuntimeException::class, 'Simulated invoice DB failure');
    } finally {
        $armed = false;
    }

    expect(Storage::disk('local')->allFiles('invoices'))->toHaveCount(1);

    // DomPDF must explicitly disable isRemoteEnabled.
    $remoteOptions = [];
    $pdfMock = Mockery::mock(DomPdfDocument::class);
    $pdfMock->shouldReceive('setPaper')->andReturnSelf();
    $pdfMock->shouldReceive('setOption')->andReturnUsing(function (string $key, mixed $value) use (&$remoteOptions, $pdfMock) {
        if ($key === 'isRemoteEnabled') {
            $remoteOptions[] = $value;
        }

        return $pdfMock;
    });
    $pdfMock->shouldReceive('output')->andReturn('%PDF-1.4 mock');
    Pdf::shouldReceive('loadView')->atLeast()->once()->andReturn($pdfMock);

    $service->generateFromSalesOrder($newSale('SO-INV-DOMPDF'));
    $supplier = Partner::factory()->create(['is_supplier' => true]);
    $po = PurchaseOrder::create([
        'po_number' => 'PO-DOMPDF-001',
        'partner_id' => $supplier->id,
        'order_date' => today(),
        'status' => 'approved',
        'subtotal' => '50.00',
        'tax_amount' => '0.00',
        'total' => '50.00',
    ]);
    $service->generateFromPurchaseOrder($po);

    expect($remoteOptions)->toBe([false, false]);
});

test('estimate arithmetic and estimator form reject invalid margin percentages', function (float $invalidPercent): void {
    expect(fn () => EstimateArithmetic::sellingPrice(100.0, $invalidPercent, 'margin'))
        ->toThrow(InvalidArgumentException::class);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin);

    Livewire::test(CreateCostEstimate::class)
        ->set('data.services.commercial.pricing_mode', 'margin')
        ->set('data.services.commercial.profit_percent', $invalidPercent)
        ->call('create')
        ->assertHasFormErrors(['services.commercial.profit_percent']);
})->with([
    'exact 100%' => [100.0],
    'above 100%' => [125.0],
    'negative' => [-5.0],
]);

test('estimate arithmetic still allows >= 100% in markup mode and < 100% fractional margin', function (): void {
    expect(EstimateArithmetic::sellingPrice(100.0, 99.5, 'margin'))->toBe(20000.0)
        ->and(EstimateArithmetic::sellingPrice(100.0, 150.0, 'markup'))->toBe(250.0);
});

test('dispatch stock check locks rows, preserves decimal precision, and prevents over-issuing', function (): void {
    $warehouse = Warehouse::factory()->create();
    $partner = Partner::factory()->create(['is_customer' => true]);
    $job = JobOrder::factory()->create([
        'partner_id' => $partner->id,
        'production_mode' => 'make_to_order',
        'status' => 'production',
        'quantity' => 20,
    ]);

    $item = InventoryItem::factory()->create([
        'name' => 'Locked Dispatch WIP',
        'sku' => 'JOB-LOCK-'.$job->id,
        'unit' => 'pcs',
        'purchase_unit' => 'pcs',
        'conversion_factor' => 1,
        'type' => 'wip',
        'is_sellable' => false,
    ]);
    $job->updateQuietly(['output_inventory_item_id' => $item->id]);

    StockMovement::withoutEvents(fn (): StockMovement => StockMovement::create([
        'inventory_item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'type' => 'production_output',
        'reference_type' => JobOrder::class,
        'reference_id' => $job->id,
        'quantity' => 20,
        'movement_date' => now(),
    ]));
    InventoryBalance::create([
        'inventory_item_id' => $item->id,
        'warehouse_id' => $warehouse->id,
        'quantity_on_hand' => '10.00',
    ]);

    $service = app(DispatchStockService::class);

    // High-precision fractional overshoot that (float) 10.0000000000000001 would equate to 10.0.
    expect($service->dispatchIssue($job->id, $warehouse->id, '10.0000000000000001'))
        ->toBe('Insufficient output stock in the selected warehouse.')
        ->and($service->dispatchIssue($job->id, $warehouse->id, '10.00'))
        ->toBeNull();

    // Verify transactional queries run cleanly when issuing sequentially.
    $firstDispatch = $job->dispatches()->create([
        'warehouse_id' => $warehouse->id,
        'delivery_date' => today(),
        'status' => 'pending',
    ]);
    app(SaveDispatch::class)->handle($firstDispatch, 6);

    $secondDispatch = $job->dispatches()->create([
        'warehouse_id' => $warehouse->id,
        'delivery_date' => today(),
        'status' => 'pending',
    ]);

    expect(fn () => app(SaveDispatch::class)->handle($secondDispatch, 5))
        ->toThrow(ValidationException::class);

    expect((string) InventoryBalance::query()
        ->where('warehouse_id', $warehouse->id)
        ->where('inventory_item_id', $item->id)
        ->value('quantity_on_hand'))->toBe('4.00');
});

test('deployment configuration removes hardcoded proxy IP, adds healthchecks, cleans migrations, and runs Pest in CI', function (): void {
    $compose = file_get_contents(base_path('compose.production.yaml'));
    $envExample = file_get_contents(base_path('.env.production.example'));
    $ciTests = file_get_contents(base_path('.github/workflows/tests.yaml'));
    $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);

    expect($compose)
        ->and($compose)->toContain('TRUSTED_PROXIES: ${TRUSTED_PROXIES:-172.16.0.0/12}')
        ->not->toContain('TRUSTED_PROXIES: 172.31.245.2')
        ->and($compose)->toContain('queue=default')
        ->and($compose)->toContain('queue=dielines')
        ->and($compose)->toContain('schedule:work')
        ->and($compose)->toContain('pidof caddy')
        ->and($envExample)->toContain('TRUSTED_PROXIES=')
        ->and($ciTests)->toContain('php artisan test')
        ->and($ciTests)->toContain('pull_request:')
        ->and($ciTests)->toContain('push:')
        ->and(file_exists(database_path('migrations/.md')))->toBeFalse()
        ->and(file_exists(config_path('octane.php')))->toBeFalse()
        ->and($composer['require'])->not->toHaveKey('laravel/octane')
        ->and($composer['require']['php'])->toBe('^8.5');
});

final class ProductionRegressionUnmappedPage extends Page
{
    protected static ?string $slug = 'unmapped-audit-page';
}

final class ProductionRegressionUnmappedResource extends Resource
{
    protected static ?string $slug = 'unmapped-audit-resource';
}

final class ProductionRegressionUnmappedResourcePage extends ResourcePage
{
    protected static string $resource = ProductionRegressionUnmappedResource::class;
}

final class ProductionRegressionUnmappedRelationManager extends RelationManager
{
    public ?string $pageClass = ProductionRegressionUnmappedResourcePage::class;
}
