<?php

namespace App\Policies;

use App\Models\EmployeeLoan;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class EmployeeLoanPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('employee-loans', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function view(User $user, EmployeeLoan $record): bool
    {
        return Permissions::allows('employee-loans', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('employee-loans', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function update(User $user, EmployeeLoan $record): bool
    {
        return Permissions::allows('employee-loans', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function delete(User $user, EmployeeLoan $record): bool
    {
        return false;
    }
}
