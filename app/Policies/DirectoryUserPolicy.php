<?php

namespace App\Policies;

use App\Models\DirectoryUser;
use App\Models\User;
use Filament\Facades\Filament;

/** The Active Directory snapshot is read-only; only the synchronization changes it. */
class DirectoryUserPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAccessPanel(Filament::getPanel('infravo')) && $user->can('ViewAny:DirectoryUser');
    }

    public function view(User $user, DirectoryUser $directoryUser): bool
    {
        return $this->viewAny($user) && $user->can('View:DirectoryUser');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, DirectoryUser $directoryUser): bool
    {
        return false;
    }

    public function delete(User $user, DirectoryUser $directoryUser): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
