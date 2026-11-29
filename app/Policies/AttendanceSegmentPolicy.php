<?php

namespace App\Policies;

use App\Models\AttendanceSegment;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class AttendanceSegmentPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('attendance-segments', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function view(User $user, AttendanceSegment $record): bool
    {
        return Permissions::allows('attendance-segments', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('attendance-segments', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function update(User $user, AttendanceSegment $record): bool
    {
        return Permissions::allows('attendance-segments', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::HR], true), $user);
    }

    public function delete(User $user, AttendanceSegment $record): bool
    {
        return false;
    }
}
