<?php

use App\Filament\Resources\CostEstimates\CostEstimateResource;
use App\Models\User;
use App\UserRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the panel renders a local initials avatar and the current product name', function (): void {
    $this->actingAs(User::factory()->create(['name' => 'Sam Taylor', 'role' => UserRole::Admin]));

    $this->get('/')->assertSuccessful()->assertDontSee('Packledge logo')
        ->assertSee('data:image/svg+xml;base64,', false)->assertDontSee('ui-avatars.com');
});

test('cost estimates are available to users who can see costing', function (string $role): void {
    $this->actingAs(User::factory()->create(['role' => UserRole::from($role)]));
    Filament::setCurrentPanel(Filament::getDefaultPanel());

    $navigationUrls = collect(Filament::getNavigation())
        ->flatMap(fn ($group) => $group->getItems())
        ->map(fn ($item) => $item->getUrl());

    $canSeeCosting = in_array($role, ['admin', 'finance', 'operations'], true);
    expect(CostEstimateResource::canAccess())->toBe($canSeeCosting)
        ->and($navigationUrls->contains(fn (?string $url): bool => str_contains($url ?? '', '/cost-estimates')))->toBe($canSeeCosting);
})->with(['admin', 'design', 'finance', 'hr', 'operations', 'production', 'retail', 'sales', 'typist', 'warehouse']);

test('filament page titles append the brand name once', function (string $uri, string $expectedTitle): void {
    config(['app.name' => 'PrintOS']);
    $this->actingAs(User::factory()->create(['role' => UserRole::Admin]));

    $response = $this->get($uri);

    $response->assertSuccessful();

    preg_match('/<title>\s*(.*?)\s*<\/title>/s', $response->getContent(), $matches);

    $title = preg_replace('/\s+/', ' ', trim($matches[1] ?? ''));

    expect($title)->toBe($expectedTitle)
        ->and(substr_count($title, 'PrintOS'))->toBe(1);
})->with([
    'dashboard' => ['/', 'Dashboard - PrintOS'],
    'cost estimates' => ['/cost-estimates', 'Cost Estimates - PrintOS'],
]);

test('the shared panel uses spa navigation for page loading feedback', function (): void {
    expect(Filament::getDefaultPanel()->hasSpaMode())->toBeTrue();
});

test('filament shell normalizes titles in installed app windows', function (): void {
    expect(file_get_contents(resource_path('views/vendor/filament-panels/components/layout/base.blade.php')))
        ->toContain('(display-mode: standalone)')
        ->toContain('livewire:navigated')
        ->toContain('normalizeStandaloneTitle');
});
