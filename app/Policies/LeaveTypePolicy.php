<?php

namespace App\Policies;

use App\Models\LeaveType;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class LeaveTypePolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('leave-types', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function view(User $user, LeaveType $record): bool
    {
        return Permissions::allows('leave-types', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('leave-types', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function update(User $user, LeaveType $record): bool
    {
        return Permissions::allows('leave-types', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function delete(User $user, LeaveType $record): bool
    {
        return false;
    }
}
