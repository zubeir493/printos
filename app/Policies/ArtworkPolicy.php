<?php

namespace App\Policies;

use App\Models\Artwork;
use App\Models\JobOrder;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class ArtworkPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('artworks', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Design, UserRole::Production, UserRole::Warehouse], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('artworks', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Design], true), $user);
    }

    public function update(User $user, Artwork $artwork): bool
    {
        return Permissions::allows('artworks', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Design], true), $user) && $this->canChangeJobFile($user, $artwork->jobOrder);
    }

    public function uploadToJob(User $user, ?JobOrder $jobOrder): bool
    {
        return Permissions::allows('artworks', 'uploadToJob', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Design], true), $user) && $this->canChangeJobFile($user, $jobOrder);
    }

    public function approve(User $user, Artwork $artwork): bool
    {
        return $artwork->jobOrder && (string) $artwork->jobOrder->status !== 'cancelled'
            && Permissions::allows('artworks', 'approve', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations], true), $user);
    }

    public function delete(User $user, Artwork $artwork): bool
    {
        return Permissions::allows('artworks', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Design], true), $user) && $this->canChangeJobFile($user, $artwork->jobOrder);
    }

    public function deleteAny(User $user): bool
    {
        return Permissions::allows('artworks', 'deleteAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Operations, UserRole::Design], true), $user);
    }

    private function canChangeJobFile(User $user, ?JobOrder $jobOrder): bool
    {
        return $jobOrder && (string) $jobOrder->status !== 'cancelled'
            && (! $user->hasOperationalRole(UserRole::Design) || $jobOrder->designer_id === $user->id);
    }
}
