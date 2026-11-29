<?php

namespace App\Policies;

use App\Models\MailTemplate;
use App\Models\User;
use App\UserAdministration;

class MailTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return UserAdministration::canManage($user);
    }

    public function view(User $user, MailTemplate $template): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, MailTemplate $template): bool
    {
        return $this->viewAny($user);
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
