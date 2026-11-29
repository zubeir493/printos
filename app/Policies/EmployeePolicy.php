<?php

namespace App\Policies;

use App\Models\Employee;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class EmployeePolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('employees', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR, UserRole::Finance], true), $user);
    }

    public function view(User $user, Employee $record): bool
    {
        return Permissions::allows('employees', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR, UserRole::Finance], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('employees', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function update(User $user, Employee $record): bool
    {
        return Permissions::allows('employees', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function delete(User $user, Employee $record): bool
    {
        return Permissions::allows('employees', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }
}
