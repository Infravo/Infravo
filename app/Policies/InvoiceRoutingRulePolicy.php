<?php

namespace App\Policies;

use App\Models\InvoiceRoutingRule;
use App\Models\User;
use App\Policies\Concerns\ChecksPanelPermission;

class InvoiceRoutingRulePolicy
{
    use ChecksPanelPermission;

    public function viewAny(User $user): bool
    {
        return $this->permits($user, 'ViewAny', 'InvoiceRoutingRule');
    }

    public function view(User $user, InvoiceRoutingRule $rule): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'View', 'InvoiceRoutingRule');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, InvoiceRoutingRule $rule): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Update', 'InvoiceRoutingRule');
    }

    public function delete(User $user, InvoiceRoutingRule $rule): bool
    {
        return $this->viewAny($user) && $this->permits($user, 'Delete', 'InvoiceRoutingRule');
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
