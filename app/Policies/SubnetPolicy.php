<?php

namespace App\Policies;

use App\Models\Subnet;
use App\Models\User;

class SubnetPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Subnet');
    }

    public function view(User $user, Subnet $subnet): bool
    {
        return $user->can('View:Subnet');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Subnet');
    }

    public function update(User $user, Subnet $subnet): bool
    {
        return $user->can('Update:Subnet');
    }

    public function delete(User $user, Subnet $subnet): bool
    {
        return $user->can('Delete:Subnet');
    }

    public function import(User $user): bool
    {
        return $user->can('Import:Subnet')
            && $user->can('Create:Subnet')
            && $user->can('Update:Subnet');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
