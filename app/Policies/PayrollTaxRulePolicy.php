<?php

namespace App\Policies;

use App\Models\PayrollTaxRule;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class PayrollTaxRulePolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('payroll-tax-rules', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function view(User $user, PayrollTaxRule $record): bool
    {
        return Permissions::allows('payroll-tax-rules', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('payroll-tax-rules', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function update(User $user, PayrollTaxRule $record): bool
    {
        return Permissions::allows('payroll-tax-rules', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function delete(User $user, PayrollTaxRule $record): bool
    {
        return false;
    }
}
