<?php

namespace App\Policies;

use App\Models\DeviceType;
use App\Models\User;
use App\UserAdministration;

class DeviceTypePolicy
{
    public function viewAny(User $user): bool
    {
        return UserAdministration::canManage($user);
    }

    public function view(User $user, DeviceType $deviceType): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, DeviceType $deviceType): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, DeviceType $deviceType): bool
    {
        return $this->viewAny($user) && ! $deviceType->isInUse();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
