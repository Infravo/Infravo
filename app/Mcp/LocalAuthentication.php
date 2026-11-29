<?php

namespace App\Mcp;

use App\Api\ApiAccess;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Signs in the local stdio server (php artisan mcp:start infravo) with the token from INFRAVO_API_TOKEN.
 * The same checks as for REST and HTTP MCP apply: valid token, API enabled, panel access of the user.
 */
final class LocalAuthentication
{
    public static function attempt(): void
    {
        if (Auth::check() || ! app()->runningInConsole()) {
            return;
        }
        $plain = (string) config('infravo.mcp_token');
        $token = $plain === '' ? null : PersonalAccessToken::findToken($plain);
        if ($token === null || ($token->expires_at !== null && $token->expires_at->isPast()) || ! ApiAccess::enabled()) {
            return;
        }
        $user = $token->tokenable;
        if (! $user instanceof User || ! ApiAccess::userMayUse($user)) {
            return;
        }
        $user = $user->withAccessToken($token);
        $token->forceFill(['last_used_at' => now()])->save();
        Auth::setUser($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        request()->setUserResolver(fn (): User => $user);
        request()->attributes->set('infravo.via', 'mcp');
    }
}
