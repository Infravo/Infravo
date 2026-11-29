<?php

namespace App\Policies;

use App\Models\User;
use Spiggle\DynamicFields\Policies\CustomFieldPolicy;

class DynamicFieldsAdministrationPolicy extends CustomFieldPolicy
{
    public function before(User $user, string $ability): bool
    {
        return $user->hasRole('super_admin');
    }
}
