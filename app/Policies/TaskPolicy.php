<?php

namespace App\Policies;

use App\Models\Task;
use App\Models\User;

class TaskPolicy extends OperationsPolicy
{
    protected string $model = Task::class;

    public function reorder(User $user): bool
    {
        return $this->viewAny($user) && $this->allowed($user, 'View')
            && $this->allowed($user, 'Update') && $this->allowed($user, 'Reorder');
    }
}
