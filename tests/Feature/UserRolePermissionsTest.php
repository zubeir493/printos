<?php

use App\Filament\Forms\Components\PermissionStudioField;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Artworks\Pages\ListArtworks;
use App\Filament\Resources\CashDeposits\Pages\ViewCashDeposit;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\Pages\ViewJobOrder;
use App\Filament\Resources\Partners\Pages\CreatePartner;
use App\Filament\Resources\UserRoles\Pages\CreateUserRole;
use App\Filament\Resources\UserRoles\Pages\EditUserRole;
use App\Filament\Resources\UserRoles\UserRoleResource;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\EditUserPermissions;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\UserResource;
use App\Models\Account;
use App\Models\Bank;
use App\Models\CashDeposit;
use App\Models\Employee;
use App\Models\JobOrder;
use App\Models\JournalEntry;
use App\Models\JournalItem;
use App\Models\OvertimeRule;
use App\Models\User;
use App\Models\UserRole as UserRoleRecord;
use App\Services\JobOrders\JobOrderWorkflow;
use App\Support\Permissions;
use App\UserRole;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;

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

it('shows the settings table and opens the permission studio role editor', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $existingRole = UserRoleRecord::query()->where('base_role', UserRole::Design->value)->sole();
    $administrator = UserRoleRecord::query()->where('base_role', UserRole::Admin->value)->sole();

    $this->get('/settings?section=user-roles')->assertSuccessful()
        ->assertSee('Role blueprints')
        ->assertSee('New role')
        ->assertSee(UserRoleResource::getUrl('edit', ['record' => $existingRole]));
    Livewire::test(Settings::class)->assertCanSeeTableRecords([$existingRole, $administrator]);
    $this->get('/user-roles')->assertRedirect(UserRoleResource::settingsUrl());

    $this->get('/user-roles/create')->assertSuccessful()
        ->assertSeeHtml('perm-studio')
        ->assertSee('Start from existing blueprint')
        ->assertSee('Start job order')
        ->assertSee('View records');
    $this->getJson("/user-roles/{$administrator->id}/edit")->assertForbidden();

    Livewire::test(CreateUserRole::class)
        ->fillForm([
            'name' => 'Job coordinator',
            'description' => 'Creates jobs and partners without payroll access',
            'operational_role' => UserRole::Warehouse->value,
            'permissions.job-orders.viewAny' => 'allow',
            'permissions.job-orders.create' => 'allow',
            'permissions.partners.viewAny' => 'allow',
        ])
        ->call('create')->assertHasNoFormErrors()
        ->assertRedirect(UserRoleResource::settingsUrl());

    $role = UserRoleRecord::where('name', 'Job coordinator')->firstOrFail();
    expect($role->operationalType())->toBe(UserRole::Warehouse)
        ->and($role->description)->toBe('Creates jobs and partners without payroll access');

    $editor = Livewire::test(EditUserRole::class, ['record' => $role->id])
        ->assertSee('Role name')
        ->assertSee('Search permissions')
        ->assertSee('Start job order')
        ->assertSeeHtml('perm-studio');

    $studioField = collect($editor->instance()->getSchema('form')->getFlatFields())
        ->whereInstanceOf(PermissionStudioField::class)
        ->first();
    expect($studioField)->toBeInstanceOf(PermissionStudioField::class)
        ->and($studioField->getStudioMode())->toBe('role');

    $editor->set('data.permissions.partners.viewAny', 'deny')
        ->call('save')->assertHasNoFormErrors();

    expect($role->fresh()->permissions)->toMatchArray([
        'job-orders' => ['viewAny' => 'allow', 'create' => 'allow'],
    ]);
    expect($role->fresh()->permissions['partners']['viewAny'] ?? null)->toBeNull();
});

it('preserves edits across multiple permission modules and saves cleanly', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $role = UserRoleRecord::factory()->create([
        'permissions' => ['job-orders' => ['viewAny' => 'allow']],
    ]);

    Livewire::test(EditUserRole::class, ['record' => $role->id])
        ->assertSeeHtml('perm-studio-rail')
        ->assertSee('Start job order')
        ->assertSee('Partners')
        ->set('data.permissions.job-orders.activate', 'allow')
        ->set('data.permissions.partners.create', 'allow')
        ->call('save')->assertHasNoFormErrors();

    expect($role->fresh()->permissions)->toBe([
        'job-orders' => ['viewAny' => 'allow', 'activate' => 'allow'],
        'partners' => ['create' => 'allow'],
    ]);
});

it('resolves unified defaults for existing roles and saves only deliberate changes', function (): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
    $role = UserRoleRecord::query()->where('base_role', UserRole::Finance->value)->sole();

    $editor = Livewire::test(EditUserRole::class, ['record' => $role->id]);
    $studioField = collect($editor->instance()->getSchema('form')->getFlatFields())
        ->whereInstanceOf(PermissionStudioField::class)
        ->first();

    $baseline = $studioField->getBaselinePermissions();
    expect($baseline['job-orders']['create'])->toBe('deny')
        ->and($baseline['job-orders']['viewAny'])->toBe('allow')
        ->and($baseline['cash-deposits']['reconcile_cash'])->toBe('deny')
        ->and($baseline['cash-deposits'])->not->toHaveKey('reconcile')
        ->and($baseline['dashboard']['finance'])->toBe('allow')
        ->and($baseline['data-visibility']['money'])->toBe('allow')
        ->and($baseline['overtime-rules']['viewAny'])->toBe('allow')
        ->and($baseline['employees']['viewAny'])->toBe('allow');

    $editor->set('data.name', 'Finance team')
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

it('assigns a blueprint to users and saves exceptions on their own page', function (): void {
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
        ->assertSeeHtml('perm-studio')
        ->assertSee('Role: Allow')
        ->assertSee('Role: Deny')
        ->set('data.permission_overrides.job-orders.create', 'deny')
        ->call('save')->assertHasNoFormErrors();

    Livewire::test(ViewUser::class, ['record' => $user->id])
        ->assertSee($role->name)
        ->assertSee('Denied by override')
        ->assertSee('Allowed by blueprint');
    expect($user->fresh()->permission_overrides)->toBe(['job-orders' => ['create' => 'deny']]);

    Livewire::test(EditUserRole::class, ['record' => $role->id])
        ->set('data.operational_role', UserRole::Operations->value)
        ->call('save')->assertHasNoFormErrors();
    expect($user->fresh()->role)->toBe(UserRole::Operations);

    $nextRole = UserRoleRecord::query()->where('base_role', UserRole::Operations->value)->sole();
    Livewire::test(EditUser::class, ['record' => $user->id])
        ->assertActionVisible('permissions')
        ->fillForm([
            'user_role_id' => $nextRole->id,
            'override_transition' => 'clear',
        ])
        ->call('save')->assertHasNoFormErrors();

    expect($user->fresh()->role)->toBe(UserRole::Operations)
        ->and($user->fresh()->user_role_id)->toBe($nextRole->id)
        ->and($user->fresh()->permission_overrides)->toBeNull();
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

    $this->get('/')->assertSuccessful()->assertSee('New Job Ticket');
    $this->get('/job-orders/create')->assertSuccessful();
    $this->getJson('/job-orders')->assertForbidden();
});

it('supports saving user permissions as blueprints, cloning blueprints, and copying from teammates', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $salesRole = UserRoleRecord::query()->where('base_role', UserRole::Sales->value)->sole();
    $userA = User::factory()->for($salesRole)->create(['name' => 'Alex Sales']);

    Livewire::test(EditUserPermissions::class, ['record' => $userA->id])
        ->set('data.permission_overrides.job-orders.viewAny', 'allow')
        ->set('data.permission_overrides.partners.viewAny', 'allow')
        ->set('data.permission_overrides.partners.create', 'allow')
        ->callAction('save_as_blueprint', [
            'name' => 'Sales + Partner Intake',
            'description' => 'Sales counter with partner and job order visibility',
            'operational_role' => UserRole::Sales->value,
            'assign_to_user' => true,
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Blueprint saved');

    $blueprint = UserRoleRecord::where('name', 'Sales + Partner Intake')->firstOrFail();
    $userA->refresh();
    expect($userA->user_role_id)->toBe($blueprint->id)
        ->and($userA->permission_overrides)->toBeNull()
        ->and($blueprint->source_role_id)->toBe($salesRole->id)
        ->and($blueprint->permissions['partners']['create'] ?? null)->toBe('allow')
        ->and($blueprint->permissions['sales-orders']['viewAny'] ?? null)->toBe('allow');

    $userB = User::factory()->for($salesRole)->create(['name' => 'Sam Counter']);

    $editorB = Livewire::test(EditUserPermissions::class, ['record' => $userB->id])
        ->callAction('apply_preset', [
            'source_type' => 'user',
            'source_user_id' => $userA->id,
        ])
        ->assertHasNoActionErrors();

    $editorB->set('data.permission_overrides.partners.create', 'deny')
        ->call('save')
        ->assertHasNoFormErrors();

    $userB->refresh();
    expect(Permissions::allows('job-orders', 'viewAny', user: $userB))->toBeTrue()
        ->and(Permissions::allows('partners', 'viewAny', user: $userB))->toBeTrue()
        ->and(Permissions::allows('partners', 'create', user: $userB))->toBeFalse();

    Livewire::test(Settings::class)
        ->callAction(TestAction::make('clone')->table($blueprint), [
            'name' => 'Sales + Partner ReadOnly',
            'description' => 'Cloned preset',
            'operational_role' => UserRole::Sales->value,
        ])
        ->assertHasNoActionErrors();

    $cloned = UserRoleRecord::where('name', 'Sales + Partner ReadOnly')->firstOrFail();
    expect($cloned->source_role_id)->toBe($blueprint->id)
        ->and($cloned->permissions['partners']['create'] ?? null)->toBe('allow');

    Livewire::test(Settings::class)
        ->assertActionHidden(TestAction::make('delete')->table($blueprint))
        ->assertActionHidden(TestAction::make('delete')->table($salesRole))
        ->callAction(TestAction::make('delete')->table($cloned))
        ->assertHasNoActionErrors();

    expect(UserRoleRecord::find($cloned->id))->toBeNull();

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Quick Customize User',
            'email' => 'quick-customize@example.test',
            'password' => 'example-password',
            'user_role_id' => $blueprint->id,
        ])
        ->call('createAndCustomize')
        ->assertHasNoFormErrors()
        ->assertRedirect(UserResource::getUrl('permissions', ['record' => User::where('email', 'quick-customize@example.test')->firstOrFail()]));

    $quickUser = User::where('email', 'quick-customize@example.test')->firstOrFail();
    expect($quickUser->user_role_id)->toBe($blueprint->id);

    $this->get(UserRoleResource::getUrl('create', ['copy' => $blueprint->id]))
        ->assertSuccessful()
        ->assertSee('Sales + Partner Intake');

    Livewire::test(CreateUserRole::class)
        ->set('data.template_role_id', $salesRole->id)
        ->assertSet('data.operational_role', UserRole::Sales->value)
        ->fillForm(['name' => 'Templated Sales Role'])
        ->call('create')
        ->assertHasNoFormErrors();

    $templated = UserRoleRecord::where('name', 'Templated Sales Role')->firstOrFail();
    expect($templated->source_role_id)->toBe($salesRole->id)
        ->and($templated->permissions['sales-orders']['viewAny'] ?? null)->toBe('allow');
});

it('honors custom permissions across previously hardcoded PanelAccess and form checks', function (): void {
    $customRole = UserRoleRecord::factory()->create([
        'operational_role' => UserRole::Staff,
        'permissions' => [
            'partners' => ['viewAny' => 'allow', 'create' => 'allow'],
            'artworks' => ['viewAny' => 'allow', 'create' => 'allow', 'approve' => 'allow'],
        ],
    ]);
    $user = User::factory()->for($customRole)->create();
    $this->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    expect(CreatePartner::canAccess())->toBeTrue();
    $this->get('/partners/create')->assertSuccessful();

    Livewire::test(ListArtworks::class)
        ->mountAction('create')
        ->assertFormFieldExists('is_approved', 'mountedActionSchema0', fn ($field): bool => ! $field->isDisabled());
});

it('allows cash deposit reconciliation when reconcile_cash is granted and keeps policy aligned', function (): void {
    $cashAccount = Account::getSystemAccount(Account::CODE_CASH, 'Cash in Hand', 'Asset');
    $equityAccount = Account::getSystemAccount('3000', 'Owners Capital', 'Equity');
    $bank = Bank::factory()->create();

    $entry = JournalEntry::create([
        'reference' => 'JE-DEF-001',
        'date' => today(),
        'total_debit' => 250,
        'total_credit' => 250,
        'description' => 'Cash deficit setup',
        'status' => 'posted',
        'posted_at' => now(),
    ]);
    JournalItem::create(['journal_entry_id' => $entry->id, 'account_id' => $cashAccount->id, 'debit' => 0, 'credit' => 250]);
    JournalItem::create(['journal_entry_id' => $entry->id, 'account_id' => $equityAccount->id, 'debit' => 250, 'credit' => 0]);

    $deposit = CashDeposit::factory()->create(['bank_id' => $bank->id, 'cash_account_id' => $cashAccount->id]);
    $financeRole = UserRoleRecord::query()->where('base_role', UserRole::Finance->value)->sole();
    $financeUser = User::factory()->for($financeRole)->create([
        'permission_overrides' => ['cash-deposits' => ['reconcile_cash' => 'allow']],
    ]);

    $this->actingAs($financeUser);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(ViewCashDeposit::class, ['record' => $deposit->id])
        ->assertActionVisible('reconcile_cash')
        ->callAction('reconcile_cash', [
            'amount' => 250,
            'offset_account_id' => $equityAccount->id,
            'reason' => 'Authorized via reconcile_cash permission override.',
        ])
        ->assertNotified('Cash balance reconciled');

    expect(CashDeposit::cashOnHandBalance())->toBe(0.0);
});

it('suspends users cleanly, enforces anti-escalation for delegated user managers, and logs permission changes', function (): void {
    $admin = User::factory()->create(['role' => UserRole::Admin]);
    $this->actingAs($admin);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $hrRole = UserRoleRecord::query()->where('base_role', UserRole::HR->value)->sole();
    $delegatedManager = User::factory()->for($hrRole)->create([
        'permission_overrides' => [
            'users' => ['viewAny' => 'allow', 'view' => 'allow', 'create' => 'allow', 'update' => 'allow'],
        ],
    ]);
    $staffUser = User::factory()->create(['role' => UserRole::Staff]);

    Livewire::test(ListUsers::class)
        ->callAction(TestAction::make('toggle_active')->table($staffUser))
        ->assertHasNoActionErrors();

    expect($staffUser->fresh()->is_active)->toBeFalse()
        ->and($staffUser->fresh()->canAccessPanel(Filament::getDefaultPanel()))->toBeFalse();

    $latestActivity = Activity::query()->latest('id')->first();
    expect($latestActivity)->not->toBeNull()
        ->and($latestActivity->log_name)->toBe('user');

    $this->actingAs($delegatedManager);
    expect(Gate::allows('view', $staffUser))->toBeTrue()
        ->and(Gate::allows('update', $staffUser))->toBeTrue()
        ->and(Gate::allows('view', $admin))->toBeFalse()
        ->and(Gate::allows('update', $admin))->toBeFalse();
    $this->getJson("/users/{$admin->id}/permissions")->assertForbidden();

    $financeRole = UserRoleRecord::query()->where('base_role', UserRole::Finance->value)->sole();
    $financeMember = User::factory()->for($financeRole)->create();
    $this->actingAs($financeMember);
    expect(Gate::allows('viewAny', OvertimeRule::class))->toBeTrue()
        ->and(Gate::allows('viewAny', Employee::class))->toBeTrue();
});

it('allows delegated user and blueprint managers to use studio actions within their permission ceiling', function (): void {
    $teamLeadRole = UserRoleRecord::factory()->create([
        'name' => 'Team Lead',
        'operational_role' => UserRole::Staff,
        'permissions' => [
            'users' => ['viewAny' => 'allow', 'view' => 'allow', 'create' => 'allow', 'update' => 'allow'],
            'user-roles' => ['viewAny' => 'allow', 'create' => 'allow', 'update' => 'allow', 'delete' => 'allow'],
            'employees' => ['viewAny' => 'allow', 'view' => 'allow'],
        ],
    ]);
    $manager = User::factory()->for($teamLeadRole)->create(['name' => 'Delegated Lead']);
    $staffRole = UserRoleRecord::query()->where('base_role', UserRole::Staff->value)->sole();
    $teammate = User::factory()->for($staffRole)->create(['name' => 'Junior Staff']);

    $this->actingAs($manager);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $this->getJson("/users/{$manager->id}/permissions")->assertForbidden();
    $this->getJson("/user-roles/{$teamLeadRole->id}/edit")->assertForbidden();

    $this->get('/settings?section=user-roles')
        ->assertSuccessful()
        ->assertSee('Role blueprints');

    Livewire::test(ListUsers::class)
        ->assertActionVisible('blueprints')
        ->assertActionVisible(TestAction::make('permissions')->table($teammate));

    Livewire::test(EditUserPermissions::class, ['record' => $teammate->id])
        ->assertActionVisible('apply_preset')
        ->assertActionVisible('save_as_blueprint')
        ->set('data.permission_overrides.employees.viewAny', 'allow')
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Permissions::allows('employees', 'viewAny', user: $teammate->fresh()))->toBeTrue();

    Livewire::test(EditUserPermissions::class, ['record' => $teammate->id])
        ->set('data.permission_overrides.payroll-runs.approve', 'allow')
        ->call('save')
        ->assertHasFormErrors(['permission_overrides']);

    Livewire::test(CreateUserRole::class)
        ->fillForm([
            'name' => 'Escalated Role Attempt',
            'operational_role' => UserRole::Staff->value,
            'permissions.payroll-runs.approve' => 'allow',
        ])
        ->call('create')
        ->assertHasFormErrors(['permissions']);

    expect(UserRoleRecord::where('name', 'Escalated Role Attempt')->exists())->toBeFalse();

    Livewire::test(Settings::class)
        ->assertActionVisible(TestAction::make('clone')->table($staffRole))
        ->callAction(TestAction::make('clone')->table($staffRole), [
            'name' => 'Delegated Staff Preset',
            'description' => 'Created by delegated manager',
            'operational_role' => UserRole::Staff->value,
        ])
        ->assertHasNoActionErrors();

    expect(UserRoleRecord::where('name', 'Delegated Staff Preset')->exists())->toBeTrue();
});
