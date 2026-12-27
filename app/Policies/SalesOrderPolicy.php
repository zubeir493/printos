<?php

namespace App\Policies;

use App\Models\SalesOrder;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class SalesOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allowed($user, 'viewAny');
    }

    public function view(User $user, SalesOrder $record): bool
    {
        return $this->allowed($user, 'view');
    }

    public function create(User $user): bool
    {
        return $this->allowed($user, 'create');
    }

    public function update(User $user, SalesOrder $record): bool
    {
        return $this->allowed($user, 'update') && ! in_array($record->status, ['completed', 'void', 'cancelled'], true);
    }

    public function delete(User $user, SalesOrder $record): bool
    {
        return $this->allowed($user, 'delete') && $record->status === 'draft';
    }

    private function allowed(User $user, string $ability): bool
    {
        return in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Sales, UserRole::Operations], true)
        && Permissions::allows('sales-orders', $ability, user: $user);
    }
}
