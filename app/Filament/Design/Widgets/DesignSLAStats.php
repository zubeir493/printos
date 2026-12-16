<?php

namespace App\Filament\Design\Widgets;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Support\JobQueue;
use App\Support\Permissions;
use App\UserRole;
use Filament\Widgets\StatsOverviewWidget;

class DesignSLAStats extends StatsOverviewWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true) && JobOrderResource::canViewAny();
    }

    protected function getStats(): array
    {
        $review = auth()->user()?->hasOperationalRole(UserRole::Typist) ? JobQueue::TEXT_REVIEW : JobQueue::ARTWORK_REVIEW;

        return [
            JobQueue::DESIGN->stat(),
            JobQueue::PROOFS_TODAY->stat(),
            JobQueue::PROOFS_LATE->stat(),
            $review->stat(),
        ];
    }
}
