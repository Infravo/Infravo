<?php

namespace App\Services\Entra;

use App\ApplicationSettings;
use App\Models\User;
use App\Models\UserAvatar;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Fetches profile pictures from Microsoft Entra ID once the Entra connection is active. On SSO sign-in the permission
 * `User.Read` is enough for the user's own picture; syncing all users uses the app registration with the application permission
 * `ProfilePhoto.Read.All` (or `User.Read.All`). Without it, the initials avatars remain.
 */
class ProfilePhotos
{
    private const string GRAPH = 'https://graph.microsoft.com/v1.0';

    private const int MAX_BYTES = 262144;

    /** Pictures are checked again at most this often. */
    public const int REFRESH_DAYS = 7;

    public static function enabled(): bool
    {
        $entra = app(ApplicationSettings::class)->entra();

        return $entra['enabled'] && Str::isUuid((string) $entra['tenant']) && Str::isUuid((string) $entra['client_id']) && filled($entra['client_secret']);
    }

    /** Picture of the signed-in user with their own access token. */
    public function syncFromSignIn(User $user, string $accessToken): bool
    {
        if (! self::enabled()) {
            return false;
        }
        $response = $this->http($accessToken)->get(self::GRAPH.'/me/photos/96x96/$value');

        return $this->store($user, $response->status(), $response->body());
    }

    /**
     * @return array{checked:int, updated:int, removed:int}
     *
     * @throws RuntimeException if Entra denies access or is unreachable
     */
    public function syncAll(int $limit = 200): array
    {
        if (! self::enabled()) {
            throw new RuntimeException(__('The Entra connection is not active or not fully configured.'));
        }
        $result = ['checked' => 0, 'updated' => 0, 'removed' => 0];
        $token = $this->applicationToken();
        $users = User::query()->with('avatar')->where(fn ($query) => $query->whereDoesntHave('avatar')
            ->orWhereHas('avatar', fn ($avatar) => $avatar->where('synced_at', '<', now()->subDays(self::REFRESH_DAYS))))
            ->orderBy('id')->limit($limit)->get();

        foreach ($users as $user) {
            $response = $this->http($token)->get(self::GRAPH.'/users/'.rawurlencode($user->email).'/photos/96x96/$value');
            if (in_array($response->status(), [401, 403], true)) {
                throw new RuntimeException(__('Entra denies access to profile pictures. The app registration lacks the application permission "ProfilePhoto.Read.All" (or "User.Read.All") with admin consent.'));
            }
            if ($response->status() === 429 || $response->serverError()) {
                throw new RuntimeException(__('Microsoft Graph is temporarily unavailable or throttling requests (HTTP :status).', ['status' => $response->status()]));
            }
            $hadPicture = $user->avatar?->path !== null;
            $result['checked']++;
            if ($this->store($user, $response->status(), $response->body())) {
                $result['updated']++;
            } elseif ($hadPicture) {
                $result['removed']++;
            }
        }
        Cache::forever('entra:photos', [...$result, 'at' => now()->toIso8601String(), 'error' => null]);

        return $result;
    }

    private function store(User $user, int $status, string $body): bool
    {
        $disk = Storage::disk('avatars');
        $path = $user->getKey().'.jpg';
        $valid = $status === 200 && strlen($body) <= self::MAX_BYTES && ($info = @getimagesizefromstring($body)) !== false && in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true);
        if ($status === 429 || $status >= 500) {
            return false;
        }
        $valid ? $disk->put($path, $body) : $disk->delete($path);
        $avatar = UserAvatar::query()->find($user->getKey()) ?? new UserAvatar;
        $avatar->forceFill(['user_id' => $user->getKey(), 'path' => $valid ? $path : null, 'synced_at' => now()])->save();
        $user->unsetRelation('avatar');

        return $valid;
    }

    private function http(string $token): PendingRequest
    {
        return Http::withToken($token)->connectTimeout(3)->timeout(8)->withoutRedirecting()->accept('image/jpeg');
    }

    private function applicationToken(): string
    {
        $entra = app(ApplicationSettings::class)->entra();

        return Cache::remember('entra:photos-token:'.sha1($entra['tenant'].$entra['client_id']), 3000, function () use ($entra): string {
            $response = Http::asForm()->connectTimeout(3)->timeout(8)->post('https://login.microsoftonline.com/'.strtolower((string) $entra['tenant']).'/oauth2/v2.0/token', [
                'grant_type' => 'client_credentials', 'client_id' => $entra['client_id'], 'client_secret' => $entra['client_secret'],
                'scope' => 'https://graph.microsoft.com/.default',
            ]);
            if (! $response->successful() || blank($response->json('access_token'))) {
                throw new RuntimeException(__('Signing in the app registration with Entra failed. Check the tenant, client ID and secret.'));
            }

            return (string) $response->json('access_token');
        });
    }
}
