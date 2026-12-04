<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class WebAppManifestTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    public function test_both_panels_link_an_installable_manifest_with_the_default_icons(): void
    {
        $this->get('/app/login')->assertOk()->assertSee('<link rel="manifest" href="'.url('/app/manifest.webmanifest').'"', false)
            ->assertSee('<meta name="theme-color" content="#10192b"', false)->assertSee(asset('icons/infravo-apple-touch.png'), false);

        $response = $this->get('/app/manifest.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json');
        $response->assertJson(['name' => 'Infravo', 'short_name' => 'Infravo', 'start_url' => '/app/', 'scope' => '/', 'display' => 'standalone',
            'theme_color' => '#10192b', 'background_color' => '#ffffff']);
        $this->assertSame([['192x192', 'any'], ['512x512', 'any'], ['192x192', 'maskable'], ['512x512', 'maskable']],
            array_map(fn (array $icon): array => [$icon['sizes'], $icon['purpose']], $response->json('icons')));
        foreach ($response->json('icons') as $icon) {
            $this->assertFileExists(public_path(parse_url($icon['src'], PHP_URL_PATH)));
        }
        $this->get('/support/manifest.webmanifest')->assertOk()->assertJson(['name' => 'Infravo Support', 'start_url' => '/support/', 'id' => '/support/']);
        $this->get('/other/manifest.webmanifest')->assertNotFound();
    }

    public function test_the_support_portal_links_its_own_manifest(): void
    {
        $this->get('/support/login')->assertOk()->assertSee('<link rel="manifest" href="'.url('/support/manifest.webmanifest').'"', false);
    }

    public function test_name_colours_and_icon_come_from_the_settings(): void
    {
        Storage::fake('branding');
        $admin = $this->administrator();

        app(ApplicationSettings::class)->save($admin, [
            'webapp_name' => 'IT-Service', 'webapp_short_name' => 'IT', 'webapp_description' => 'Geräte und Tickets',
            'webapp_theme_color' => '#ABCDEF', 'webapp_background_color' => '#000000',
            'webapp_icon' => UploadedFile::fake()->image('icon.png', 600, 600),
        ], 0);

        $manifest = $this->get('/support/manifest.webmanifest')->assertOk()->json();
        $this->assertSame(['IT-Service Support', 'IT', 'Geräte und Tickets', '#abcdef', '#000000'],
            [$manifest['name'], $manifest['short_name'], $manifest['description'], $manifest['theme_color'], $manifest['background_color']]);
        $this->assertSame([['192x192', 'any'], ['512x512', 'any']], array_map(fn (array $icon): array => [$icon['sizes'], $icon['purpose']], $manifest['icons']));
        foreach ($manifest['icons'] as $icon) {
            $png = $this->get(parse_url($icon['src'], PHP_URL_PATH))->assertOk();
            $this->assertSame(explode('x', $icon['sizes'])[0], (string) getimagesize($png->baseResponse->getFile()->getPathname())[0]);
        }
        auth()->logout();
        $this->get('/app/login')->assertSee('<meta name="apple-mobile-web-app-title" content="IT"', false)
            ->assertSee(app(ApplicationSettings::class)->webAppIconUrl(180), false);

        $this->actingAs($admin);
        app(ApplicationSettings::class)->save($admin, ['remove_webapp_icon' => true], 1);
        $this->assertCount(4, $this->get('/app/manifest.webmanifest')->json('icons'));
    }

    public function test_icons_must_be_square_and_large_enough(): void
    {
        Storage::fake('branding');
        $admin = $this->administrator();

        foreach ([[600, 400], [256, 256]] as [$width, $height]) {
            try {
                app(ApplicationSettings::class)->save($admin, ['webapp_icon' => UploadedFile::fake()->image('icon.png', $width, $height)], 0);
                $this->fail('An unsuitable icon was accepted.');
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('webapp_icon', $exception->errors());
            }
        }
        $this->assertSame([], Storage::disk('branding')->allFiles());
        $this->assertDatabaseCount('application_settings', 0);
    }

    public function test_the_web_app_section_saves_from_the_settings_page(): void
    {
        $this->administrator();
        $this->get(Settings::getUrl(['section' => 'webapp']))->assertOk()->assertSee('Install as an app');

        Livewire::withQueryParams(['section' => 'webapp'])->test(Settings::class)
            ->fillForm(['webapp_short_name' => 'Viel zu langer Name'])->call('save')->assertHasErrors('data.webapp_short_name')
            ->fillForm(['webapp_short_name' => 'Infravo IT', 'webapp_theme_color' => '#112233'])->call('save')->assertHasNoErrors();

        $this->get('/app/manifest.webmanifest')->assertJson(['short_name' => 'Infravo IT', 'theme_color' => '#112233']);
    }
}
