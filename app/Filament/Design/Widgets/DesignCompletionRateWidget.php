<?php

namespace App\Filament\Design\Widgets;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Support\Permissions;
use LaravelDaily\FilaWidgets\Data\CompletionRateWidgetData;
use LaravelDaily\FilaWidgets\Widgets\CompletionRateWidget;

class DesignCompletionRateWidget extends CompletionRateWidget
{
    protected static ?int $sort = 4;

    protected ?string $widgetLabel = 'Design Completion Rate';

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true) && JobOrderResource::canViewAny();
    }

    protected function getWidgetCacheContext(): array
    {
        return ['user' => auth()->id()];
    }

    protected function getData(): CompletionRateWidgetData
    {
        $counts = JobOrderResource::getEloquentQuery()
            ->whereNotIn('status', ['draft', 'cancelled'])
            ->toBase()->select([])->selectRaw('COUNT(*) as total_jobs, COUNT(design_completed_at) as finished_jobs')->first();
        $total = (int) $counts->total_jobs;
        $completed = (int) $counts->finished_jobs;

        if ($total === 0) {
            return new CompletionRateWidgetData(0, isEmpty: true);
        }

        return new CompletionRateWidgetData(
            value: round(($completed / $total) * 100, 1),
            description: "{$completed} of {$total} design tasks completed",
        );
    }

    protected function getThresholds(): array
    {
        return [
            ['threshold' => 50, 'color' => 'danger', 'label' => 'Behind'],
            ['threshold' => 80, 'color' => 'warning', 'label' => 'Moving'],
            ['threshold' => 100, 'color' => 'success', 'label' => 'Healthy'],
        ];
    }
}
