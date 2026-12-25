<?php

use App\Filament\Resources\JobOrders\Pages\ViewJobOrder;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\User;
use App\UserRole;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('s3');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
});

test('job detail explains blockers and promotes the next action without duplicating it', function (): void {
    $job = JobOrder::factory()->create(['status' => 'draft']);
    $component = Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertSee('Production readiness')->assertSee('Ready for production')
        ->assertSee('Overview')->assertSee('Financials')
        ->assertDontSeeText('Agreed unit price')
        ->assertDontSeeText('Save changes')->assertDontSeeText('Save draft')
        ->assertActionVisible('activate');
    $actions = $component->instance()->getCachedHeaderActions();
    expect($actions[0])->toBeInstanceOf(Action::class)->and($actions[0]->getName())->toBe('activate')
        ->and($actions[1])->toBeInstanceOf(ActionGroup::class)
        ->and(array_keys($actions[1]->getFlatActions()))->not->toContain('activate');
});

test('material readiness distinguishes the base requirement reserve and units', function (): void {
    $item = InventoryItem::factory()->create(['name' => 'Book Paper', 'unit' => 'sheets']);
    $job = JobOrder::factory()->create(['status' => 'design', 'deliverables' => [['type' => 'artwork', 'label' => 'Cover']], 'paper' => [[
        'inventory_item_id' => $item->id, 'required_quantity' => 100, 'reserve_quantity' => 20,
    ]]]);
    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertSee('File required')->assertSee('Release blocked')->assertSee('Book Paper')->assertSee('sheets')
        ->assertSee('Reserve quantity')->assertSee('Shortage')
        ->assertDontSeeText('Add material')->assertDontSeeText('Add deliverable');
    expect($job->materials_summary[0])->toMatchArray(['planned' => 100.0, 'reserved' => 20.0, 'required' => 120.0, 'remaining' => 120.0]);
});

test('production users do not receive financial readiness details', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Production]));
    $job = JobOrder::factory()->create([
        'status' => 'production', 'uses_production_ticket' => true,
        'job_type' => 'packages', 'size' => 'A4', 'production_due_date' => today(), 'cost_reviewed_at' => now(),
        'subtotal' => 12345, 'estimated_production_costs' => ['labor' => 300],
    ]);
    $component = Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertSee('Job details')->assertDontSee('Manufacturing costs')
        ->assertDontSee('Financials')->assertDontSeeText('Subtotal');

    expect($component->get('data') ?? [])->not->toHaveKey('estimated_production_costs')
        ->not->toHaveKey('cost_calc_file')->not->toHaveKey('payments_sum_amount');
});

test('assigning a designer refreshes the brief without enabling edits', function (): void {
    $designer = User::factory()->create(['role' => UserRole::Design]);
    $job = JobOrder::factory()->create(['status' => 'design']);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->callAction('assign_designer', ['designer_id' => $designer->id, 'instructions' => 'Match the supplied proof.'])
        ->assertHasNoFormErrors()
        ->assertSeeText('Match the supplied proof.')
        ->assertSeeText($designer->name);
});

test('assigning a typist updates the read-only book order immediately', function (): void {
    $typist = User::factory()->create(['role' => UserRole::Typist]);
    $job = JobOrder::factory()->create(['status' => 'design', 'job_type' => 'books']);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->callAction('assign_typist', ['typist_id' => $typist->id])
        ->assertHasNoFormErrors()->assertSeeText($typist->name)
        ->assertActionHidden('assign_typist')->assertSeeText('Books');
});

test('the disabled job form shows saved book specifications, progress and shortcuts', function (): void {
    $job = JobOrder::factory()->create([
        'name' => 'Annual print edition', 'status' => 'production', 'job_type' => 'books',
        'production_mode' => 'make_to_stock', 'uses_production_ticket' => true, 'partner_id' => null,
        'quantity' => 1200, 'production_due_date' => today()->subDays(2), 'size' => 'A5',
        'services' => ['page_no' => 96, 'binding_type' => 'perfect', 'typing' => true],
        'remarks' => null, 'submission_date' => today()->subWeek(),
    ]);
    $job->forceFill(['recorded_output_quantity' => 300])->saveQuietly();

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertSeeText('300 of 1,200 produced')->assertSeeText('Typist')
        ->assertSeeInOrder(['Overview', 'Production', 'Materials', 'Artwork', 'Financials', 'Activity'])
        ->assertSeeText('Annual print edition')->assertSeeText('96')->assertSeeText('A5')
        ->assertActionVisible('log_production')->assertActionVisible('print_job_order');
});

test('design review action points to the file tabs', function (): void {
    $job = JobOrder::factory()->create(['status' => 'design', 'deliverables' => [['type' => 'artwork', 'label' => 'Cover']]]);
    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionVisible('review_files')->assertSeeHtml('relation=artwork');
});

test('financial sections respect the individual job financial permissions', function (): void {
    $job = JobOrder::factory()->create(['status' => 'draft', 'subtotal' => 10000, 'estimated_production_costs' => ['labor' => 500]]);
    $user = User::factory()->create(['role' => UserRole::Operations, 'permission_overrides' => [
        'job-orders' => ['view_selling_prices' => 'allow', 'view_manufacturing_costs' => 'deny', 'view_profitability' => 'deny', 'view_payments' => 'deny', 'set_agreed_price' => 'deny'],
    ]]);
    $this->actingAs($user);
    $page = Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertSee('Financials')->assertActionHidden('set_agreed_price')->set('activeRelationManager', 'financials')
        ->assertSee('Commercial documents')->assertSee('10,000.00 Birr')->assertDontSee('Manufacturing costs')
        ->assertDontSee('Profitability')->assertDontSee('Payment status');
    expect($page->get('data') ?? [])->not->toHaveKeys(['estimated_production_costs', 'actual_production_costs', 'calculation_snapshot']);
    $page->set('activeRelationManager', 'production')->assertSee('Manufacturing progress');
});

test('the finance modal records an agreed price without reopening the production brief', function (): void {
    $job = JobOrder::factory()->create(['status' => 'draft', 'quantity' => 25, 'subtotal' => 100, 'estimated_production_costs' => ['labor' => 70]]);
    $this->actingAs(User::factory()->create(['role' => UserRole::Finance]));
    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionVisible('set_agreed_price')->callAction('set_agreed_price', ['unit_price' => 7.25])
        ->assertHasNoActionErrors();
    expect((float) $job->refresh()->subtotal)->toBe(181.25)->and($job->services['commercial']['pricing_mode'])->toBe('agreed')
        ->and($job->estimated_production_costs)->toBe(['labor' => 70]);
});

test('the authorized financial tab renders real amounts with persistent workspace navigation', function (): void {
    $job = JobOrder::factory()->create(['status' => 'draft', 'subtotal' => 12345, 'estimated_production_costs' => ['labor' => 789],
        'actual_production_costs' => ['labor' => 456]]);
    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertSet('activeRelationManager', null)->set('activeRelationManager', 'financials')
        ->assertSee('Overview')->assertSee('Financials')->assertSeeHtml('job-workspace-tabs')
        ->assertDontSeeHtml('relation-manager-toolbar-tabs')
        ->assertSee('12,345.00 Birr')->assertSee('789.00 Birr')->assertSee('456.00 Birr');
});
