<?php

namespace App\Services;

use App\Models\InventoryBalance;
use App\Models\JobOrder;
use App\Models\MaterialIssueApproval;
use App\Models\MaterialRequest;
use App\Models\User;
use App\Notifications\MaterialIssueApprovalRequestedNotification;
use App\Notifications\MaterialIssueDecisionNotification;
use App\Notifications\MaterialsIssuedNotification;
use App\Support\NotificationRecipients;
use App\Support\Permissions;
use App\Support\WarehouseAccess;
use App\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

class MaterialIssueService
{
    public function __construct(
        protected InventoryService $inventoryService,
    ) {}

    public function issue(MaterialRequest $materialRequest, int $warehouseId, float $quantity, ?User $actor = null): array
    {
        WarehouseAccess::authorize($warehouseId, $actor);

        return DB::transaction(function () use ($materialRequest, $warehouseId, $quantity, $actor) {
            $job = $this->lockActiveJob($materialRequest->job_order_id, $actor);
            $materialRequest = MaterialRequest::query()
                ->with(['inventoryItem', 'jobOrder'])
                ->lockForUpdate()
                ->findOrFail($materialRequest->id);

            $quantity = round($quantity, 2);

            if ($quantity <= 0) {
                return ['status' => 'skipped'];
            }

            if ($materialRequest->pendingIssueApprovals()->exists()) {
                throw new \Exception("{$materialRequest->inventoryItem->name} already has a pending over-issue approval.");
            }

            $remainingRequested = round($materialRequest->requested_quantity - $materialRequest->issued_quantity, 2);

            if ($quantity > $remainingRequested) {
                throw new \Exception("Cannot issue more than the remaining requested quantity for {$materialRequest->inventoryItem->name}.");
            }

            $stock = (float) (InventoryBalance::query()
                ->where('warehouse_id', $warehouseId)
                ->where('inventory_item_id', $materialRequest->inventory_item_id)
                ->lockForUpdate()->first()?->quantity_on_hand ?? 0);

            if ($stock < $quantity) {
                throw new \Exception("Insufficient stock for {$materialRequest->inventoryItem->name} in the selected warehouse.");
            }

            $materials = collect($job->paper ?? [])->where('inventory_item_id', $materialRequest->inventory_item_id);
            $required = $materials->isNotEmpty()
                ? (float) $materials->sum('required_quantity')
                : (float) $job->materialRequests()->where('inventory_item_id', $materialRequest->inventory_item_id)->max('required_quantity');
            if ($job->issuedQuantityFor($materialRequest->inventory_item_id) + $quantity > $required) {
                $approval = $materialRequest->issueApprovals()->create([
                    'warehouse_id' => $warehouseId,
                    'requested_by' => $actor?->id,
                    'quantity' => $quantity,
                    'status' => 'pending',
                    'reason' => 'Requested issue exceeds the required material quantity for this task.',
                ]);

                $this->notifyApprovers($approval);

                return [
                    'status' => 'pending_approval',
                    'approval' => $approval,
                ];
            }

            $this->inventoryService->consumeStock(
                $materialRequest->inventory_item_id,
                $warehouseId,
                $quantity,
                JobOrder::class,
                $materialRequest->job_order_id
            );

            $materialRequest->increment('issued_quantity', $quantity);
            $this->notifyMaterialsIssued($materialRequest->fresh(['inventoryItem', 'jobOrder']), $quantity);

            return ['status' => 'issued'];
        });
    }

    public function approve(MaterialIssueApproval $approval, ?User $actor = null, ?string $notes = null): void
    {
        $actor ??= auth()->user();
        DB::transaction(function () use ($approval, $actor, $notes) {
            $this->lockActiveJob($approval->materialRequest->job_order_id, $actor);
            if ($actor && ! Permissions::allows('material-issue-approvals', 'approve', in_array(Permissions::legacyRole($actor), [UserRole::Admin, UserRole::Operations], true), $actor)) {
                abort(403);
            }
            $approval = MaterialIssueApproval::query()
                ->with(['materialRequest.inventoryItem', 'materialRequest.jobOrder', 'requester'])
                ->lockForUpdate()
                ->findOrFail($approval->id);

            if ($approval->status !== 'pending') {
                throw new \Exception('This over-issue request has already been processed.');
            }

            $materialRequest = MaterialRequest::query()->lockForUpdate()->findOrFail($approval->material_request_id);

            $stock = (float) (InventoryBalance::query()
                ->where('warehouse_id', $approval->warehouse_id)
                ->where('inventory_item_id', $materialRequest->inventory_item_id)
                ->lockForUpdate()->first()?->quantity_on_hand ?? 0);

            if ($stock < $approval->quantity) {
                throw new \Exception("Insufficient stock for {$materialRequest->inventoryItem->name} in the selected warehouse.");
            }

            $remainingRequested = round($materialRequest->requested_quantity - $materialRequest->issued_quantity, 2);

            if ($approval->quantity > $remainingRequested) {
                throw new \Exception("The pending approval quantity for {$materialRequest->inventoryItem->name} is now greater than the remaining requested quantity.");
            }

            $this->inventoryService->consumeStock(
                $materialRequest->inventory_item_id,
                $approval->warehouse_id,
                (float) $approval->quantity,
                JobOrder::class,
                $materialRequest->job_order_id
            );

            $materialRequest->increment('issued_quantity', $approval->quantity);

            $approval->update([
                'status' => 'approved',
                'processed_by' => $actor?->id,
                'decision_notes' => $notes,
                'approved_at' => now(),
                'rejected_at' => null,
            ]);

            $this->notifyMaterialsIssued($materialRequest->fresh(['inventoryItem', 'jobOrder']), (float) $approval->quantity);
            // Notify the requester of the decision
            if ($approval->requested_by) {
                $approval->requester?->notify(new MaterialIssueDecisionNotification($approval));
            }
        });
    }

    public function reject(MaterialIssueApproval $approval, ?User $actor = null, ?string $notes = null): void
    {
        $actor ??= auth()->user();
        if ($actor && ! Permissions::allows('material-issue-approvals', 'reject', in_array(Permissions::legacyRole($actor), [UserRole::Admin, UserRole::Operations], true), $actor)) {
            abort(403);
        }
        DB::transaction(function () use ($approval, $actor, $notes) {
            $approval = MaterialIssueApproval::query()
                ->with(['materialRequest.inventoryItem', 'materialRequest.jobOrder', 'requester'])
                ->lockForUpdate()
                ->findOrFail($approval->id);

            if ($approval->status !== 'pending') {
                throw new \Exception('This over-issue request has already been processed.');
            }

            $approval->update([
                'status' => 'rejected',
                'processed_by' => $actor?->id,
                'decision_notes' => $notes,
                'approved_at' => null,
                'rejected_at' => now(),
            ]);

            // Notify the requester of the decision
            if ($approval->requested_by) {
                $approval->requester?->notify(new MaterialIssueDecisionNotification($approval));
            }
        });
    }

    private function lockActiveJob(int $jobOrderId, ?User $actor): JobOrder
    {
        $job = JobOrder::query()->lockForUpdate()->findOrFail($jobOrderId);
        if (! in_array((string) $job->status, ['design', 'production'], true) || $job->production_completed_at) {
            throw ValidationException::withMessages(['quantity' => 'Materials can only be issued to jobs awaiting production.']);
        }
        $actor ??= auth()->user();
        if ($actor) {
            Gate::forUser($actor)->authorize('manageMaterials', $job);
        }

        return $job;
    }

    protected function notifyApprovers(MaterialIssueApproval $approval): void
    {
        $approval->loadMissing(['materialRequest.inventoryItem', 'materialRequest.jobOrder', 'warehouse']);

        $users = NotificationRecipients::roles(UserRole::Admin, UserRole::Operations);

        if ($users->isEmpty()) {
            return;
        }

        Notification::send($users, new MaterialIssueApprovalRequestedNotification($approval));
    }

    protected function notifyMaterialsIssued(MaterialRequest $materialRequest, float $quantity): void
    {
        $users = NotificationRecipients::roles(UserRole::Production);

        if ($users->isNotEmpty()) {
            Notification::send($users, new MaterialsIssuedNotification($materialRequest, $quantity));
        }
    }
}
