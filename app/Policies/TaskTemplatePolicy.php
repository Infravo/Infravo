<?php

namespace App\Policies;

use App\Models\TaskTemplate;
use App\Models\User;
use App\Policies\Concerns\ChecksPanelPermission;

class TaskTemplatePolicy
{
    use ChecksPanelPermission;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'ViewAny', 'TaskTemplate');
    }

    public function view(User $user, TaskTemplate $template): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'View', 'TaskTemplate');
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Create', 'TaskTemplate');
    }

    public function update(User $user, TaskTemplate $template): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Update', 'TaskTemplate');
    }

    public function delete(User $user, TaskTemplate $template): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Delete', 'TaskTemplate');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
