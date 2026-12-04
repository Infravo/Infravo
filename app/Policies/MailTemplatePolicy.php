<?php

namespace App\Policies;

use App\Models\MailTemplate;
use App\Models\User;
use App\Policies\Concerns\ChecksPanelPermission;

class MailTemplatePolicy
{
    use ChecksPanelPermission;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'ViewAny', 'MailTemplate');
    }

    public function view(User $user, MailTemplate $template): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'View', 'MailTemplate');
    }

    public function update(User $user, MailTemplate $template): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Update', 'MailTemplate');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function delete(User $user, MailTemplate $template): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
