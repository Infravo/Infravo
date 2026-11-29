<?php

namespace App\Policies;

use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use App\Models\User;

class SoftwareInstallationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('viewAny', SoftwareProduct::class);
    }

    public function view(User $user, SoftwareInstallation $installation): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->can('create', SoftwareProduct::class);
    }

    public function update(User $user, SoftwareInstallation $installation): bool
    {
        return $installation->isManual() && $user->can('update', $installation->product);
    }

    public function delete(User $user, SoftwareInstallation $installation): bool
    {
        return $this->update($user, $installation);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
