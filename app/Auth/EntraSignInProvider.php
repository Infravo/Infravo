<?php

namespace App\Auth;

use DutchCodingCompany\FilamentSocialite\Provider;

/** The Microsoft sign-in button of both login pages; its text comes from the Entra settings when the page is shown. */
class EntraSignInProvider extends Provider
{
    public static function button(): static
    {
        return static::make('microsoft')
            ->icon('infravo-microsoft')
            ->stateless(false)
            ->scopes(['openid', 'profile', 'email', 'User.Read'])
            ->visible(fn (): bool => ResolveSsoUser::isConfigured('microsoft'));
    }

    public function getLabel(): string
    {
        $label = config('services.microsoft.button_label');

        return is_string($label) && trim($label) !== '' ? trim($label) : __('Sign in with Microsoft');
    }
}
