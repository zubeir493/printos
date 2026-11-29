<?php

namespace App\Policies;

use App\Models\OvertimeRule;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class OvertimeRulePolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('overtime-rules', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function view(User $user, OvertimeRule $record): bool
    {
        return Permissions::allows('overtime-rules', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('overtime-rules', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function update(User $user, OvertimeRule $record): bool
    {
        return Permissions::allows('overtime-rules', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function delete(User $user, OvertimeRule $record): bool
    {
        return false;
    }
}
