<?php

use App\Filament\Resources\JobOrders\Pages\CreateJobOrder;
use App\Filament\Resources\JobOrders\Pages\EditJobOrder;
use App\Filament\Resources\JobOrders\Pages\ViewJobOrder;
use App\Models\Dieline;
use App\Models\JobOrder;
use App\Models\Partner;
use App\Models\User;
use App\Services\JobOrderPrintPdf;
use App\Services\JobOrders\JobSpecificationNormalizer;
use App\UserRole;
use Filament\Facades\Filament;
use Filament\Forms\Components\TagsInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Operations]));
});

it('keeps only print-ready and new design artwork options and strips inactive brief on save', function (): void {
    $customer = Partner::factory()->create(['is_customer' => true]);

    Livewire::test(CreateJobOrder::class)
        ->fillForm([
            'production_mode' => 'make_to_order',
            'partner_id' => $customer->id,
            'job_type' => 'packages',
            'submission_date' => today()->toDateString(),
            'production_due_date' => today()->addWeek()->toDateString(),
            'name' => 'Box Artwork',
            'quantity' => 500,
        ])
        ->set('data.services.product.artwork_source', 'new_design')
        ->set('data.services.product.design_brief', 'Clean minimal layout')
        ->set('data.services.product.artwork_source', 'print_ready')
        ->call('create')
        ->assertHasNoFormErrors();

    $job = JobOrder::query()->where('name', 'Box Artwork')->sole();
    expect($job->services['product']['artwork_source'])->toBe('print_ready')
        ->and($job->services['product'])->not->toHaveKeys(['design_brief', 'previous_job_order_id', 'artwork_changes'])
        ->and($job->services)->not->toHaveKeys(['new_design', 'redesign']);
});

it('removes spot entries when switching CMYK to Pantone and back to CMYK', function (): void {
    $customer = Partner::factory()->create(['is_customer' => true]);

    Livewire::test(CreateJobOrder::class)
        ->fillForm([
            'production_mode' => 'make_to_order',
            'partner_id' => $customer->id,
            'job_type' => 'packages',
            'submission_date' => today()->toDateString(),
            'production_due_date' => today()->addWeek()->toDateString(),
            'name' => 'Carton CMYK',
            'quantity' => 1000,
        ])
        ->set('data.services.components.0.print_sides', 'one')
        ->set('data.services.components.0.front.types', ['spot'])
        ->set('data.services.components.0.front.spots', ['186 C', '123 C'])
        ->assertFormFieldExists('services.components.0.front.spots', fn (TagsInput $field): bool => $field->getExtraFieldWrapperAttributes()['class'] === 'spec-tags-input'
            && str_contains($field->getExtraInputAttributes()['x-bind:placeholder'], 'state?.length'))
        ->set('data.services.components.0.front.types', ['cmyk'])
        ->set('data.services.components.0.front.process', ['C', 'M', 'Y', 'K'])
        ->call('create')
        ->assertHasNoFormErrors();

    $job = JobOrder::query()->sole();
    expect($job->services['components'][0]['front']['mode'])->toBe('cmyk')
        ->and($job->services['components'][0]['front']['types'])->toBe(['cmyk'])
        ->and($job->services['components'][0]['front'])->not->toHaveKey('spots')
        ->and($job->services['components'][0]['front_colors'])->toBe(4)
        ->and($job->services['components'][0]['back_colors'])->toBe(0);

    $pdfServices = app(JobOrderPrintPdf::class)->dataFor($job)['services'];
    expect(implode(' | ', $pdfServices))
        ->toContain('4/0')
        ->not->toContain('186 C')
        ->not->toContain('123 C');
});

it('deduplicates spot codes by case and whitespace while keeping C and U distinct', function (): void {
    $normalizer = app(JobSpecificationNormalizer::class);

    expect($normalizer->normalizeSpotCodes(['186  c', '186 C', ' 186 u ', '123 C', '123  c']))
        ->toBe(['186 C', '186 U', '123 C']);
});

it('computes accurate front and back color notation for all reference combinations', function (
    string $sides,
    array $front,
    bool $backSame,
    ?array $back,
    int $expectedFront,
    int $expectedBack,
    string $expectedNotation,
): void {
    $component = [
        'role' => 'stock',
        'print_sides' => $sides,
        'front' => $front,
        'back_same_as_front' => $backSame,
    ];
    if ($back !== null) {
        $component['back'] = $back;
    }

    $desc = app(JobSpecificationNormalizer::class)->describeComponentInks($component);

    expect($desc['front_colors'])->toBe($expectedFront)
        ->and($desc['back_colors'])->toBe($expectedBack)
        ->and($desc['notation'])->toBe($expectedNotation);
})->with([
    '4/0' => ['one', ['types' => ['cmyk'], 'process' => ['C', 'M', 'Y', 'K']], false, null, 4, 0, '4/0'],
    '4/4' => ['both', ['types' => ['cmyk'], 'process' => ['C', 'M', 'Y', 'K']], true, null, 4, 4, '4/4'],
    '4/1' => ['both', ['types' => ['cmyk'], 'process' => ['C', 'M', 'Y', 'K']], false, ['types' => ['cmyk'], 'process' => ['K']], 4, 1, '4/1'],
    '4/2 spec example' => ['both', ['mode' => 'cmyk'], false, ['mode' => 'spot', 'spots' => ['186 C', '123 C']], 4, 2, '4/2'],
    '2/0 duplicate spot' => ['one', ['types' => ['spot'], 'spots' => ['186 C', '186  c', '123 U']], false, null, 2, 0, '2/0'],
    '5/1 combined cmyk and spot' => ['both', ['types' => ['cmyk', 'spot'], 'process' => ['C', 'M', 'Y', 'K'], 'spots' => ['877 C']], false, ['types' => ['cmyk'], 'process' => ['K']], 5, 1, '5/1'],
    'unprinted' => ['unprinted', ['types' => ['cmyk'], 'process' => ['C', 'M', 'Y', 'K']], true, ['types' => ['spot'], 'spots' => ['186 C']], 0, 0, 'Unprinted'],
]);

it('clears active back ink data when switching from both sides to one side and persists consistently', function (): void {
    $customer = Partner::factory()->create(['is_customer' => true]);

    Livewire::test(CreateJobOrder::class)
        ->fillForm([
            'production_mode' => 'make_to_order',
            'partner_id' => $customer->id,
            'job_type' => 'packages',
            'submission_date' => today()->toDateString(),
            'production_due_date' => today()->addWeek()->toDateString(),
            'name' => 'Flip Print Carton',
            'quantity' => 500,
        ])
        ->set('data.services.components.0.print_sides', 'both')
        ->set('data.services.components.0.front.types', ['cmyk'])
        ->set('data.services.components.0.front.process', ['C', 'M', 'Y', 'K'])
        ->set('data.services.components.0.back_same_as_front', 'different')
        ->set('data.services.components.0.back.types', ['spot'])
        ->set('data.services.components.0.back.spots', ['186 C', '123 C'])
        ->call('create')
        ->assertHasNoFormErrors();

    $job = JobOrder::query()->sole();
    expect($job->services['components'][0]['front_colors'])->toBe(4)
        ->and($job->services['components'][0]['back_colors'])->toBe(2)
        ->and($job->services['components'][0]['back_same_as_front'])->toBeFalse()
        ->and($job->services['components'][0]['back']['spots'])->toBe(['186 C', '123 C']);

    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->set('data.services.printing_ups', '4')->set('data.services.diecutting_ups', '4')
        ->call('save')->assertHasNoFormErrors();
    $pdfData = app(JobOrderPrintPdf::class)->dataFor($job->refresh());
    expect(implode(' | ', $pdfData['services']))
        ->toContain('4/2')
        ->toContain('186 C')
        ->toContain('123 C')
        ->toContain('Print & die-cut ups: 4')
        ->not->toContain('Printing ups: 4');

    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->assertFormSet([
            'services.components.0.print_sides' => 'both',
            'services.components.0.front.types' => ['cmyk'],
            'services.components.0.back_same_as_front' => 'different',
            'services.components.0.back.types' => ['spot'],
        ])
        ->set('data.services.components.0.print_sides', 'one')
        ->call('save')
        ->assertHasNoFormErrors();

    $job->refresh();
    expect($job->services['components'][0]['print_sides'])->toBe('one')
        ->and($job->services['components'][0]['back_colors'])->toBe(0)
        ->and($job->services['components'][0])->not->toHaveKey('back')
        ->and($job->services['components'][0])->not->toHaveKey('back_same_as_front');

    $reloadedPdf = implode(' | ', app(JobOrderPrintPdf::class)->dataFor($job)['services']);
    expect($reloadedPdf)->toContain('4/0')->not->toContain('186 C');

    Livewire::test(ViewJobOrder::class, ['record' => $job->id])
        ->assertFormSet([
            'services.components.0.print_sides' => 'one',
            'services.components.0.front.types' => ['cmyk'],
        ]);
});

it('requires an ink type, CMYK channels when CMYK is active, and spot codes when Pantone is active', function (): void {
    $customer = Partner::factory()->create(['is_customer' => true]);

    Livewire::test(CreateJobOrder::class)
        ->fillForm([
            'production_mode' => 'make_to_order',
            'partner_id' => $customer->id,
            'job_type' => 'packages',
            'submission_date' => today()->toDateString(),
            'production_due_date' => today()->addWeek()->toDateString(),
            'name' => 'No Ink Type',
            'quantity' => 500,
        ])
        ->set('data.services.components.0.print_sides', 'one')
        ->set('data.services.components.0.front.types', [])
        ->call('create')
        ->assertHasErrors(['data.services.components.0.front.types']);

    Livewire::test(CreateJobOrder::class)
        ->fillForm([
            'production_mode' => 'make_to_order',
            'partner_id' => $customer->id,
            'job_type' => 'packages',
            'submission_date' => today()->toDateString(),
            'production_due_date' => today()->addWeek()->toDateString(),
            'name' => 'Spot Missing',
            'quantity' => 500,
        ])
        ->set('data.services.components.0.print_sides', 'one')
        ->set('data.services.components.0.front.types', ['spot'])
        ->set('data.services.components.0.front.spots', [])
        ->call('create')
        ->assertHasFormErrors(['services.components.0.front.spots']);

    Livewire::test(CreateJobOrder::class)
        ->fillForm([
            'production_mode' => 'make_to_order',
            'partner_id' => $customer->id,
            'job_type' => 'packages',
            'submission_date' => today()->toDateString(),
            'production_due_date' => today()->addWeek()->toDateString(),
            'name' => 'CMYK Missing',
            'quantity' => 500,
        ])
        ->set('data.services.components.0.print_sides', 'one')
        ->set('data.services.components.0.front.types', ['cmyk'])
        ->set('data.services.components.0.front.process', [])
        ->call('create')
        ->assertHasErrors(['data.services.components.0.front.process']);

    expect(JobOrder::count())->toBe(0);
});

it('flags contradictory legacy keys including redesign without mutating the database on read and keeps PDFs printable without pricing', function (): void {
    $legacyServices = [
        'new_design' => true,
        'redesign' => true,
        'new_dielines' => true,
        'old_dielines' => true,
        'one_side_print' => true,
        'back_side_print' => true,
        'full_color' => true,
        'panton_no1' => '186 C',
    ];

    $job = JobOrder::factory()->create([
        'job_type' => 'packages',
        'status' => 'draft',
        'subtotal' => 9876,
        'total' => 11357.40,
        'services' => $legacyServices,
    ]);

    $reviewFlags = app(JobSpecificationNormalizer::class)->reviewFlagsFor('packages', $job->services);
    expect($reviewFlags)->toHaveCount(3);

    $pdf = app(JobOrderPrintPdf::class)->dataFor($job);
    expect(implode(' ', $pdf['services']))
        ->not->toContain('9876')
        ->not->toContain('11357');

    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->assertSee('Specification review needed')
        ->assertFormSet(['services.product.artwork_source' => 'new_design']);

    expect($job->fresh()->services)->toBe($legacyServices);
});

it('never leaks commercial data or crashes when printing structured specifications', function (): void {
    $job = JobOrder::factory()->create([
        'job_type' => 'packages',
        'services' => [
            'spec_version' => 1,
            'costing_version' => 'sheetfed-v2',
            'product' => ['artwork_source' => 'new_design', 'dieline_source' => 'existing', 'design_brief' => 'Clean box'],
            'components' => [[
                'role' => 'stock',
                'print_sides' => 'both',
                'front' => ['mode' => 'cmyk'],
                'back_same_as_front' => false,
                'back' => ['mode' => 'spot', 'spots' => ['186 C', '123 C']],
            ]],
            'commercial' => ['net_sell' => 45678.99, 'margin_percent' => 33.5],
            'finishing' => [['name' => 'Die cutting', 'machine_id' => 1, 'setup_cost' => 999]],
        ],
    ]);

    $lines = app(JobOrderPrintPdf::class)->dataFor($job)['services'];
    $joined = implode(' | ', $lines);

    expect($joined)
        ->toContain('New design')
        ->toContain('4/2')
        ->not->toContain('45678')
        ->not->toContain('33.5')
        ->not->toContain('setup_cost')
        ->not->toContain('999');
});

it('prefills finished size when choosing an existing dieline', function (): void {
    $dieline = Dieline::factory()->create(['name' => 'Perfume Carton Die']);

    Livewire::test(CreateJobOrder::class)
        ->set('data.job_type', 'packages')
        ->set('data.services.product.dieline_source', 'existing')
        ->set('data.services.product.dieline_id', $dieline->id)
        ->assertFormSet(['size' => '160 x 50 x 90 mm']);
});

it('supports dieline as a deliverable type and checks linked dielines for production readiness', function (): void {
    $customer = Partner::factory()->create(['is_customer' => true]);

    Livewire::test(CreateJobOrder::class)
        ->fillForm([
            'production_mode' => 'make_to_order',
            'partner_id' => $customer->id,
            'job_type' => 'packages',
            'submission_date' => today()->toDateString(),
            'production_due_date' => today()->addWeek()->toDateString(),
            'name' => 'Carton With Dieline Deliverable',
            'quantity' => 500,
            'services.components.0.print_sides' => 'unprinted',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $job = JobOrder::query()->sole();
    Livewire::test(EditJobOrder::class, ['record' => $job->id])
        ->fillForm(['deliverables' => [['label' => 'Main box dieline', 'type' => 'dieline']]])
        ->call('save')->assertHasNoFormErrors();
    expect($job->refresh()->deliverableOptionsForType('dieline'))->toBe(['Main box dieline' => 'Main box dieline'])
        ->and($job->isReadyForProduction())->toBeFalse()
        ->and($job->productionReleaseIssues())->toContain('Link a dieline for each required dieline deliverable.');

    Dieline::factory()->create(['job_order_id' => $job->id, 'name' => 'Linked Box Die']);

    expect($job->refresh()->isReadyForProduction())->toBeTrue()
        ->and($job->productionReleaseIssues())->not->toContain('Link a dieline for each required dieline deliverable.');
});
