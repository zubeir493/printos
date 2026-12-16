<?php

namespace App\Policies;

use App\Models\User;
use App\Support\Permissions;

class UserPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::isAdmin($user) || Permissions::allows('users', 'viewAny', false, $user);
    }

    public function view(User $user, User $model): bool
    {
        if (Permissions::isAdmin($user)) {
            return true;
        }

        return ! Permissions::isAdmin($model)
            && Permissions::allows('users', 'view', false, $user);
    }

    public function create(User $user): bool
    {
        return Permissions::isAdmin($user) || Permissions::allows('users', 'create', false, $user);
    }

    public function update(User $user, User $model): bool
    {
        if (Permissions::isAdmin($user)) {
            return true;
        }

        return ! Permissions::isAdmin($model)
            && Permissions::allows('users', 'update', false, $user);
    }

    public function delete(User $user, User $model): bool
    {
        if ($user->id === $model->id) {
            return false;
        }

        if (Permissions::isAdmin($user)) {
            return true;
        }

        return ! Permissions::isAdmin($model)
            && Permissions::allows('users', 'delete', false, $user);
    }

    public function deleteAny(User $user): bool
    {
        return Permissions::isAdmin($user) || Permissions::allows('users', 'deleteAny', false, $user);
    }

    public function restore(User $user, User $model): bool
    {
        return Permissions::isAdmin($user);
    }

    public function forceDelete(User $user, User $model): bool
    {
        return Permissions::isAdmin($user) && $user->id !== $model->id;
    }
}
