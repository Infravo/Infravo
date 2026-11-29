<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Models\ApplicationSetting;
use App\Models\Role;
use App\Models\User;
use App\Models\UserAvatar;
use App\Services\Entra\ProfilePhotos;
use DutchCodingCompany\FilamentSocialite\Events\Login as SocialiteSignIn;
use DutchCodingCompany\FilamentSocialite\Models\SocialiteUser as LinkedAccount;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Two\User as OAuthUser;
use RuntimeException;
use Tests\TestCase;

class EntraProfilePhotosTest extends TestCase
{
    use RefreshDatabase;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('avatars');
        Cache::flush();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function enableEntra(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        app(ApplicationSettings::class)->save($admin, [
            'entra_enabled' => true, 'entra_tenant_id' => '11111111-1111-4111-8111-111111111111', 'entra_client_id' => '22222222-2222-4222-8222-222222222222',
            'entra_client_secret' => 'synthetic-secret',
        ], ApplicationSetting::query()->find(1)?->revision ?? 0);

        return $admin;
    }

    private function fakeGraph(array $photos): void
    {
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'app-token']),
            'graph.microsoft.com/v1.0/users/*' => function ($request) use ($photos) {
                $upn = rawurldecode(explode('/', parse_url($request->url(), PHP_URL_PATH))[3]);

                return $photos[$upn] ?? Http::response('', 404);
            },
            'graph.microsoft.com/v1.0/me/*' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png']),
        ]);
    }

    public function test_nothing_is_fetched_while_entra_is_disabled(): void
    {
        Http::fake();

        $this->expectException(RuntimeException::class);
        try {
            app(ProfilePhotos::class)->syncAll();
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_sign_in_stores_the_own_photo_and_the_avatar_url_points_to_the_protected_route(): void
    {
        $admin = $this->enableEntra();
        $user = User::factory()->create();
        $this->fakeGraph([]);
        $this->assertStringStartsWith('data:image/svg+xml', Filament::getUserAvatarUrl($user));

        $oauth = (new OAuthUser)->map(['id' => 'abc', 'name' => $user->name, 'email' => $user->email]);
        $oauth->token = 'delegated-token';
        Event::dispatch(new SocialiteSignIn(new LinkedAccount(['provider' => 'microsoft', 'provider_id' => 'abc', 'user_id' => $user->id])->setRelation('user', $user), $oauth));

        Http::assertSent(fn ($request): bool => str_contains($request->url(), '/me/photos/96x96/$value') && $request->hasHeader('Authorization', 'Bearer delegated-token'));
        $url = Filament::getUserAvatarUrl($user->fresh());
        $this->assertStringContainsString('/avatars/'.$user->id, $url);
        $this->get($url)->assertRedirect();
        $this->actingAs($admin)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_the_sync_updates_users_with_photos_and_clears_removed_ones(): void
    {
        $this->enableEntra();
        $with = User::factory()->create(['email' => 'mit.bild@firma.test']);
        $without = User::factory()->create(['email' => 'ohne.bild@firma.test']);
        Storage::disk('avatars')->put($without->id.'.jpg', 'alt');
        UserAvatar::query()->forceCreate(['user_id' => $without->id, 'path' => $without->id.'.jpg', 'synced_at' => now()->subDays(30)]);
        $this->fakeGraph(['mit.bild@firma.test' => Http::response(base64_decode(self::PNG), 200)]);

        $result = app(ProfilePhotos::class)->syncAll();

        $this->assertSame(3, $result['checked']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(1, $result['removed']);
        $this->assertNotNull(UserAvatar::find($with->id)->path);
        $this->assertNull(UserAvatar::find($without->id)->path);
        Storage::disk('avatars')->assertMissing($without->id.'.jpg');
        $this->assertSame(0, app(ProfilePhotos::class)->syncAll()['checked']);
    }

    public function test_missing_graph_permission_aborts_with_an_explanation(): void
    {
        $this->enableEntra();
        Http::fake(['login.microsoftonline.com/*' => Http::response(['access_token' => 't']), 'graph.microsoft.com/*' => Http::response(['error' => 'Forbidden'], 403)]);

        try {
            app(ProfilePhotos::class)->syncAll();
            $this->fail('The sync should have aborted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('ProfilePhoto.Read.All', $exception->getMessage());
        }
        $this->assertSame(0, UserAvatar::count());
    }

    public function test_temporary_graph_errors_are_not_remembered_as_missing_photos(): void
    {
        $this->enableEntra();
        $user = User::factory()->create();
        Http::fake(['graph.microsoft.com/*' => Http::response('', 503)]);

        $this->assertFalse(app(ProfilePhotos::class)->syncFromSignIn($user, 'token'));

        $this->assertNull(UserAvatar::find($user->id));
    }

    public function test_invalid_image_data_is_rejected(): void
    {
        $this->enableEntra();
        $user = User::factory()->create();
        Http::fake(['graph.microsoft.com/*' => Http::response('<svg onload=alert(1)></svg>', 200)]);

        $this->assertFalse(app(ProfilePhotos::class)->syncFromSignIn($user, 'token'));

        $this->assertNull(UserAvatar::find($user->id)->path);
        Storage::disk('avatars')->assertMissing($user->id.'.jpg');
    }
}
