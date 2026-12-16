<?php

namespace App\Filament\Design\Widgets;

use App\Filament\Resources\Artworks\ArtworkResource;
use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Support\Permissions;
use Illuminate\Database\Eloquent\Builder;
use LaravelDaily\FilaWidgets\Data\BreakdownItemData;
use LaravelDaily\FilaWidgets\Data\BreakdownWidgetData;
use LaravelDaily\FilaWidgets\Widgets\BreakdownWidget;

class ArtworkPipelineWidget extends BreakdownWidget
{
    protected static ?int $sort = 2;

    protected ?string $widgetLabel = 'Artwork Pipeline';

    protected string $widgetFormat = 'number';

    protected int $widgetPrecision = 0;

    protected bool $showDelta = false;

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && JobOrderResource::canViewAny() && ArtworkResource::canViewAny();
    }

    protected function getWidgetCacheContext(): array
    {
        return ['user' => auth()->id()];
    }

    protected function getData(): BreakdownWidgetData
    {
        $jobs = JobOrderResource::getEloquentQuery()->inProgress()->whereNull('production_completed_at');
        $pending = fn (Builder $files): Builder => $files->where('is_approved', false);

        return new BreakdownWidgetData([
            new BreakdownItemData('Waiting upload', (clone $jobs)->where('status', 'design')->whereDoesntHave('artworks')->count(), color: 'warning'),
            new BreakdownItemData('Awaiting approval', (clone $jobs)->whereHas('artworks', $pending)->count(), color: 'primary'),
            new BreakdownItemData('Approved', $jobs->has('artworks')->whereDoesntHave('artworks', $pending)->count(), color: 'success'),
        ]);
    }
}
