<?php

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Resources\JobOrders\RelationManagers\ArtworksRelationManager;
use App\Filament\Resources\JobOrders\RelationManagers\MaterialRequestsRelationManager;
use App\Filament\Resources\JobOrders\RelationManagers\TextFilesRelationManager;
use App\Filament\Resources\SalesOrders\RelationManagers\PaymentsRelationManager;
use App\Filament\Support\RelationManagerToolbarTabs;
use App\Models\User;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('relation manager tabs render in the table toolbar with parent tab switching', function (): void {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

    $tabs = RelationManagerToolbarTabs::tabsForResource(JobOrderResource::class);

    expect($tabs)
        ->toHaveCount(3)
        ->and(array_column($tabs, 'manager'))->toBe([
            ArtworksRelationManager::class,
            TextFilesRelationManager::class,
            MaterialRequestsRelationManager::class,

        ]);

    $html = view('filament.tables.relation-manager-toolbar-tabs', [
        'activeManager' => ArtworksRelationManager::class,
        'tabs' => $tabs,
    ])->render();

    expect($html)
        ->toContain('relation-manager-toolbar-tabs')
        ->toContain('Related records')
        ->toContain("\$wire.\$parent.\$set('activeRelationManager', '0')")
        ->toContain("\$wire.\$parent.\$set('activeRelationManager', '1')")
        ->toContain("\$wire.\$parent.\$set('activeRelationManager', '2')");
});

test('relation manager toolbar tabs are omitted for resources with one visible relation', function (): void {
    Filament::setCurrentPanel(Filament::getDefaultPanel());
    $this->actingAs(User::factory()->create(['role' => UserRole::Finance]));

    $html = view('filament.tables.relation-manager-toolbar-tabs', [
        'activeManager' => PaymentsRelationManager::class,
    ])->render();

    expect($html)->toContain('relation-manager-toolbar-tabs')->and(is_file(app_path('Filament/Resources/JobOrders/RelationManagers/PaymentsRelationManager.php')))->toBeFalse();
});
