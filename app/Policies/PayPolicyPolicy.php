<?php

namespace App\Policies;

use App\Models\PayPolicy;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class PayPolicyPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('pay-policies', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::HR], true), $user);
    }

    public function view(User $user, PayPolicy $record): bool
    {
        return Permissions::allows('pay-policies', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::HR], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('pay-policies', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function update(User $user, PayPolicy $record): bool
    {
        return Permissions::allows('pay-policies', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user) && ! $record->assignments()->exists();
    }

    public function delete(User $user, PayPolicy $record): bool
    {
        return Permissions::allows('pay-policies', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user) && ! $record->assignments()->exists();
    }

    public function replicate(User $user, PayPolicy $record): bool
    {
        return Permissions::allows('pay-policies', 'replicate', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }
}
