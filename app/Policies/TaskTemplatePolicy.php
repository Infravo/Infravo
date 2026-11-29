<?php

namespace App\Policies;

use App\Models\TaskTemplate;
use App\Models\User;
use App\UserAdministration;

class TaskTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return UserAdministration::canManage($user);
    }

    public function view(User $user, TaskTemplate $template): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, TaskTemplate $template): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, TaskTemplate $template): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
