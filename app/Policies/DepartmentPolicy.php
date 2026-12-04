<?php

namespace App\Policies;

use App\DocumentAccess;
use App\Models\Department;
use App\Models\User;
use App\Policies\Concerns\ChecksPanelPermission;

class DepartmentPolicy
{
    use ChecksPanelPermission;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'ViewAny', 'Department');
    }

    public function view(User $user, Department $department): bool
    {
        return ($this->viewAny($user) && $this->permits($user, 'View', 'Department')) || DocumentAccess::canReview($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Create', 'Department');
    }

    public function update(User $user, Department $department): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Update', 'Department');
    }

    public function delete(User $user, Department $department): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Delete', 'Department') && ! $department->isInUse();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
