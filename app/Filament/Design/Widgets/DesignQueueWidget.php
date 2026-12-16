<?php

namespace App\Filament\Design\Widgets;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Filament\Support\JobQueue;
use App\Models\JobOrder;
use App\Support\Permissions;
use App\UserRole;
use Filament\Widgets\Widget;

class DesignQueueWidget extends Widget
{
    protected string $view = 'filament.widgets.design-queue-widget';

    public static function canView(): bool
    {
        return in_array(static::class, Permissions::dashboardWidgets(), true)
            && JobOrderResource::canViewAny() && Permissions::allows('job-orders', 'view');
    }

    protected function getViewData(): array
    {
        $files = auth()->user()->hasOperationalRole(UserRole::Typist) ? 'textFiles' : 'artworks';
        $jobs = JobQueue::DESIGN->apply(JobOrderResource::getEloquentQuery())
            ->withoutEagerLoads()
            ->select(['id', 'name', 'job_order_number', 'designer_id', 'typist_id', 'proof_due_date'])
            ->withCount([$files.' as uploads_count', $files.' as pending_count' => fn ($query) => $query->where('is_approved', false)])
            ->orderByRaw('CASE WHEN proof_due_date IS NULL THEN 1 ELSE 0 END')
            ->orderBy('proof_due_date')
            ->orderBy('id')
            ->limit(5)->get()
            ->filter(fn (JobOrder $job): bool => JobOrderResource::canView($job));

        return ['jobs' => $jobs, 'url' => JobQueue::DESIGN->url()];
    }
}
