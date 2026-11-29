<?php

namespace App\Policies;

use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\User;
use App\Support\Permissions;
use App\UserRole;

class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return Permissions::allows('payments', 'viewAny', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function view(User $user, Payment $payment): bool
    {
        return Permissions::allows('payments', 'view', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function create(User $user): bool
    {
        return Permissions::allows('payments', 'create', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user);
    }

    public function update(User $user, Payment $payment): bool
    {
        // Allow editing only if no journal entries exist
        return Permissions::allows('payments', 'update', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user) && ! JournalEntry::where('source_type', Payment::class)
            ->where('source_id', $payment->id)
            ->exists();
    }

    public function delete(User $user, Payment $payment): bool
    {
        // Same logic for deletion
        return Permissions::allows('payments', 'delete', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user) && ! JournalEntry::where('source_type', Payment::class)
            ->where('source_id', $payment->id)
            ->exists();
    }

    public function void(User $user, Payment $payment): bool
    {
        return Permissions::allows('payments', 'void', in_array(Permissions::legacyRole($user), [UserRole::Admin, UserRole::Finance], true), $user) && ! $payment->voided_at
            && JournalEntry::where('source_type', Payment::class)
                ->where('source_id', $payment->id)
                ->where('status', 'posted')
                ->exists();
    }
}
