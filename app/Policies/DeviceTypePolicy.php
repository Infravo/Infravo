<?php

namespace App\Policies;

use App\Models\DeviceType;
use App\Models\User;
use App\Policies\Concerns\ChecksPanelPermission;

class DeviceTypePolicy
{
    use ChecksPanelPermission;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'ViewAny', 'DeviceType');
    }

    public function view(User $user, DeviceType $deviceType): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'View', 'DeviceType');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Create', 'DeviceType');
    }

    public function update(User $user, DeviceType $deviceType): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Update', 'DeviceType');
    }

    public function delete(User $user, DeviceType $deviceType): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Delete', 'DeviceType') && ! $deviceType->isInUse();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
