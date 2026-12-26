<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

it('retires legacy customer invoicing endpoints', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())->map(fn ($route) => $route->uri())->filter(fn ($uri) => preg_match('~(^|/)(sales-invoices|invoices)(/|$)~', $uri));
    expect($routes->all())->toBeEmpty();
});
