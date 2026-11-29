<?php

namespace App\Policies;

use App\Models\PayrollOvertimeEntry;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class PayrollOvertimeEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('payroll-overtime-entries', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::HR], true), $user);
    }

    public function view(User $user, PayrollOvertimeEntry $record): bool
    {
        return Permissions::allows('payroll-overtime-entries', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::HR], true), $user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, PayrollOvertimeEntry $record): bool
    {
        return Permissions::allows('payroll-overtime-entries', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::HR], true), $user) && (! $record->payroll_run_id || $record->payrollRun()->where('status', 'draft')->exists());
    }

    public function delete(User $user, PayrollOvertimeEntry $record): bool
    {
        return false;
    }
}
