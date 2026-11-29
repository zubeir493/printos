<?php

namespace App\Policies;

use App\Models\Shift;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class ShiftPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('shifts', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function view(User $user, Shift $record): bool
    {
        return Permissions::allows('shifts', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('shifts', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function update(User $user, Shift $record): bool
    {
        return Permissions::allows('shifts', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function delete(User $user, Shift $record): bool
    {
        return Permissions::allows('shifts', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }
}
