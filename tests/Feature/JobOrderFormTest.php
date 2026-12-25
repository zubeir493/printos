<?php

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\Pages\CreateJobOrder;
use App\Filament\Resources\JobOrders\Pages\EditJobOrder;
use App\Models\CostEstimate;
use App\Models\InventoryItem;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\Setting;
use App\Models\User;
use App\UserRole;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\ToggleButtons;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Operations]));
});

it('uses one compact production entry layout for creating and editing jobs', function (): void {
    $entry = Livewire::test(CreateJobOrder::class)
        ->assertSee('Job details')->assertSee('Production readiness')
        ->assertFormFieldExists('job_type', fn (ToggleButtons $field): bool => $field->isFullWidth()
            && array_keys($field->getOptions()) === ['books', 'packages', 'vouchers', 'labels', 'stickers'])
        ->assertFormSet(['job_type' => 'packages'])
        ->assertSee('Job description')->assertSee('Production due')->assertDontSee('Subtotal')
        ->assertFormFieldExists('paper')->assertFormFieldExists('deliverables')
        ->assertFormFieldDoesNotExist('services.components.0.machine_id')
        ->assertFormFieldExists('unit_price')->assertFormFieldExists('production_due_date');
    $sections = $entry->instance()->getSchema('form')->getComponents()[0]->getChildSchema()->getComponents();
    expect($sections[1]->getHeading())->toBe('Specifications')->and($sections[1]->isCollapsible())->toBeFalse();
    expect($entry->instance()->getSchema('form')->getComponents())->toHaveCount(2);
    $entry->set('data.job_type', 'books')->assertFormFieldIsVisible('services.typing')
        ->set('data.production_mode', 'make_to_stock')->assertDontSee('Price pending')->assertDontSee('Tax (VAT)');
    $component = Livewire::test(EditJobOrder::class, ['record' => JobOrder::factory()->create(['status' => 'draft'])->id])
        ->assertFormFieldExists('paper', fn (Repeater $component): bool => $component->isTable() && $component->isCompact() && count($component->getTableColumns()) === 3)
        ->assertFormFieldExists('deliverables', fn (Repeater $component): bool => $component->isTable() && $component->isCompact() && count($component->getTableColumns()) === 2)
        ->assertFormFieldExists('unit_price', fn ($component): bool => $component instanceof Hidden)->assertDontSee('Customer unit price')
        ->assertFormFieldExists('production_due_date')
        ->assertFormFieldExists('cost_estimate_id')
        ->assertFormFieldDoesNotExist('cost_calc_file')
        ->assertFormComponentActionExists('paper', 'add_paper')
        ->assertFormComponentActionExists('deliverables', 'add_deliverable');
    expect($component->instance()->getSchema('form')->getComponents())->toHaveCount(2);
});

it('saves only the relevant specifications when switching products', function (): void {
    $job = JobOrder::factory()->create([...jobOrderFormData(), 'status' => 'draft']);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->assertFormFieldIsVisible('services.diecutting_ups')
        ->assertFormFieldIsHidden('services.typing')
        ->set('data.services.diecutting_ups', '6')
        ->set('data.job_type', 'books')
        ->assertFormFieldIsVisible('services.typing')
        ->assertFormFieldIsHidden('services.diecutting_ups')
        ->set('data.services.typing', true)
        ->set('data.services.page_no', 40)
        ->set('data.job_type', 'vouchers')
        ->assertFormFieldIsHidden('services.typing')
        ->assertFormFieldIsHidden('services.diecutting_ups')
        ->assertFormFieldIsVisible('services.numbering_ups')
        ->set('data.services.numbering_ups', '8')
        ->call('save')->assertHasNoFormErrors();

    expect(JobOrder::query()->sole()->services)->toHaveKey('numbering_ups', '8')
        ->not->toHaveKeys(['typing', 'page_no', 'diecutting_ups']);
});

it('can add material and deliverable rows using the initial row actions', function (): void {
    $job = JobOrder::factory()->create([...jobOrderFormData(), 'status' => 'draft', 'paper' => [['inventory_item_id' => null, 'required_quantity' => 0]], 'deliverables' => [['label' => 'Artwork', 'type' => 'artwork']]]);
    $component = Livewire::test(EditJobOrder::class, ['record' => $job->id]);
    expect($component->get('data.paper'))->toHaveCount(1)
        ->and($component->get('data.deliverables'))->toHaveCount(1);

    $component->callFormComponentAction('paper', 'add_paper', arguments: ['item' => array_key_first($component->get('data.paper'))])
        ->callFormComponentAction('deliverables', 'add_deliverable', arguments: ['item' => array_key_first($component->get('data.deliverables'))]);
    expect($component->get('data.paper'))->toHaveCount(2)
        ->and($component->get('data.deliverables'))->toHaveCount(2);
});

it('creates a draft without manual material or file entry and opens it in strict mode', function (): void {
    $wasPreventingMissingAttributes = Model::preventsAccessingMissingAttributes();
    Model::preventAccessingMissingAttributes();
    try {
        $page = Livewire::test(CreateJobOrder::class)
            ->fillForm([...jobOrderFormData(), 'unit_price' => 5])
            ->call('create')->assertHasNoFormErrors();

        $job = JobOrder::query()->sole();
        $url = JobOrderResource::getUrl('view', ['record' => $job]);
        $page->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee($job->job_order_number);

        expect((string) $job->status)->toBe('draft')
            ->and($job->paper)->toBe([])
            ->and(array_column($job->deliverables, 'type'))->toBe(['artwork', 'dieline']);
    } finally {
        Model::preventAccessingMissingAttributes($wasPreventingMissingAttributes);
    }
});

it('clears customer billing fields when a draft becomes an internal job', function (): void {
    $job = JobOrder::factory()->create([
        'production_mode' => 'make_to_order',
        'job_type' => 'packages',
        'partner_id' => Partner::factory()->create(['is_customer' => true])->id,
        'due_date' => today()->addDays(30),
        'status' => 'draft',
    ]);

    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->set('data.production_mode', 'make_to_stock')
        ->assertFormFieldIsHidden('partner_id')
        ->assertActionHidden('set_agreed_price')
        ->call('save')->assertHasNoFormErrors();

    expect($job->fresh()->production_mode)->toBe('make_to_stock')
        ->and($job->fresh()->partner_id)->toBeNull()
        ->and($job->fresh()->due_date)->toBeNull();
});

it('records the agreed price through a contextual action and saves the configured VAT', function (bool $vatEnabled, float $tax, float $total): void {
    Setting::getSettings()->update(['vat_enabled' => $vatEnabled, 'vat_rate' => 15]);
    $component = Livewire::test(CreateJobOrder::class)->fillForm(jobOrderFormData())
        ->callAction('set_agreed_price', ['unit_price' => 2.5])->set('data.quantity', 10)
        ->assertDontSee('Subtotal')->assertDontSee('Tax (VAT)')->assertSet('data.unit_price', 2.5);
    $component->set('data.subtotal', 999)->set('data.tax_amount', 999)->set('data.total', 999)
        ->call('create')->assertHasNoFormErrors();
    $job = JobOrder::query()->sole();
    expect((float) $job->subtotal)->toBe(25.0)->and((float) $job->tax_amount)->toBe($tax)->and((float) $job->total)->toBe($total);
})->with([[true, 3.75, 28.75], [false, 0.0, 25.0]]);

it('loads the effective unit price for an existing job and recalculates when quantity changes', function (): void {
    Setting::getSettings()->update(['vat_enabled' => true, 'vat_rate' => 15]);
    $job = JobOrder::factory()->create(['quantity' => 4, 'subtotal' => 100, 'tax_amount' => 15, 'partner_id' => Partner::factory()->create(['is_customer' => true])->id, 'due_date' => today()->addDays(30), 'job_type' => 'packages']);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->assertSet('data.unit_price', 25.0)
        ->set('data.quantity', 8)
        ->call('save')->assertHasNoFormErrors();
    expect((float) $job->fresh()->subtotal)->toBe(200.0)->and((float) $job->fresh()->total)->toBe(230.0);
});

it('preserves the stored subtotal when the effective unit price is recurring', function (): void {
    Setting::getSettings()->update(['vat_enabled' => false]);
    $job = JobOrder::factory()->create(['quantity' => 3, 'subtotal' => 10, 'tax_amount' => 0, 'partner_id' => Partner::factory()->create(['is_customer' => true])->id, 'due_date' => today()->addDays(30), 'job_type' => 'packages']);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])->call('save')->assertHasNoFormErrors();
    expect((float) $job->fresh()->subtotal)->toBe(10.0);
});

it('saves the materials and deliverables entered in the table repeaters', function (): void {
    $paper = InventoryItem::factory()->create(['type' => 'raw_material']);
    $job = JobOrder::factory()->create([...jobOrderFormData(), 'status' => 'draft']);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->fillForm(['unit_price' => 5, 'quantity' => 2,
            'paper' => [['inventory_item_id' => $paper->id, 'required_quantity' => 20, 'reserve_quantity' => 2]],
            'deliverables' => [['label' => 'Cover', 'type' => 'artwork'], ['label' => 'Body', 'type' => 'text_file']],
        ])->call('save')->assertHasNoFormErrors();
    $job = JobOrder::query()->sole();
    expect((float) $job->subtotal)->toBe(10.0)->and($job->paper)->toHaveCount(1)
        ->and($job->paper[0]['inventory_item_id'])->toEqual($paper->id)->and($job->deliverables)->toHaveCount(2);
});

it('rejects negative unit prices', function (): void {
    Livewire::test(CreateJobOrder::class)->fillForm(jobOrderFormData())
        ->callAction('set_agreed_price', ['unit_price' => -1])->assertHasActionErrors(['unit_price' => 'min']);
    expect(JobOrder::count())->toBe(0);
});

it('links a finalized estimate directly on the job form and clears it when unselected', function (): void {
    $formData = jobOrderFormData();
    $estimate = CostEstimate::factory()->create([
        'status' => 'finalized', 'job_type' => 'packages', 'quantity' => 1,
        'partner_id' => $formData['partner_id'], 'overhead_amount' => 12,
    ]);
    $estimate->lines()->create(['category' => 'Machine', 'label' => 'Press', 'quantity' => 1, 'unit_cost' => 30, 'total' => 30, 'unit' => 'hour']);
    Livewire::test(CreateJobOrder::class)->fillForm($formData)->set('data.cost_estimate_id', $estimate->id)
        ->call('create')->assertHasNoFormErrors();
    $job = JobOrder::query()->sole();
    expect($job->cost_estimate_id)->toBe($estimate->id)
        ->and($job->estimated_production_costs['press'])->toEqual(30)
        ->and($job->cost_calc_file)->toBeNull();

    Livewire::test(EditJobOrder::class, ['record' => $job->id])->set('data.cost_estimate_id', null)
        ->call('save')->assertHasNoFormErrors();
    expect($job->refresh()->cost_estimate_id)->toBeNull()
        ->and($job->estimated_production_costs)->toBeNull();
});

it('rejects an estimate for a different run quantity', function (): void {
    $formData = jobOrderFormData();
    $estimate = CostEstimate::factory()->create([
        'status' => 'finalized', 'job_type' => 'packages', 'quantity' => 2, 'partner_id' => $formData['partner_id'],
    ]);
    Livewire::test(CreateJobOrder::class)->fillForm($formData)->set('data.cost_estimate_id', $estimate->id)
        ->call('create')->assertHasFormErrors(['cost_estimate_id']);
    expect(JobOrder::count())->toBe(0);
});

/** @return array<string, mixed> */
function jobOrderFormData(): array
{
    return [
        'production_mode' => 'make_to_order', 'partner_id' => Partner::factory()->create(['is_customer' => true])->id,
        'job_type' => 'packages', 'submission_date' => today()->toDateString(), 'due_date' => today()->addDays(30)->toDateString(),
        'name' => 'Carton', 'quantity' => 1,
    ];
}

it('restricts an internal estimate review to manufacturing costs', function (): void {
    Livewire::test(CreateJobOrder::class)->fillForm(['production_mode' => 'make_to_stock', 'job_type' => 'books', 'name' => 'Internal book', 'quantity' => 100])
        ->assertActionHidden('set_agreed_price')->call('reviewEstimate')
        ->assertSee('Full production cost')->assertDontSee('Unit selling price')
        ->assertDontSee('Final Price')->assertDontSee('Customer (optional)')->assertDontSee('Profit method');
});
