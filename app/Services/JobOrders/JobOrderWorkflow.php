<?php

namespace App\Services\JobOrders;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Models\JobOrder;
use App\Services\Accounting\CreateSalesJournalEntry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class JobOrderWorkflow
{
    public function transition(JobOrder $jobOrder, string $status): void
    {
        DB::transaction(function () use ($jobOrder, $status): void {
            $locked = JobOrder::query()->lockForUpdate()->findOrFail($jobOrder->id);
            if ((string) $locked->status === $status) {
                return;
            }
            if (auth()->check()) {
                $action = match ($status) {
                    'design' => 'activate',
                    'production' => 'send_to_production',
                    'completed' => 'complete',
                    'cancelled' => 'cancel_job_order',
                    default => null,
                };
                abort_unless($action, 403);
                Gate::authorize('runWorkflowAction', [$locked, $action]);
            }
            if ($status === 'production' && ($issues = $locked->productionReleaseIssues()) !== []) {
                throw ValidationException::withMessages(['status' => $issues]);
            }
            if ($status === 'completed' && ! $locked->canComplete()) {
                throw ValidationException::withMessages(['status' => 'Finish production and any required stock receipt before completion.']);
            }
            $locked->status->transitionTo($status);
        });
        $jobOrder->refresh();
    }

    public function syncFinancialSettlement(JobOrder $jobOrder): void
    {
        DB::transaction(function () use ($jobOrder): void {
            $locked = JobOrder::query()->lockForUpdate()->findOrFail($jobOrder->id);
            if (! $locked->isInternal() && $locked->production_status === 'completed' && $locked->isFullyPaid()) {
                app(CreateSalesJournalEntry::class)->handle($locked);
            }
        });
    }

    public function sync(JobOrder $jobOrder): bool
    {
        $completed = DB::transaction(function () use ($jobOrder): bool {
            $locked = JobOrder::query()->lockForUpdate()->find($jobOrder->id);
            if (! $locked || (string) $locked->status === 'cancelled' || ((string) $locked->status === 'completed' && $locked->stock_received_at)) {
                return false;
            }
            $status = (string) $locked->status;
            if (! $locked->productionIsComplete() && $locked->production_completed_at) {
                $locked->updateQuietly(['production_completed_at' => null]);
                JobOrderResource::forgetNavigationBadgeCache($locked);
            }
            if ($status === 'completed') {
                if (! $locked->canComplete()) {
                    $locked->status->transitionTo('production');
                }

                return false;
            }
            if ($status === 'draft' && ($locked->designer_id || $locked->typist_id)) {
                $locked->status->transitionTo('design');
                $status = 'design';
            }
            if ($status === 'design' && ! $locked->uses_production_ticket && $locked->isReadyForProduction()) {
                $locked->status->transitionTo('production');
                $status = 'production';
            }
            if ($status === 'production' && $locked->productionIsComplete()) {
                if (! $locked->production_completed_at) {
                    $locked->update(['production_completed_at' => now()]);
                }
                if ($locked->canComplete()) {
                    $locked->status->transitionTo('completed');

                    return true;
                }
            }

            return false;
        });
        $jobOrder->refresh();
        if (! $jobOrder->isInternal() && $jobOrder->production_status === 'completed') {
            $this->syncFinancialSettlement($jobOrder);
        }

        return $completed;
    }
}
