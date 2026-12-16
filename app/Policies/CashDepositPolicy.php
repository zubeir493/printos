<?php

namespace App\Policies;

use App\Models\CashDeposit;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class CashDepositPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('cash-deposits', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function view(User $user, CashDeposit $cashDeposit): bool
    {
        return Permissions::allows('cash-deposits', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('cash-deposits', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function update(User $user, CashDeposit $cashDeposit): bool
    {
        return Permissions::allows('cash-deposits', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user)
            && $cashDeposit->status === CashDeposit::STATUS_PENDING;
    }

    public function delete(User $user, CashDeposit $cashDeposit): bool
    {
        return Permissions::allows('cash-deposits', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user)
            && $cashDeposit->status === CashDeposit::STATUS_PENDING;
    }

    public function post(User $user, CashDeposit $cashDeposit): bool
    {
        return Permissions::allows('cash-deposits', 'post', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user)
            && $cashDeposit->status === CashDeposit::STATUS_PENDING;
    }

    public function reverse(User $user, CashDeposit $cashDeposit): bool
    {
        return Permissions::allows('cash-deposits', 'reverse', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user)
            && $cashDeposit->status === CashDeposit::STATUS_POSTED;
    }

    public function reconcile(User $user, CashDeposit $cashDeposit): bool
    {
        return Permissions::allows('cash-deposits', 'reconcile_cash', Permissions::legacyRole($user) === UserRole::Admin, $user)
            && CashDeposit::cashOnHandBalance() < 0;
    }

    public function restore(User $user, CashDeposit $cashDeposit): bool
    {
        return false;
    }

    public function forceDelete(User $user, CashDeposit $cashDeposit): bool
    {
        return false;
    }
}
