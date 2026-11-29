<?php

namespace App\Policies;

use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareProduct;
use App\Models\User;

class SoftwareAdvisoryMatchPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('viewAny', SoftwareProduct::class);
    }

    public function view(User $user, SoftwareAdvisoryMatch $match): bool
    {
        return $user->can('view', $match->product);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, SoftwareAdvisoryMatch $match): bool
    {
        return $user->can('update', $match->product);
    }

    public function delete(User $user, SoftwareAdvisoryMatch $match): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
