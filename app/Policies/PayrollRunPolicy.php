<?php

namespace App\Policies;

use App\Models\PayrollRun;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class PayrollRunPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('payroll-runs', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function view(User $user, PayrollRun $record): bool
    {
        return Permissions::allows('payroll-runs', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('payroll-runs', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function update(User $user, PayrollRun $record): bool
    {
        return Permissions::allows('payroll-runs', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function delete(User $user, PayrollRun $record): bool
    {
        return Permissions::allows('payroll-runs', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user) && $record->status === 'draft';
    }

    public function approve(User $user, PayrollRun $record): bool
    {
        return Permissions::allows('payroll-runs', 'approve', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user) && $record->status === 'draft' && ($user->role === UserRole::Admin || $record->created_by !== $user->id);
    }
}
