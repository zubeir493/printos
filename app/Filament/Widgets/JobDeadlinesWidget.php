<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Models\JobOrder;
use App\Support\Permissions;
use Filament\Widgets\Widget;

class JobDeadlinesWidget extends Widget
{
    protected string $view = 'filament.widgets.job-deadlines-widget';

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && JobOrderResource::canViewAny() && Permissions::allows('job-orders', 'view');
    }

    protected function getViewData(): array
    {
        $jobs = JobOrderResource::getEloquentQuery()
            ->withoutEagerLoads()
            ->select(['id', 'name', 'job_order_number', 'status', 'designer_id', 'typist_id', 'production_due_date', 'submission_date'])
            ->inProgress()
            ->whereNull('production_completed_at')
            ->late(today()->addWeek())
            ->orderByRaw('COALESCE(production_due_date, submission_date)')
            ->orderBy('id');

        return [
            'total' => (clone $jobs)->count(),
            'jobs' => $jobs->limit(5)->get()->filter(fn (JobOrder $job): bool => JobOrderResource::canView($job)),
            'url' => JobOrderResource::getUrl(),
        ];
    }
}
