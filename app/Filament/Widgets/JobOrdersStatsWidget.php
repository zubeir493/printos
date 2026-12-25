<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Support\JobQueue;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\DB;

class JobOrdersStatsWidget extends BaseWidget
{
    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $jobs = JobOrderResource::getEloquentQuery(activeProductionOnly: false);
        $activeJobs = JobQueue::ACTIVE->apply(clone $jobs)->count();
        $lateJobs = JobQueue::OVERDUE->apply(clone $jobs)->count();
        $completedToday = $jobs->manufacturingCompleted()
            ->whereDate(DB::raw('COALESCE(production_completed_at, completed_at)'), today())
            ->count();

        return [
            Stat::make('Active Jobs', $activeJobs)
                ->description('Open workflow')
                ->descriptionIcon('heroicon-m-cog')
                ->color($activeJobs > 20 ? 'warning' : 'primary'),
            Stat::make('Late Job Orders', $lateJobs)
                ->description('Past production deadline')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color($lateJobs > 0 ? 'danger' : 'success'),
            Stat::make('Completed Today', $completedToday)
                ->description('Finished manufacturing')
                ->descriptionIcon('heroicon-m-check-circle')
                ->color('success'),
        ];
    }
}
