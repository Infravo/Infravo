<?php

namespace App\Api;

use App\ApplicationSettings;
use App\Models\User;
use Filament\Facades\Filament;

/** Central check whether the API/MCP server may be used: global switch and access to the Infravo panel. */
final class ApiAccess
{
    public const array ABILITIES = ['read' => 'Read', 'write' => 'Create and update', 'delete' => 'Delete'];

    public const int MAX_TOKENS_PER_USER = 10;

    public static function enabled(): bool
    {
        return (bool) app(ApplicationSettings::class)->values()['api_enabled'];
    }

    public static function userMayUse(?User $user): bool
    {
        return $user !== null && $user->canAccessPanel(Filament::getPanel('infravo'));
    }
}
