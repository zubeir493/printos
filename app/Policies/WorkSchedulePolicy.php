<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WorkSchedule;
use App\Support\Permissions;
use App\UserRole;

class WorkSchedulePolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('work-schedules', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::HR], true), $user);
    }

    public function view(User $user, WorkSchedule $record): bool
    {
        return Permissions::allows('work-schedules', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance, UserRole::HR], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('work-schedules', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function update(User $user, WorkSchedule $record): bool
    {
        return Permissions::allows('work-schedules', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user) && ! $record->assignments()->exists();
    }

    public function delete(User $user, WorkSchedule $record): bool
    {
        return Permissions::allows('work-schedules', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user) && ! $record->assignments()->exists();
    }

    public function replicate(User $user, WorkSchedule $record): bool
    {
        return Permissions::allows('work-schedules', 'replicate', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }
}
