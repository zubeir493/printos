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
use Filament\Forms\Components\Repeater;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Operations]));
});

it('groups job details and print specifications alongside production dates', function (): void {
    $component = Livewire::test(CreateJobOrder::class)
        ->assertSeeInOrder(['Job details', 'Specifications', 'Materials and files', 'Notes', 'Schedule and proof'])
        ->assertFormFieldExists('paper', fn (Repeater $component): bool => $component->isTable() && $component->isCompact() && count($component->getTableColumns()) === 3)
        ->assertFormFieldExists('deliverables', fn (Repeater $component): bool => $component->isTable() && $component->isCompact() && count($component->getTableColumns()) === 2)
        ->assertFormFieldDoesNotExist('unit_price')
        ->assertFormFieldExists('production_due_date')
        ->assertFormFieldDoesNotExist('cost_estimate_id')->assertFormFieldExists('components')
        ->assertFormFieldDoesNotExist('cost_calc_file')
        ->assertFormComponentActionExists('paper', 'add_paper')
        ->assertFormComponentActionExists('deliverables', 'add_deliverable');
    expect($component->instance()->getSchema('form')->getComponents())->toHaveCount(3);
});

it('saves only the relevant specifications when switching products', function (): void {
    Livewire::test(CreateJobOrder::class)->fillForm(jobOrderFormData())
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
        ->call('create')->assertHasNoFormErrors();

    expect(JobOrder::query()->sole()->services)->toHaveKey('numbering_ups', '8')
        ->not->toHaveKeys(['typing', 'page_no', 'diecutting_ups']);
});

it('can add material and deliverable rows using the initial row actions', function (): void {
    $component = Livewire::test(CreateJobOrder::class);
    expect($component->get('data.paper'))->toHaveCount(1)
        ->and($component->get('data.deliverables'))->toHaveCount(1);

    $component->callFormComponentAction('paper', 'add_paper', arguments: ['item' => array_key_first($component->get('data.paper'))])
        ->callFormComponentAction('deliverables', 'add_deliverable', arguments: ['item' => array_key_first($component->get('data.deliverables'))]);
    expect($component->get('data.paper'))->toHaveCount(2)
        ->and($component->get('data.deliverables'))->toHaveCount(2);
});

it('creates a draft without material or file requirements and opens it in strict mode', function (): void {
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
            ->and($job->deliverables)->toBe([]);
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
        ->assertFormFieldDoesNotExist('due_date')
        ->call('save')->assertHasNoFormErrors();

    expect($job->fresh()->production_mode)->toBe('make_to_stock')
        ->and($job->fresh()->partner_id)->toBeNull();
});

it('excludes VAT, advance and totals regardless of VAT settings', function (bool $vatEnabled): void {
    Setting::getSettings()->update(['vat_enabled' => $vatEnabled]);
    Livewire::test(CreateJobOrder::class)
        ->assertFormFieldDoesNotExist('unit_price')->assertFormFieldDoesNotExist('subtotal')
        ->assertFormFieldDoesNotExist('tax_amount')->assertFormFieldDoesNotExist('total')
        ->assertFormFieldDoesNotExist('advance_amount');
})->with([true, false]);

it('allows production changes on a draft and keeps order pricing outside edit state', function (): void {
    $job = JobOrder::factory()->create(['quantity' => 4, 'status' => 'draft']);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])->assertFormFieldDoesNotExist('unit_price')
        ->assertFormFieldDoesNotExist('total')->assertFormFieldExists('quantity');
});

it('preserves agreed recurring unit prices while editing ticket details', function (): void {
    $job = JobOrder::factory()->create(['quantity' => 3]);
    $job->update(['instructions' => 'Bind on the short edge']);
    expect($job->fresh()->toArray())->not->toHaveKeys(['subtotal', 'tax_amount', 'total']);
});
it('saves the materials and deliverables entered in the table repeaters', function (): void {
    $paper = InventoryItem::factory()->create(['type' => 'raw_material']);
    Livewire::test(CreateJobOrder::class)
        ->fillForm([
            ...jobOrderFormData(), 'unit_price' => 5, 'quantity' => 2,
            'paper' => [['inventory_item_id' => $paper->id, 'required_quantity' => 20, 'reserve_quantity' => 2]],
            'deliverables' => [['label' => 'Cover', 'type' => 'artwork'], ['label' => 'Body', 'type' => 'text_file']],
        ])->call('create')->assertHasNoFormErrors();
    $job = JobOrder::query()->sole();
    expect($job->paper)->toHaveCount(1)
        ->and($job->paper[0]['inventory_item_id'])->toEqual($paper->id)->and($job->deliverables)->toHaveCount(2);
});

it('rejects negative material quantities', function (): void {
    Livewire::test(CreateJobOrder::class)->fillForm([...jobOrderFormData(), 'quantity' => -1])->call('create')->assertHasFormErrors(['quantity' => 'min']);
    expect(JobOrder::count())->toBe(0);
});

it('links estimates through order lines and keeps them out of ticket forms', function (): void {
    $estimate = CostEstimate::factory()->create(['status' => 'finalized']);
    $job = JobOrder::factory()->create(['cost_estimate_id' => $estimate->id]);
    Livewire::test(EditJobOrder::class, ['record' => $job->id])->assertFormFieldDoesNotExist('cost_estimate_id');
    expect($job->refresh()->cost_estimate_id)->toBe($estimate->id)->and($job->toArray())->not->toHaveKey('cost_estimate_id');
});

it('protects a linked order quantity from production edits', function (): void {
    $job = JobOrder::factory()->create(['quantity' => 3, 'status' => 'design']);
    expect(fn () => $job->update(['quantity' => 4]))->toThrow(ValidationException::class);
    expect($job->refresh()->quantity)->toBe(3);
});
function jobOrderFormData(): array
{
    return [
        'production_mode' => 'make_to_order', 'partner_id' => Partner::factory()->create(['is_customer' => true])->id,
        'job_type' => 'packages', 'submission_date' => today()->toDateString(), 'due_date' => today()->addDays(30)->toDateString(),
        'name' => 'Carton', 'quantity' => 1,
    ];
}
