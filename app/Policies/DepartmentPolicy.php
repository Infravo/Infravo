<?php

namespace App\Policies;

use App\DocumentAccess;
use App\Models\Department;
use App\Models\User;
use App\UserAdministration;

class DepartmentPolicy
{
    public function viewAny(User $user): bool
    {
        return UserAdministration::canManage($user);
    }

    public function view(User $user, Department $department): bool
    {
        return $this->viewAny($user) || DocumentAccess::canReview($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Department $department): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, Department $department): bool
    {
        return $this->viewAny($user) && ! $department->isInUse();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
