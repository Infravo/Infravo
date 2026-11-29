<?php

namespace App\Policies;

use App\Models\AuditLog;
use App\Models\User;
use Filament\Facades\Filament;

/** The audit log may only be read and exported. */
class AuditLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAccessPanel(Filament::getPanel('infravo')) && $user->can('ViewAny:AuditLog');
    }

    public function view(User $user, AuditLog $log): bool
    {
        return $this->viewAny($user) && $user->can('View:AuditLog');
    }

    public function export(User $user): bool
    {
        return $this->viewAny($user) && $user->can('Export:AuditLog');
    }

    public function verify(User $user): bool
    {
        return $this->viewAny($user) && $user->can('Verify:AuditLog');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AuditLog $log): bool
    {
        return false;
    }

    public function delete(User $user, AuditLog $log): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
