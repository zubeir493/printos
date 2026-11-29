<?php

namespace App\Policies;

use App\Models\LeaveRequest;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class LeaveRequestPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('leave-requests', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function view(User $user, LeaveRequest $record): bool
    {
        return Permissions::allows('leave-requests', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('leave-requests', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function update(User $user, LeaveRequest $record): bool
    {
        return Permissions::allows('leave-requests', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function delete(User $user, LeaveRequest $record): bool
    {
        return false;
    }
}
