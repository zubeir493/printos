<?php

namespace App\Policies;

use App\Models\JobOrder;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class JobOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('job-orders', 'viewAny', user: $user);
    }

    public function view(User $user, JobOrder $jobOrder): bool
    {
        return Permissions::allows('job-orders', 'view', user: $user)
            && $this->canSeeJob($user, $jobOrder);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('job-orders', 'create', user: $user);
    }

    public function update(User $user, JobOrder $jobOrder): bool
    {
        return $this->canSeeJob($user, $jobOrder) && Permissions::allows('job-orders', 'update', user: $user) && ($jobOrder->uses_production_ticket
            ? in_array((string) $jobOrder->status, ['draft', 'design'], true)
            : (string) $jobOrder->status === 'draft' && blank($jobOrder->proforma_task_id));
    }

    public function editCostWorksheet(User $user, JobOrder $jobOrder, string $ability = 'editCostWorksheet'): bool
    {
        return $this->canSeeJob($user, $jobOrder) && $jobOrder->uses_production_ticket && ! $jobOrder->stock_received_at
            && Permissions::allows('job-orders', $ability, user: $user);
    }

    public function reviewProductionCost(User $user, JobOrder $jobOrder, string $ability = 'reviewProductionCost'): bool
    {
        return $this->canSeeJob($user, $jobOrder) && $jobOrder->uses_production_ticket && Permissions::allows('job-orders', $ability, user: $user);
    }

    public function logProduction(User $user, JobOrder $jobOrder, string $ability = 'log_production'): bool
    {
        return Permissions::allows('job-orders', $ability, user: $user) && $this->canSeeJob($user, $jobOrder);
    }

    public function recordPayment(User $user, JobOrder $jobOrder, string $ability = 'recordPayment'): bool
    {
        return $this->canSeeJob($user, $jobOrder) && Permissions::allows('job-orders', $ability, user: $user)
            && $jobOrder->production_mode === 'make_to_order'
            && ! in_array((string) $jobOrder->status, ['draft', 'cancelled'], true);
    }

    public function manageMaterials(User $user, JobOrder $jobOrder, string $ability = 'manageMaterials'): bool
    {
        return $this->canSeeJob($user, $jobOrder) && Permissions::allows('job-orders', $ability, user: $user)
            && in_array((string) $jobOrder->status, ['design', 'production'], true);
    }

    public function returnMaterials(User $user, JobOrder $jobOrder, string $ability = 'returnMaterials'): bool
    {
        return $this->canSeeJob($user, $jobOrder) && ! $jobOrder->stock_received_at && Permissions::allows('job-orders', $ability, user: $user);
    }

    public function delete(User $user, JobOrder $jobOrder): bool
    {
        return $this->canSeeJob($user, $jobOrder) && Permissions::allows('job-orders', 'delete', user: $user) && $this->isDeletable($jobOrder);
    }

    public function deleteAny(User $user): bool
    {
        return Permissions::allows('job-orders', 'deleteAny', user: $user);
    }

    public function restore(User $user, JobOrder $jobOrder): bool
    {
        return $this->canSeeJob($user, $jobOrder) && Permissions::allows('job-orders', 'restore', user: $user);
    }

    public function forceDelete(User $user, JobOrder $jobOrder): bool
    {
        return Permissions::allows('job-orders', 'forceDelete', user: $user)
            && $this->canSeeJob($user, $jobOrder) && $this->isDeletable($jobOrder);
    }

    public function runWorkflowAction(User $user, JobOrder $jobOrder, string $action): bool
    {
        return $this->canSeeJob($user, $jobOrder)
            && ($action !== 'assign_typist' || $jobOrder->job_type === 'books')
            && ($action !== 'cancel_job_order' || ! $jobOrder->production_completed_at)
            && Permissions::allows('job-orders', $action, user: $user)
            && ! in_array((string) $jobOrder->status, ['completed', 'cancelled'], true);
    }

    private function canSeeJob(User $user, JobOrder $jobOrder): bool
    {
        return (! $user->hasOperationalRole(UserRole::Design) || $jobOrder->designer_id === $user->id)
            && (! $user->hasOperationalRole(UserRole::Typist) || $jobOrder->typist_id === $user->id);
    }

    private function isDeletable(JobOrder $jobOrder): bool
    {
        return (string) $jobOrder->status === 'draft' && blank($jobOrder->proforma_task_id) && ! $jobOrder->payments()->exists()
            && ! $jobOrder->invoices()->exists() && ! $jobOrder->materialMovements()->exists();
    }
}
