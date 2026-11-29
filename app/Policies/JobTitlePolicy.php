<?php

namespace App\Policies;

use App\Models\JobTitle;
use App\Models\User;
use App\UserAdministration;

class JobTitlePolicy
{
    public function viewAny(User $actor): bool
    {
        return UserAdministration::canManage($actor);
    }

    public function view(User $actor, JobTitle $record): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $this->viewAny($actor);
    }

    public function update(User $actor, JobTitle $record): bool
    {
        return $this->viewAny($actor);
    }

    public function delete(User $actor, JobTitle $record): bool
    {
        return false;
    }

    public function deleteAny(User $actor): bool
    {
        return false;
    }
}
