<?php

use App\Filament\Pages\Settings;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\Pages\ViewJobOrder;
use App\Filament\Resources\UserRoles\Pages\CreateUserRole;
use App\Filament\Resources\UserRoles\Pages\EditUserRole;
use App\Filament\Resources\UserRoles\UserRoleResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\EditUserPermissions;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Models\JobOrder;
use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Services\JobOrders\JobOrderWorkflow;
use App\UserRole;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Schemas\Components\Section;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('serves one panel and redirects old links to the shared routes', function (): void {
    $user = User::factory()->create(['role' => UserRole::HR]);
    $this->actingAs($user);

    expect(array_keys(Filament::getPanels()))->toBe(['admin']);
    $this->get('/hr/attendance-segments?action=unmatchedNumbers')
        ->assertRedirect('/attendance-segments?action=unmatchedNumbers');
    $this->get('/employees')->assertSuccessful();
    $this->getJson('/job-orders')->assertForbidden();
    $this->getJson('/accounts')->assertForbidden();
});

it('enforces list, view, create, edit, and workflow permissions independently', function (): void {
    $role = UserRoleRecord::factory()->create([
        'permissions' => ['job-orders' => ['viewAny' => 'allow', 'view' => 'allow', 'create' => 'allow', 'activate' => 'allow']],
    ]);
    $user = User::factory()->for($role)->create(['role' => UserRole::Sales]);
    $job = JobOrder::factory()->create(['status' => 'draft']);
    $this->actingAs($user);

    $this->get('/job-orders')->assertSuccessful();
    $this->get('/job-orders/create')->assertSuccessful();
    $this->get("/job-orders/{$job->id}")->assertSuccessful();
    $this->getJson("/job-orders/{$job->id}/edit")->assertForbidden();

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])->callAction('activate');
    expect((string) $job->fresh()->status)->toBe('design');

    $user->update(['permission_overrides' => ['job-orders' => ['viewAny' => 'deny', 'create' => 'deny']]]);
    $this->getJson('/job-orders')->assertForbidden();
    $this->getJson('/job-orders/create')->assertForbidden();
    $this->get("/job-orders/{$job->id}")->assertSuccessful();
    expect(fn () => app(JobOrderWorkflow::class)->transition($job, 'production'))->toThrow(AuthorizationException::class);
});

it('checks workflow permissions again when an action is submitted', function (): void {
    $role = UserRoleRecord::factory()->create([
        'permissions' => ['job-orders' => ['view' => 'allow', 'activate' => 'allow']],
    ]);
    $user = User::factory()->for($role)->create(['role' => UserRole::Sales]);
    $job = JobOrder::factory()->create(['status' => 'draft']);
    $this->actingAs($user);

    $page = Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionVisible('activate')
        ->mountAction('activate');

    $role->update(['permissions' => ['job-orders' => ['view' => 'allow']]]);
    auth()->setUser($user->fresh());
    $page->callMountedAction();

    expect((string) $job->fresh()->status)->toBe('draft');
});

it('keeps designer job assignments and draft editing rules in effect', function (): void {
    $role = UserRoleRecord::factory()->create([
        'permissions' => ['job-orders' => ['viewAny' => 'allow', 'view' => 'allow', 'update' => 'allow']],
    ]);
    $role->update(['operational_role' => UserRole::Design]);
    $designer = User::factory()->for($role)->create();
    $job = JobOrder::factory()->create(['status' => 'production', 'designer_id' => $designer->id]);
    $other = JobOrder::factory()->create(['status' => 'design']);
    $this->actingAs($designer);

    expect(JobOrderResource::getEloquentQuery()->pluck('id')->all())->toBe([$job->id])
        ->and(Gate::allows('update', $job))->toBeFalse();
    $this->get("/job-orders/{$other->id}")->assertRedirect('/');
    $this->getJson("/job-orders/{$job->id}/edit")->assertForbidden();
});

it('shows the settings table and opens a full page role editor with native radios', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $existingRole = UserRoleRecord::query()->where('base_role', UserRole::Design->value)->sole();
    $administrator = UserRoleRecord::query()->where('base_role', UserRole::Admin->value)->sole();

    $this->get('/settings?section=user-roles')->assertSuccessful()
        ->assertSee('User roles')
        ->assertSee('New role')
        ->assertSee(UserRoleResource::getUrl('edit', ['record' => $existingRole]));
    Livewire::test(Settings::class)->assertCanSeeTableRecords([$existingRole, $administrator]);
    $this->get('/user-roles')->assertRedirect(UserRoleResource::settingsUrl());

    $this->get('/user-roles/create')->assertSuccessful()
        ->assertSeeHtml('type="radio"')
        ->assertSee('Start job order')
        ->assertSee('View records');
    $this->getJson("/user-roles/{$administrator->id}/edit")->assertForbidden();

    Livewire::test(CreateUserRole::class)
        ->fillForm([
            'name' => 'Job coordinator',
            'operational_role' => UserRole::Warehouse->value,
            'permissions.job-orders.viewAny' => 'allow',
            'permissions.job-orders.create' => 'allow',
            'permissions.partners.viewAny' => 'allow',
        ])
        ->call('create')->assertHasNoFormErrors()
        ->assertRedirect(UserRoleResource::settingsUrl());

    $role = UserRoleRecord::where('name', 'Job coordinator')->firstOrFail();
    expect($role->operationalType())->toBe(UserRole::Warehouse);

    $editor = Livewire::test(EditUserRole::class, ['record' => $role->id])
        ->assertSee('Role name')
        ->assertSee('Search permissions')
        ->assertSee('Start job order')
        ->assertSeeHtml('type="radio"')
        ->assertSeeHtml('fi-section-not-contained');

    $panels = collect($editor->instance()->getSchema('form')->getComponents())->whereInstanceOf(Section::class);
    $search = $panels->first()->getChildSchema(Section::AFTER_HEADER_SCHEMA_KEY)->getComponents()[0];
    expect($panels)->toHaveCount(1)
        ->and($panels->first()->isCompact())->toBeTrue()
        ->and($search->getName())->toBe('permission_search')
        ->and($search->isPrefixInline())->toBeTrue();

    $editor->set('data.permissions.partners.viewAny', 'deny')
        ->call('save')->assertHasNoFormErrors();

    expect($role->fresh()->permissions)->toMatchArray([
        'job-orders' => ['viewAny' => 'allow', 'create' => 'allow'],
    ]);
    expect($role->fresh()->permissions['partners']['viewAny'] ?? null)->toBeNull();
});

it('finds permissions by group and action and preserves edits hidden by the search', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $role = UserRoleRecord::factory()->create([
        'permissions' => ['job-orders' => ['viewAny' => 'allow']],
    ]);

    $editor = Livewire::test(EditUserRole::class, ['record' => $role->id])
        ->set('data.permission_search', '  JOB orders start  ')
        ->assertSeeHtml('class="permission-groups"')
        ->assertSee('Start job order')
        ->assertDontSee('Send to production')
        ->assertDontSee('No matching permissions.')
        ->set('data.permissions.job-orders.activate', 'allow')
        ->set('data.permission_search', 'permission that does not exist')
        ->assertSee('No matching permissions.')
        ->assertDontSee('Start job order')
        ->set('data.permission_search', 'partners')
        ->assertSee('Partners')
        ->assertDontSee('Start job order')
        ->set('data.permissions.partners.create', 'allow');

    $editor->call('save')->assertHasNoFormErrors();

    expect($role->fresh()->permissions)->toBe([
        'job-orders' => ['viewAny' => 'allow', 'activate' => 'allow'],
        'partners' => ['create' => 'allow'],
    ]);
});

it('shows binary choices for existing roles and saves only deliberate permission changes', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $role = UserRoleRecord::query()->where('base_role', UserRole::Finance->value)->sole();

    $editor = Livewire::test(EditUserRole::class, ['record' => $role->id]);
    $createPermission = collect($editor->instance()->getSchema('form')->getFlatFields())
        ->whereInstanceOf(Radio::class)
        ->first(fn (Radio $radio): bool => $radio->getName() === 'permissions.job-orders.create');

    expect($createPermission)->toBeInstanceOf(Radio::class)
        ->and($createPermission->getOptions())->toBe(['allow' => 'Allow', 'deny' => 'Deny']);

    $editor->assertSet('data.permissions.job-orders.create', 'deny')
        ->assertSet('data.permissions.job-orders.viewAny', 'allow')
        ->assertSet('data.permissions.cash-deposits.reconcile_cash', 'deny')
        ->assertSet('data.permissions.dashboard.finance', 'allow')
        ->assertSet('data.permissions.data-visibility.money', 'allow')
        ->set('data.name', 'Finance team')
        ->call('save')->assertHasNoFormErrors();

    expect($role->fresh()->permissions)->toBe([]);

    Livewire::test(EditUserRole::class, ['record' => $role->id])
        ->set('data.permissions.job-orders.viewAny', 'deny')
        ->set('data.permissions.job-orders.create', 'allow')
        ->call('save')->assertHasNoFormErrors();

    expect($role->fresh()->permissions)->toBe(['job-orders' => ['viewAny' => 'deny', 'create' => 'allow']]);

    $member = User::factory()->for($role)->create();
    expect(Gate::forUser($member)->allows('viewAny', JobOrder::class))->toBeFalse()
        ->and(Gate::forUser($member)->allows('create', JobOrder::class))->toBeTrue();
});

it('assigns a single role to users and saves exceptions on their own page', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin);
    $role = UserRoleRecord::factory()->create([
        'operational_role' => UserRole::Warehouse,
        'permissions' => ['job-orders' => ['viewAny' => 'allow', 'create' => 'allow']],
    ]);

    Livewire::test(CreateUser::class)->fillForm([
        'name' => 'Test coordinator',
        'email' => 'coordinator@example.test',
        'password' => 'example-password',
        'user_role_id' => $role->id,
    ])->call('create')->assertHasNoFormErrors();

    $user = User::where('email', 'coordinator@example.test')->firstOrFail();
    expect($user->user_role_id)->toBe($role->id)
        ->and($user->role)->toBe(UserRole::Warehouse);

    Livewire::test(EditUserPermissions::class, ['record' => $user->id])
        ->assertSeeHtml('fi-section-header-after-ctn')
        ->assertSeeHtml('fi-section-not-contained')
        ->assertSeeHtml('type="radio"')
        ->assertSee('Inherit from role')
        ->set('data.permission_search', 'job orders create')
        ->set('data.permission_overrides.job-orders.create', 'deny')
        ->set('data.permission_search', 'partners')
        ->assertDontSee('Start job order')
        ->call('save')->assertHasNoFormErrors();

    Livewire::test(ViewUser::class, ['record' => $user->id])
        ->assertSee($role->name)
        ->assertSeeHtml('fi-section-header-after-ctn')
        ->assertSeeHtml('fi-section-not-contained')
        ->set('data.permission_search', 'job orders create')
        ->assertSee('Denied by override')
        ->assertDontSee('Start job order')
        ->set('data.permission_search', 'permission that does not exist')
        ->assertSee('No matching permissions.')
        ->assertDontSee('Denied by override');
    expect($user->fresh()->permission_overrides)->toBe(['job-orders' => ['create' => 'deny']]);

    Livewire::test(EditUserRole::class, ['record' => $role->id])
        ->set('data.operational_role', UserRole::Operations->value)
        ->call('save')->assertHasNoFormErrors();
    expect($user->fresh()->role)->toBe(UserRole::Operations);

    $nextRole = UserRoleRecord::query()->where('base_role', UserRole::Operations->value)->sole();
    Livewire::test(EditUser::class, ['record' => $user->id])
        ->assertActionVisible('permissions')
        ->fillForm(['user_role_id' => $nextRole->id])
        ->call('save')->assertHasNoFormErrors();

    expect($user->fresh()->role)->toBe(UserRole::Operations)
        ->and($user->fresh()->user_role_id)->toBe($nextRole->id);
    $this->getJson("/users/{$admin->id}/permissions")->assertForbidden();

    $this->flushSession()->actingAs($user->fresh());
    $this->getJson('/users')->assertForbidden();
    $this->getJson('/users/create')->assertForbidden();
    $this->getJson('/user-roles/create')->assertForbidden();
    $this->getJson("/user-roles/{$role->id}/edit")->assertForbidden();
    $this->getJson('/settings')->assertForbidden();
});

it('uses existing role defaults and applies the operational scope', function (): void {
    $role = UserRoleRecord::query()->where('base_role', UserRole::Design->value)->sole();
    $user = User::factory()->for($role)->create(['role' => UserRole::Sales]);
    $job = JobOrder::factory()->create(['status' => 'design', 'designer_id' => $user->id]);
    $other = JobOrder::factory()->create(['status' => 'design']);
    $this->actingAs($user);

    expect(JobOrderResource::getEloquentQuery()->pluck('id')->all())->toBe([$job->id])
        ->and(Gate::allows('view', $other))->toBeFalse();

    $this->get('/job-orders')->assertSuccessful();
    $this->getJson('/job-orders/create')->assertForbidden();
    $this->getJson('/sales-orders')->assertForbidden();
});

it('offers a create link to users who cannot list jobs', function (): void {
    $role = UserRoleRecord::factory()->create([
        'permissions' => ['job-orders' => ['create' => 'allow']],
    ]);
    $this->actingAs(User::factory()->for($role)->create(['role' => UserRole::Staff]));

    $this->get('/')->assertSuccessful()->assertSee('New job order');
    $this->get('/job-orders/create')->assertSuccessful();
    $this->getJson('/job-orders')->assertForbidden();
});
