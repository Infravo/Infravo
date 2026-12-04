<?php

namespace App\Auth;

use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\AbstractUser;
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

    /**
     * Roles that "Create users at their first sign-in" may grant; super admin never comes from a sign-in.
     *
     * @return Collection<int, string>
     */
    public static function assignableRoles(): Collection
    {
        return Role::query()->where('guard_name', 'web')->where('name', '!=', 'super_admin')->orderBy('name')->pluck('name');
    }

    /**
     * The user linked to the account. With automatic creation enabled, an unlinked account of the tenant is linked to the
     * user with its e-mail address (never a super admin) or becomes a new user with the configured role.
     */
    public function resolve(string $provider, SocialiteUser $oauthUser): ?User
    {
        if (! static::isConfigured($provider) || blank($oauthUser->getId())) {
            return null;
        }

        $linked = SsoIdentity::findForProvider($provider, $oauthUser)?->user;
        if ($linked !== null || $provider !== 'microsoft' || config('services.microsoft.create_users') !== true) {
            return $linked;
        }

        try {
            return $this->provision($provider, $oauthUser);
        } catch (UniqueConstraintViolationException) {
            // A second tab signed in with the same account at the same moment and created the link first.
            return SsoIdentity::findForProvider($provider, $oauthUser)?->user;
        }
    }

    private function provision(string $provider, SocialiteUser $oauthUser): ?User
    {
        $raw = $oauthUser instanceof AbstractUser ? $oauthUser->getRaw() : [];
        $emails = collect([$raw['mail'] ?? null, $oauthUser->getEmail()])
            ->filter(fn (mixed $email): bool => is_string($email) && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false)
            ->map(fn (string $email): string => mb_strtolower(trim($email)))->unique()->values();
        $context = ['provider' => $provider, 'subject' => $oauthUser->getId(), 'email' => $emails->first()];
        if ($emails->isEmpty()) {
            Log::warning('SSO sign-in refused: the account has no usable e-mail address for a new user.', $context);

            return null;
        }

        return DB::transaction(function () use ($provider, $oauthUser, $emails, $context): ?User {
            $matches = User::query()->whereRaw('LOWER(email) IN ('.implode(',', array_fill(0, $emails->count(), '?')).')', $emails->all())->lockForUpdate()->get();
            if ($matches->count() > 1) {
                Log::warning('SSO sign-in refused: the account\'s e-mail addresses belong to several users.', $context);

                return null;
            }

            $user = $matches->first();
            if ($user !== null) {
                if ($user->hasRole('super_admin')) {
                    Log::warning('SSO sign-in refused: super admins are not linked by e-mail address. Link the account with infravo:link-sso.', $context + ['user_id' => $user->id]);

                    return null;
                }
                if ($user->ssoIdentities()->where('provider', $provider)->where('issuer', static::issuer($provider))->exists()) {
                    Log::warning('SSO sign-in refused: the user with this e-mail address is already linked to another account.', $context + ['user_id' => $user->id]);

                    return null;
                }
                $this->link($provider, $oauthUser, $user);
                activity('access')->performedOn($user)->event('sso_linked')->withProperties(['provider' => $provider, 'email' => $user->email])
                    ->log('SSO account linked by e-mail address at first sign-in');

                return $user;
            }

            $role = config('services.microsoft.new_user_role');
            $role = is_string($role) && static::assignableRoles()->contains($role) ? $role : null;
            $name = trim((string) $oauthUser->getName());
            $user = User::create([
                'name' => Str::limit($name !== '' ? $name : Str::before($emails->first(), '@'), 255, ''),
                'email' => $emails->first(),
                'password' => Str::password(64),
            ]);
            if ($role !== null) {
                $user->assignRole($role);
            }
            $this->link($provider, $oauthUser, $user);
            activity('access')->performedOn($user)->event('sso_user_created')->withProperties(['provider' => $provider, 'role' => $role])
                ->log('User created at first SSO sign-in');

            return $user;
        }, 3);
    }

    private function link(string $provider, SocialiteUser $oauthUser, User $user): void
    {
        SsoIdentity::create(['user_id' => $user->id, 'provider' => $provider, 'issuer' => static::issuer($provider), 'provider_id' => $oauthUser->getId()]);
    }
}
