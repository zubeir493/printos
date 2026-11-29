<?php

namespace App\Policies;

use App\Models\Holiday;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class HolidayPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('holidays', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function view(User $user, Holiday $record): bool
    {
        return Permissions::allows('holidays', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('holidays', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function update(User $user, Holiday $record): bool
    {
        return Permissions::allows('holidays', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function delete(User $user, Holiday $record): bool
    {
        return false;
    }
}
