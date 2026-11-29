<?php

namespace App\Policies;

use App\Models\InvoiceRoutingRule;
use App\Models\User;
use App\UserAdministration;

class InvoiceRoutingRulePolicy
{
    public function viewAny(User $user): bool
    {
        return UserAdministration::canManage($user);
    }

    public function view(User $user, InvoiceRoutingRule $rule): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InvoiceRoutingRule $rule): bool
    {
        return $this->viewAny($user);
    }

    public function delete(User $user, InvoiceRoutingRule $rule): bool
    {
        return $this->viewAny($user);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
