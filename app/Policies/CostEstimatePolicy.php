<?php

namespace App\Policies;

use App\Models\CostEstimate;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class CostEstimatePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowed($user, 'viewAny');
    }

    public function view(User $user, CostEstimate $record): bool
    {
        return $this->allowed($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowed($user, 'create');
    }

    public function update(User $user, CostEstimate $record): bool
    {
        return $this->allowed($user, 'update');
    }

    public function delete(User $user, CostEstimate $record): bool
    {
        return $this->allowed($user, 'delete') && $record->status === 'draft';
    }

    private function allowed(User $user, string $ability): bool
    {
        return in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Sales, UserRole::Operations], true)
        && Permissions::allows('cost-estimates', $ability, true, $user);
    }
}
