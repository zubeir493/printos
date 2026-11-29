<?php

use Filament\Facades\Filament;

test('the application default font is Plus Jakarta Sans', function () {
    expect(file_get_contents(resource_path('css/app.css')))
        ->toContain('Plus+Jakarta+Sans:wght@400;500;600;700')
        ->toContain("--font-sans: 'Plus Jakarta Sans'");

    expect(file_get_contents(resource_path('css/filament/admin/theme.css')))
        ->toContain('font-family: var(--font-family);');
});

test('the shared panel uses Plus Jakarta Sans', function () {
    expect(Filament::getDefaultPanel()->getFontFamily())->toBe('Plus Jakarta Sans');
});
