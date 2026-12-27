<?php

use App\Filament\Resources\CostEstimates\Pages\CreateCostEstimate;
use App\Filament\Resources\CostEstimates\Pages\EditCostEstimate;
use App\Models\CostEstimate;
use App\Models\Setting;
use App\Models\User;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Setting::createDefault();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));
});

it('renders the create estimator in the standard Filament form', function (): void {
    Livewire::test(CreateCostEstimate::class)
        ->assertSee('Product family')
        ->assertSee('Save estimate')
        ->assertSee('Cancel')
        ->assertDontSeeHtml('estimator-wizard')->assertSeeHtml('estimate-materials')
        ->assertDontSeeHtml('estimator-canvas-shell')
        ->assertDontSeeHtml('estimator-details-modal');
});

it('uses the standard edit form and keeps its estimate actions visible', function (): void {
    Livewire::test(EditCostEstimate::class, ['record' => CostEstimate::factory()->create(['formula_version' => 'sheetfed-v2'])->id])
        ->assertSee('Finalize')
        ->assertSee('Create Proforma')
        ->assertSee('Save estimate')
        ->assertSee('Cancel')
        ->assertDontSeeHtml('estimator-wizard')->assertSeeHtml('estimate-materials')
        ->assertDontSeeHtml('estimator-canvas-shell');
});

it('keeps the invalid field on the page when saving', function (): void {
    $page = Livewire::test(CreateCostEstimate::class)
        ->set('data.description', 'Wizard validation')
        ->set('data.services.comparison_quantities', 'invalid')
        ->call('create')
        ->assertHasFormErrors(['services.comparison_quantities' => 'regex']);

    $page->assertSeeHtml('estimate-quantities')->assertDontSeeHtml('estimator-wizard');
});
