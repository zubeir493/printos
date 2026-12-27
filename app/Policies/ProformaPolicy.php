<?php

namespace App\Policies;

use App\Models\Proforma;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class ProformaPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowed($user, 'viewAny');
    }

    public function view(User $user, Proforma $proforma): bool
    {
        return $this->allowed($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowed($user, 'create');
    }

    public function update(User $user, Proforma $proforma): bool
    {
        return $this->allowed($user, 'update') && $proforma->status === 'draft' && ! $proforma->isEstimateBundle();
    }

    public function delete(User $user, Proforma $proforma): bool
    {
        return $this->allowed($user, 'delete') && $proforma->status === 'draft' && ! $proforma->isEstimateBundle();
    }

    public function restore(User $user, Proforma $proforma): bool
    {
        return $this->allowed($user, 'restore');
    }

    public function forceDelete(User $user, Proforma $proforma): bool
    {
        return $this->allowed($user, 'forceDelete') && $proforma->status === 'draft' && ! $proforma->isEstimateBundle();
    }

    private function allowed(User $user, string $ability): bool
    {
        return in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Sales, UserRole::Operations], true)
            && Permissions::allows('proformas', $ability, true, $user);
    }
}
