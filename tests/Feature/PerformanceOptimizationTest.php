<?php

use App\Filament\Production\Widgets\FloorEfficiencyStats;
use App\Filament\Production\Widgets\LiveMachineStatusGrid;
use App\Filament\Resources\CostEstimates\Pages\ListCostEstimates;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\Pages\CreateJobOrder;
use App\Filament\Resources\JobOrders\Pages\ListJobOrders;
use App\Filament\Widgets\AdminHealthStats;
use App\Filament\Widgets\ExecutivePulseWidget;
use App\Models\Invoice;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Services\JobOrders\JobOrderWorkflow;
use App\Support\Permissions;
use App\UserRole;
use Filament\Facades\Filament;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\StatsOverviewWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

test('job order navigation badge caches lightweight inProgress count, scopes by role, and invalidates on updates', function (): void {
    Cache::flush();

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $designer = User::factory()->create(['role' => UserRole::Design]);
    $otherDesigner = User::factory()->create(['role' => UserRole::Design]);
    $typist = User::factory()->create(['role' => UserRole::Typist]);
    $productionUser = User::factory()->create(['role' => UserRole::Production]);

    $designJob = JobOrder::factory()->create([
        'status' => 'design',
        'designer_id' => $designer->id,
        'typist_id' => $typist->id,
    ]);

    JobOrder::factory()->create([
        'status' => 'design',
        'designer_id' => $otherDesigner->id,
    ]);

    $productionJob = JobOrder::factory()->create([
        'status' => 'production',
        'production_completed_at' => null,
    ]);

    $draftJob = JobOrder::factory()->create([
        'status' => 'draft',
    ]);

    $this->actingAs($admin);

    DB::flushQueryLog();
    DB::enableQueryLog();

    expect(JobOrderResource::getNavigationBadge())->toBe('3');

    $queries = DB::getQueryLog();
    expect($queries)->toHaveCount(1)
        ->and(strtolower($queries[0]['query']))->toContain('job_orders')
        ->and(strtolower($queries[0]['query']))->not->toContain('payments_sum_amount')
        ->and(strtolower($queries[0]['query']))->not->toContain('from "partners"');

    DB::flushQueryLog();
    expect(JobOrderResource::getNavigationBadge())->toBe('3')
        ->and(DB::getQueryLog())->toHaveCount(0);

    $this->actingAs($designer);
    expect(JobOrderResource::getNavigationBadge())->toBe('1');

    $this->actingAs($typist);
    expect(JobOrderResource::getNavigationBadge())->toBe('1');

    $this->actingAs($productionUser);
    expect(JobOrderResource::getNavigationBadge())->toBe('1');

    $designJob->update(['designer_id' => $otherDesigner->id]);
    $this->actingAs($designer);
    expect(JobOrderResource::getNavigationBadge())->toBeNull();

    $this->actingAs($admin);
    expect(JobOrderResource::getNavigationBadge())->toBe('3');

    $this->actingAs($otherDesigner);
    expect(JobOrderResource::getNavigationBadge())->toBe('2');

    $designJob->update(['status' => 'draft']);
    expect(JobOrderResource::getNavigationBadge())->toBe('1');

    $this->actingAs($admin);
    expect(JobOrderResource::getNavigationBadge())->toBe('2');

    $productionJob->updateQuietly(['production_completed_at' => null]);
    app(JobOrderWorkflow::class)->sync($productionJob->fresh());

    Cache::put('navigation_badge:job_orders:all', 99, 60);
    $draftJob->delete();
    expect(Cache::has('navigation_badge:job_orders:all'))->toBeFalse();

    $this->actingAs($admin);
    expect(JobOrderResource::getNavigationBadge())->toBe('2');

    Cache::put('navigation_badge:job_orders:all', 99, 60);
    $draftJob->restore();
    expect(Cache::has('navigation_badge:job_orders:all'))->toBeFalse()
        ->and(JobOrderResource::getNavigationBadge())->toBe('2');
});

test('invoice navigation badge caches overdue count and invalidates on invoice mutations', function (): void {
    Cache::flush();

    $customer = Partner::factory()->customer()->create();

    $invoice = Invoice::create([
        'invoice_number' => 'INV-TEST-0001',
        'invoice_type' => 'sales',
        'order_type' => 'sales_order',
        'partner_id' => $customer->id,
        'invoice_date' => today()->subDays(10)->toDateString(),
        'due_date' => today()->subDays(3)->toDateString(),
        'subtotal' => 250,
        'tax_amount' => 0,
        'total_amount' => 250,
        'balance_due' => 250,
        'status' => 'sent',
        'filename' => 'inv-test-0001.pdf',
        'file_path' => 'invoices/inv-test-0001.pdf',
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    expect(InvoiceResource::getNavigationBadge())->toBe('1')
        ->and(DB::getQueryLog())->toHaveCount(1);

    DB::flushQueryLog();
    expect(InvoiceResource::getNavigationBadge())->toBe('1')
        ->and(DB::getQueryLog())->toHaveCount(0);

    $invoice->update(['status' => 'paid', 'balance_due' => 0]);
    expect(InvoiceResource::getNavigationBadge())->toBeNull();

    $invoice->update(['status' => 'sent', 'balance_due' => 100]);
    expect(InvoiceResource::getNavigationBadge())->toBe('1');

    $invoice->delete();
    expect(InvoiceResource::getNavigationBadge())->toBeNull();

    $invoice->restore();
    expect(InvoiceResource::getNavigationBadge())->toBe('1');
});

test('invoice global search eager loads partner and fails closed without permission', function (): void {
    $customer = Partner::factory()->customer()->create(['name' => 'Global Search Customer']);

    Invoice::create([
        'invoice_number' => 'INV-SEARCH-0001',
        'invoice_type' => 'sales',
        'order_type' => 'sales_order',
        'partner_id' => $customer->id,
        'invoice_date' => today()->toDateString(),
        'due_date' => today()->addDays(7)->toDateString(),
        'subtotal' => 500,
        'tax_amount' => 0,
        'total_amount' => 500,
        'balance_due' => 500,
        'status' => 'sent',
        'filename' => 'inv-search-0001.pdf',
        'file_path' => 'invoices/inv-search-0001.pdf',
    ]);

    $unauthorized = User::factory()->create(['role' => UserRole::Design]);
    $this->actingAs($unauthorized);

    expect(InvoiceResource::getGlobalSearchEloquentQuery()->count())->toBe(0);

    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin);

    $previousLazyLoading = Model::preventsLazyLoading();
    Model::preventLazyLoading(true);

    try {
        $record = InvoiceResource::getGlobalSearchEloquentQuery()->firstOrFail();

        expect($record->relationLoaded('partner'))->toBeTrue()
            ->and(InvoiceResource::getGlobalSearchResultDetails($record)['Partner'])->toBe('Global Search Customer');
    } finally {
        Model::preventLazyLoading($previousLazyLoading);
    }
});

test('admin panel enables spa prefetching and avoids 5 second widget polling storms', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->hasSpaMode())->toBeTrue()
        ->and($panel->hasSpaPrefetching())->toBeTrue()
        ->and($panel->getDatabaseNotificationsPollingInterval())->toBe('120s');

    $pollingIntervalOf = function (string $widgetClass): ?string {
        return (new ReflectionClass($widgetClass))
            ->getProperty('pollingInterval')
            ->getDefaultValue();
    };

    expect($pollingIntervalOf(ExecutivePulseWidget::class))->toBeNull()
        ->and($pollingIntervalOf(AdminHealthStats::class))->toBeNull()
        ->and($pollingIntervalOf(FloorEfficiencyStats::class))->toBe('60s')
        ->and($pollingIntervalOf(LiveMachineStatusGrid::class))->toBe('60s');

    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Filament')));

    foreach ($iterator as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = Str::after($file->getPathname(), app_path().DIRECTORY_SEPARATOR);
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $relative);

        if (! class_exists($class) || (new ReflectionClass($class))->isAbstract()) {
            continue;
        }

        if (! is_subclass_of($class, StatsOverviewWidget::class) && ! is_subclass_of($class, ChartWidget::class)) {
            continue;
        }

        $expected = $class === FloorEfficiencyStats::class ? '60s' : null;
        expect($pollingIntervalOf($class))->toBe($expected, "Unexpected polling interval on {$class}");
    }
});

test('permissions cache resolved user role maps and invalidate on user or role updates', function (): void {
    Cache::flush();

    $role = UserRoleRecord::factory()->create([
        'name' => 'Custom Sales Blueprint',
        'operational_role' => UserRole::Sales,
        'permissions' => [
            'job-orders' => ['viewAny' => 'allow'],
        ],
    ]);

    $user = User::factory()->create([
        'role' => UserRole::Sales,
        'user_role_id' => $role->id,
    ]);

    expect(Permissions::allows('job-orders', 'viewAny', false, User::query()->findOrFail($user->id)))->toBeTrue();

    $freshUser = User::query()->findOrFail($user->id);

    $previousLazyLoading = Model::preventsLazyLoading();
    Model::preventLazyLoading(true);
    DB::flushQueryLog();
    DB::enableQueryLog();

    try {
        expect(Permissions::isAdmin($freshUser))->toBeFalse()
            ->and(Permissions::allows('job-orders', 'viewAny', false, $freshUser))->toBeTrue()
            ->and(Permissions::configured($freshUser, 'job-orders', 'viewAny'))->toBeTrue()
            ->and(Permissions::legacyRole($freshUser))->toBe(UserRole::Sales)
            ->and(Permissions::resolveUserPermissions($freshUser)['job-orders']['viewAny'])->toBe('allow');

        $roleQueries = collect(DB::getQueryLog())
            ->filter(fn (array $entry): bool => str_contains(strtolower($entry['query']), 'user_roles'));

        expect($roleQueries)->toHaveCount(0);
    } finally {
        Model::preventLazyLoading($previousLazyLoading);
    }

    $role->update([
        'permissions' => [
            'job-orders' => ['viewAny' => 'deny'],
        ],
    ]);

    expect(Permissions::allows('job-orders', 'viewAny', true, User::query()->findOrFail($user->id)))->toBeFalse();

    $role->update([
        'permissions' => [
            'job-orders' => ['viewAny' => 'allow'],
        ],
    ]);

    expect(Permissions::allows('job-orders', 'viewAny', false, User::query()->findOrFail($user->id)))->toBeTrue();

    $user->update([
        'permission_overrides' => [
            'job-orders' => ['viewAny' => 'deny'],
        ],
    ]);

    expect(Permissions::allows('job-orders', 'viewAny', true, User::query()->findOrFail($user->id)))->toBeFalse();
});

test('heavy resource tables defer initial loading and job order selects avoid preloading growing relations', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin);

    foreach ([
        ListJobOrders::class,
        ListInvoices::class,
        ListCostEstimates::class,
        ListEmployees::class,
        ListInventoryItems::class,
    ] as $listPage) {
        Livewire::test($listPage)
            ->assertSet('isTableLoaded', false)
            ->loadTable()
            ->assertSet('isTableLoaded', true);
    }

    $proformaFilter = Livewire::test(ListJobOrders::class)->instance()->getTable()->getFilter('proforma_id');
    expect($proformaFilter)->not->toBeNull()
        ->and($proformaFilter->isPreloaded())->toBeFalse()
        ->and($proformaFilter->getSearchable())->toBeTrue();

    $createForm = Livewire::test(CreateJobOrder::class)->instance()->getSchema('form');
    $partnerField = collect($createForm->getFlatFields(withHidden: true))->get('partner_id');
    expect($partnerField)->not->toBeNull()
        ->and($partnerField->isPreloaded())->toBeFalse()
        ->and($partnerField->isSearchable())->toBeTrue();
});
