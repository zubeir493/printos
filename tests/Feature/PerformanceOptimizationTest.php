<?php

use App\Filament\Production\Widgets\FloorEfficiencyStats;
use App\Filament\Production\Widgets\LiveMachineStatusGrid;
use App\Filament\Resources\CostEstimates\Pages\ListCostEstimates;
use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\InventoryItems\Pages\ListInventoryItems;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\Pages\CreateJobOrder;
use App\Filament\Resources\JobOrders\Pages\ListJobOrders;
use App\Filament\Resources\SalesOrders\Pages\ListSalesOrders;
use App\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Filament\Widgets\AdminHealthStats;
use App\Filament\Widgets\ExecutivePulseWidget;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\SalesOrder;
use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Models\Warehouse;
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

test('orders navigation badge follows due dates and voids without loading order lines', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $order = SalesOrder::create(['order_number' => 'SO-AGE-0001', 'order_date' => today()->subWeek(), 'warehouse_id' => Warehouse::factory()->create()->id,
        'partner_id' => Partner::factory()->customer()->create()->id, 'due_date' => today()->subDay(), 'status' => 'confirmed', 'subtotal' => 250, 'total' => 250]);
    DB::flushQueryLog();
    DB::enableQueryLog();
    expect(SalesOrderResource::getNavigationBadge())->toBe('1');
    expect(collect(DB::getQueryLog())->where(fn (array $query): bool => str_contains($query['query'], 'sales_order_items')))->toBeEmpty();
    $order->updateQuietly(['status' => 'void']);
    expect(SalesOrderResource::getNavigationBadge())->toBeNull();
    $order->updateQuietly(['status' => 'confirmed']);
    expect(SalesOrderResource::getNavigationBadge())->toBe('1');
});

test('order search preloads the customer and denies design staff', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Design]));
    expect(SalesOrderResource::canGloballySearch())->toBeFalse();
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    expect(SalesOrderResource::canViewAny())->toBeTrue()
        ->and(SalesOrderResource::getEloquentQuery()->getEagerLoads())->toHaveKey('partner');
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
        ListSalesOrders::class,
        ListCostEstimates::class,
        ListEmployees::class,
        ListInventoryItems::class,
    ] as $listPage) {
        Livewire::test($listPage)
            ->assertSet('isTableLoaded', false)
            ->loadTable()
            ->assertSet('isTableLoaded', true);
    }

    $orderFilter = Livewire::test(ListJobOrders::class)->instance()->getTable()->getFilter('status');
    expect($orderFilter)->not->toBeNull()->and($orderFilter->getOptions())->toHaveKey('draft');
    $createForm = Livewire::test(CreateJobOrder::class)->instance()->getSchema('form');
    $partnerField = collect($createForm->getFlatFields(withHidden: true))->get('partner_id');
    expect($partnerField)->not->toBeNull()
        ->and($partnerField->isPreloaded())->toBeFalse()
        ->and($partnerField->isSearchable())->toBeTrue();
});
