<?php

namespace App\Policies;

use App\Models\IpAddress;
use App\Models\User;

class IpAddressPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:IpAddress');
    }

    public function view(User $user, IpAddress $ipAddress): bool
    {
        return $user->can('View:IpAddress');
    }

    public function create(User $user): bool
    {
        return $user->can('Create:IpAddress');
    }

    public function update(User $user, IpAddress $ipAddress): bool
    {
        return $user->can('Update:IpAddress');
    }

    public function delete(User $user, IpAddress $ipAddress): bool
    {
        return $user->can('Delete:IpAddress');
    }

    public function import(User $user): bool
    {
        return $user->can('Import:IpAddress')
            && $user->can('Create:IpAddress')
            && $user->can('Update:IpAddress');
    }

    /** Deleting several addresses at once; each one is still checked individually. */
    public function deleteAny(User $user): bool
    {
        return $user->can('Delete:IpAddress');
    }
}
