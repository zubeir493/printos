<?php

namespace App\Policies;

use App\Models\JobOrder;
use App\Models\TextFile;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class TextFilePolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('text-files', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Typist, UserRole::Production, UserRole::Warehouse], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('text-files', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Typist], true), $user);
    }

    public function update(User $user, TextFile $textFile): bool
    {
        return Permissions::allows('text-files', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Typist], true), $user) && $this->canChangeJobFile($user, $textFile->jobOrder);
    }

    public function uploadToJob(User $user, ?JobOrder $jobOrder): bool
    {
        return Permissions::allows('text-files', 'uploadToJob', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Typist], true), $user) && $this->canChangeJobFile($user, $jobOrder);
    }

    public function approve(User $user, TextFile $textFile): bool
    {
        return $textFile->jobOrder && (string) $textFile->jobOrder->status !== 'cancelled'
            && Permissions::allows('text-files', 'approve', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations], true), $user);
    }

    public function delete(User $user, TextFile $textFile): bool
    {
        return Permissions::allows('text-files', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Typist], true), $user) && $this->canChangeJobFile($user, $textFile->jobOrder);
    }

    public function deleteAny(User $user): bool
    {
        return Permissions::allows('text-files', 'deleteAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Typist], true), $user);
    }

    private function canChangeJobFile(User $user, ?JobOrder $jobOrder): bool
    {
        return $jobOrder && (string) $jobOrder->status !== 'cancelled'
            && (! $user->hasOperationalRole(UserRole::Typist) || $jobOrder->typist_id === $user->id);
    }
}
