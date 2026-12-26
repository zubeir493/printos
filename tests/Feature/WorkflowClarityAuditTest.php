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
        ->assertSee('Production readiness')->assertSee('Ready for release')
        ->assertFormFieldDisabled('name')->assertFormFieldDisabled('quantity')
        ->assertFormFieldDisabled('production_mode')->assertFormFieldDisabled('partner_id')
        ->assertFormFieldDoesNotExist('unit_price')->assertFormFieldDisabled('production_due_date')
        ->assertFormFieldDisabled('paper')->assertFormFieldDisabled('deliverables')
        ->assertFormFieldDisabled('instructions')->assertFormFieldDisabled('remarks')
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
        ->assertSee('Approve all required artwork and text files.')->assertSee('Book Paper')->assertSee('sheets')
        ->assertSee('Reserve quantity')->assertSee('Short incl. reserve')
        ->assertDontSeeText('Add material')->assertDontSeeText('Add deliverable');
    expect($job->materials_summary[0])->toMatchArray(['planned' => 100.0, 'reserved' => 20.0, 'required' => 120.0, 'remaining' => 120.0]);
});

test('production users do not receive financial readiness details', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Production]));
    $job = JobOrder::factory()->create([
        'status' => 'production', 'uses_production_ticket' => true,
        'job_type' => 'packages', 'size' => 'A4', 'production_due_date' => today(), 'cost_reviewed_at' => now(),
        'subtotal' => 12345, 'estimated_production_costs' => json_encode(['labor' => 300]),
    ]);
    $component = Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertSee('Job details')->assertDontSee('Production costing')
        ->assertFormFieldDoesNotExist('unit_price')->assertFormFieldDoesNotExist('due_date')
        ->assertFormFieldDoesNotExist('cost_estimate_id')->assertDontSeeText('Subtotal');

    expect($component->get('data'))->not->toHaveKey('estimated_production_costs')
        ->not->toHaveKey('cost_calc_file')->not->toHaveKey('payments_sum_amount');
    expect($component->get('data.unit_price'))->toBeNull()
        ->and($component->get('data.subtotal'))->toBeNull();
});

test('assigning a designer refreshes the brief without enabling edits', function (): void {
    $designer = User::factory()->create(['role' => UserRole::Design]);
    $job = JobOrder::factory()->create(['status' => 'design']);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->callAction('assign_designer', ['designer_id' => $designer->id, 'instructions' => 'Match the supplied proof.'])
        ->assertHasNoFormErrors()
        ->assertFormSet(['instructions' => 'Match the supplied proof.'])
        ->assertFormFieldDisabled('instructions')
        ->assertSeeText($designer->name);
});

test('assigning a typist updates the read-only book order immediately', function (): void {
    $typist = User::factory()->create(['role' => UserRole::Typist]);
    $job = JobOrder::factory()->create(['status' => 'design', 'job_type' => 'books']);

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->callAction('assign_typist', ['typist_id' => $typist->id])
        ->assertHasNoFormErrors()->assertSeeText($typist->name)
        ->assertActionHidden('assign_typist')->assertFormFieldDisabled('job_type');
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
        ->assertSeeInOrder(['Job details', 'Specifications', 'Materials and files', 'Notes', 'Schedule and proof'])
        ->assertFormSet([
            'name' => $job->name, 'job_type' => 'books', 'quantity' => 1200, 'size' => 'A5',
            'services.binding_type' => 'perfect', 'services.page_no' => 96, 'services.typing' => true,
            'production_due_date' => $job->production_due_date->toDateString(),
        ])
        ->assertFormFieldDisabled('job_type')->assertFormFieldDisabled('services.typing')
        ->assertFormFieldDisabled('services.binding_type')->assertFormFieldDoesNotExist('unit_price')
        ->assertActionVisible('log_production')->assertActionVisible('print_job_order');
});

test('design review action points to the file tabs', function (): void {
    $job = JobOrder::factory()->create(['status' => 'design', 'deliverables' => [['type' => 'artwork', 'label' => 'Cover']]]);
    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertActionVisible('review_files')->assertSeeHtml('id="job-order-files"');
});
