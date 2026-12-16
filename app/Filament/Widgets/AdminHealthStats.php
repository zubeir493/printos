<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Support\JobQueue;
use App\Support\Permissions;
use Filament\Widgets\StatsOverviewWidget;

class AdminHealthStats extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true) && JobOrderResource::canViewAny();
    }

    protected function getStats(): array
    {
        return [
            JobQueue::ACTIVE->stat(),
            JobQueue::DUE_TODAY->stat(),
            JobQueue::OVERDUE->stat(),
            JobQueue::ARTWORK_REVIEW->stat(),
        ];
    }
}
