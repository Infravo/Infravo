<?php

namespace App\Auth;

use App\Models\SsoIdentity;
use App\Models\User;
use Laravel\Socialite\Contracts\User as SocialiteUser;

class ResolveSsoUser
{
    public static function isConfigured(string $provider): bool
    {
        return config("services.{$provider}.enabled") === true
            && filled(config("services.{$provider}.client_id"))
            && filled(config("services.{$provider}.client_secret"))
            && filled(config("services.{$provider}.redirect"))
            && filled(static::issuer($provider));
    }

    public static function issuer(string $provider): ?string
    {
        if ($provider === 'microsoft') {
            $tenant = config('services.microsoft.tenant');

            if (! is_string($tenant) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $tenant)) {
                return null;
            }

            return 'https://login.microsoftonline.com/'.strtolower($tenant).'/v2.0';
        }

        return config("services.{$provider}.issuer");
    }

    public function resolve(string $provider, SocialiteUser $oauthUser): ?User
    {
        if (! static::isConfigured($provider) || blank($oauthUser->getId())) {
            return null;
        }

        return SsoIdentity::findForProvider($provider, $oauthUser)?->user;
    }
}
