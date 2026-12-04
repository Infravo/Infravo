<?php

namespace App\Policies\Concerns;

use App\Models\User;
use Filament\Facades\Filament;

/** For areas a role grants with its permissions in the role editor, e.g. "ViewAny:Department". */
trait ChecksPanelPermission
{
    protected function permits(User $user, string $action, string $subject): bool
    {
        return $user->canAccessPanel(Filament::getPanel('infravo')) && $user->can($action.':'.$subject);
    }
}
