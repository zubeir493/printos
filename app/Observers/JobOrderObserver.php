<?php

namespace App\Observers;

use App\Filament\Resources\JobOrders\JobOrderResource;
use App\Models\JobOrder;
use App\Models\SalesOrderItem;
use App\Notifications\DesignerAssignedToTask;
use App\Notifications\JobOrderCancelledNotification;
use App\Notifications\JobOrderCompletedNotification;
use App\Notifications\ProductionTaskCompletedNotification;
use App\Notifications\TaskSentToProductionNotification;
use App\Notifications\TypistAssignedToTask;
use App\Support\NotificationRecipients;
use App\Support\SequentialNumber;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class JobOrderObserver
{
    public function creating(JobOrder $jobOrder): void
    {
        if (blank($jobOrder->job_order_number)) {
            $jobOrder->job_order_number = SequentialNumber::next(
                lockName: 'job_orders', modelClass: JobOrder::class,
                column: 'job_order_number', prefix: 'JO-', padding: 6, likePattern: 'JO-%',
            );
        }
    }

    public function saving(JobOrder $jobOrder): void
    {
        if ($jobOrder->sales_order_item_id && $jobOrder->isDirty('sales_order_item_id') && ! SalesOrderItem::whereKey($jobOrder->sales_order_item_id)->where('sales_order_id', $jobOrder->sales_order_id)->exists()) {
            throw ValidationException::withMessages(['sales_order_item_id' => 'The order line must belong to the linked order.']);
        }
        if ($jobOrder->exists && ((string) $jobOrder->getRawOriginal('status') !== 'draft' || $jobOrder->proforma_task_id || $jobOrder->sales_order_item_id)
        && $jobOrder->isDirty(['quantity', 'name', 'production_mode', 'job_type', 'partner_id'])) {
            throw ValidationException::withMessages(['quantity' => 'Started jobs and linked order specifications are locked.']);
        }
        if ($jobOrder->isInternal()) {
            $jobOrder->partner_id = null;
        }
        if ($jobOrder->isDirty('status')) {
            $status = (string) $jobOrder->status;
            if ($status === 'cancelled' && $jobOrder->exists && $jobOrder->requiresCostedStockReceipt()
                && ($jobOrder->recorded_output_quantity > 0 || $jobOrder->issuedBalanceByWarehouse()->flatten(1)->contains(fn ($line): bool => (float) $line->net_quantity !== 0.0))) {
                throw ValidationException::withMessages(['status' => 'Return outstanding materials before cancelling. A run with logged good output must be reconciled before cancellation.']);
            }
            if ($status === 'production') {
                $issues = $jobOrder->productionReleaseIssues();
                if ((string) $jobOrder->getRawOriginal('status') !== 'completed' && $issues !== []) {
                    throw ValidationException::withMessages(['status' => $issues]);
                }
                $jobOrder->production_started_at ??= now();
                if ((string) $jobOrder->getRawOriginal('status') === 'completed') {
                    $jobOrder->completed_at = null;
                }
                if ($jobOrder->isReadyForProduction()) {
                    $jobOrder->design_completed_at ??= now();
                }
            }
            if ($status === 'completed' && $jobOrder->exists) {
                if (! $jobOrder->canComplete()) {
                    throw ValidationException::withMessages(['status' => 'Production requirements are not complete.']);
                }
                $jobOrder->completed_at ??= now();
            }
        }
    }

    public function created(JobOrder $jobOrder): void
    {
        $jobOrder->components()->create(['name' => 'Main', 'net_sheets' => max(0, (int) $jobOrder->quantity)]);
        $this->notifyAssignments($jobOrder, true);
        if ($jobOrder->designer_id || $jobOrder->typist_id) {
            $jobOrder->updateStatus();
        }
    }

    public function updated(JobOrder $jobOrder): void
    {
        JobOrderResource::forgetNavigationBadgeCache($jobOrder);
        $this->notifyAssignments($jobOrder);
        if ($jobOrder->wasChanged('status')) {
            $status = (string) $jobOrder->status;

            $notification = match ($status) {
                'production' => new TaskSentToProductionNotification($jobOrder),
                'completed' => new JobOrderCompletedNotification($jobOrder),
                'cancelled' => new JobOrderCancelledNotification($jobOrder),
                default => null,
            };
            if ($notification) {
                $roles = match ($status) {
                    'production' => [UserRole::Production],
                    'cancelled' => [UserRole::Admin, UserRole::Operations, UserRole::Sales, UserRole::Finance, UserRole::Production, UserRole::Warehouse],
                    default => [UserRole::Operations, UserRole::Sales, UserRole::Finance],
                };
                DB::afterCommit(fn () => Notification::send(NotificationRecipients::roles(...$roles), $notification));
            }
        }
        if ($jobOrder->wasChanged('production_completed_at') && $jobOrder->production_completed_at) {
            DB::afterCommit(fn () => Notification::send(NotificationRecipients::roles(UserRole::Operations, UserRole::Sales), new ProductionTaskCompletedNotification($jobOrder)));
        }
        if ($jobOrder->wasChanged(['designer_id', 'typist_id']) && ! $jobOrder->wasChanged('status')) {
            $jobOrder->updateStatus();
        }
    }

    public function saved(JobOrder $jobOrder): void
    {
        JobOrderResource::forgetNavigationBadgeCache($jobOrder);
    }

    public function deleting(JobOrder $jobOrder): void
    {
        if ((string) $jobOrder->status !== 'draft' || $jobOrder->proforma_task_id || $jobOrder->sales_order_item_id || $jobOrder->materialMovements()->exists()) {
            throw ValidationException::withMessages(['job_order' => 'Only manual drafts without stock history can be deleted. Cancel jobs created from quotations.']);
        }
    }

    public function deleted(JobOrder $jobOrder): void
    {
        JobOrderResource::forgetNavigationBadgeCache($jobOrder);
    }

    public function restored(JobOrder $jobOrder): void
    {
        JobOrderResource::forgetNavigationBadgeCache($jobOrder);
    }

    private function notifyAssignments(JobOrder $jobOrder, bool $created = false): void
    {
        if ($jobOrder->designer_id && ($created || $jobOrder->wasChanged('designer_id'))) {
            DB::afterCommit(fn () => $jobOrder->designer?->notify(new DesignerAssignedToTask($jobOrder)));
        }
        if ($jobOrder->typist_id && ($created || $jobOrder->wasChanged('typist_id'))) {
            DB::afterCommit(fn () => $jobOrder->typist?->notify(new TypistAssignedToTask($jobOrder)));
        }
    }
}
