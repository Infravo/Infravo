<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Role;
use App\Models\User;
use App\Policies\Concerns\ChecksPanelPermission;
use App\UserAdministration;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Roles can be read with the role permissions, but only super admins create and change them, like users:
 * whoever may edit roles could otherwise grant their own role any permission. Super admins pass the gate before this policy.
 */
class RolePolicy
{
    use ChecksPanelPermission;

    private function manages(AuthUser $user): bool
    {
        return $user instanceof User && UserAdministration::canManage($user);
    }

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser instanceof User && $this->permits($authUser, 'ViewAny', 'Role');
    }

    public function view(AuthUser $authUser, Role $role): bool
    {
        return $this->viewAny($authUser) && $this->permits($authUser, 'View', 'Role');
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->manages($authUser);
    }

    public function update(AuthUser $authUser, Role $role): bool
    {
        return $this->manages($authUser);
    }

    public function delete(AuthUser $authUser, Role $role): bool
    {
        return $this->manages($authUser);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
