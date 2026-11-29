<?php

namespace App\Policies;

use App\Models\Proforma;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class ProformaPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('proformas', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations], true), $user);
    }

    public function view(User $user, Proforma $proforma): bool
    {
        return Permissions::allows('proformas', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('proformas', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations], true), $user);
    }

    public function update(User $user, Proforma $proforma): bool
    {
        return Permissions::allows('proformas', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations], true), $user) && $proforma->status === 'draft';
    }

    public function delete(User $user, Proforma $proforma): bool
    {
        return Permissions::allows('proformas', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations], true), $user) && $proforma->status === 'draft';
    }

    public function restore(User $user, Proforma $proforma): bool
    {
        return Permissions::allows('proformas', 'restore', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations], true), $user);
    }

    public function forceDelete(User $user, Proforma $proforma): bool
    {
        return Permissions::allows('proformas', 'forceDelete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::Operations], true), $user) && $proforma->status === 'draft';
    }
}
