<?php

namespace App\Models;

use App\Auth\ResolveSsoUser;
use Database\Factories\SsoIdentityFactory;
use DutchCodingCompany\FilamentSocialite\Models\SocialiteUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Socialite\Contracts\User as SocialiteUserContract;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class SsoIdentity extends SocialiteUser
{
    /** @use HasFactory<SsoIdentityFactory> */
    use HasFactory, LogsActivity;

    protected $table = 'socialite_users';

    protected $fillable = ['user_id', 'provider', 'issuer', 'provider_id'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function findForProvider(string $provider, SocialiteUserContract $oauthUser): ?self
    {
        return static::query()
            ->where('provider', $provider)
            ->where('issuer', ResolveSsoUser::issuer($provider))
            ->where('provider_id', $oauthUser->getId())
            ->first();
    }

    public static function createForProvider(string $provider, SocialiteUserContract $oauthUser, Authenticatable $user): self
    {
        abort(403, __('SSO identities must be linked explicitly by an administrator.'));
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('access')
            ->logOnly(['user_id', 'provider', 'issuer', 'provider_id'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges();
    }
}
