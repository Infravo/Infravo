<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Filament\Support\SolidColors;
use App\Models\ApplicationSetting;
use App\Models\DeviceHandover;
use App\Models\Role;
use App\Models\User;
use App\Services\Pdf\BrandLogo;
use App\Services\Pdf\HandoverProtocol;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class HandoverBrandingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Storage::fake('branding');
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    private function html(): string
    {
        return app(HandoverProtocol::class)->html(DeviceHandover::factory()->create());
    }

    public function test_protocol_uses_the_default_logo_and_accent_when_nothing_is_configured(): void
    {
        $html = $this->html();

        $this->assertStringContainsString('data:image/svg+xml;base64,', $html);
        $this->assertStringContainsString('border-top: 3px solid #2563eb', $html);
        $this->assertStringStartsWith('%PDF-', app(HandoverProtocol::class)->render(DeviceHandover::factory()->create()));
    }

    public function test_protocol_embeds_the_light_logo_and_falls_back_to_the_dark_one(): void
    {
        $user = $this->administrator();
        Storage::disk('branding')->put('light.png', UploadedFile::fake()->image('l.png', 200, 50)->getContent());
        Storage::disk('branding')->put('dark.jpg', UploadedFile::fake()->image('d.jpg', 100, 100)->getContent());
        $record = new ApplicationSetting;
        $record->saveForAdministration($user, ['id' => 1, 'values' => ['logo_light' => 'light.png', 'logo_dark' => 'dark.jpg'], 'secrets' => [], 'revision' => 1, 'updated_by_id' => $user->id]);

        app()->forgetInstance(ApplicationSettings::class);
        $logo = app(BrandLogo::class)->dataUri();
        $this->assertStringStartsWith('data:image/png;base64,', $logo['uri']);
        $this->assertEqualsWithDelta(4.0, $logo['ratio'], 0.01);

        $record->saveForAdministration($user, ['id' => 1, 'values' => ['logo_light' => null, 'logo_dark' => 'dark.jpg'], 'secrets' => [], 'revision' => 2, 'updated_by_id' => $user->id]);
        app()->forgetInstance(ApplicationSettings::class);
        $this->assertStringStartsWith('data:image/jpeg;base64,', app(BrandLogo::class)->dataUri()['uri']);
    }

    public function test_webp_logos_are_converted_so_the_pdf_can_embed_them(): void
    {
        $user = $this->administrator();
        ob_start();
        imagewebp(imagecreatetruecolor(80, 40));
        Storage::disk('branding')->put('logo.webp', (string) ob_get_clean());
        (new ApplicationSetting)->saveForAdministration($user, ['id' => 1, 'values' => ['logo_light' => 'logo.webp'], 'secrets' => [], 'revision' => 1, 'updated_by_id' => $user->id]);

        app()->forgetInstance(ApplicationSettings::class);
        $this->assertStringStartsWith('data:image/png;base64,', app(BrandLogo::class)->dataUri()['uri']);
    }

    public function test_accent_color_is_set_in_the_branding_settings_and_only_colors_the_protocol_line(): void
    {
        $this->administrator();

        Livewire::withQueryParams(['section' => 'branding'])->test(Settings::class)->fillForm(['accent_color' => '#C2410C'])->call('save');

        $settings = app(ApplicationSettings::class);
        $this->assertSame('#c2410c', $settings->values()['accent_color']);
        $this->assertStringContainsString('border-top: 3px solid #c2410c', $this->html());
        foreach (['infravo', 'support'] as $panel) {
            $this->assertSame(SolidColors::all()['primary'], Filament::getPanel($panel)->getColors()['primary'], 'The interface keeps its primary color: '.$panel);
        }
    }

    public function test_invalid_accent_colors_are_rejected_and_the_color_can_be_reset(): void
    {
        $this->administrator();
        Livewire::withQueryParams(['section' => 'branding'])->test(Settings::class)->fillForm(['accent_color' => 'red; background: url(x)'])->call('save');
        $this->assertNull(app(ApplicationSettings::class)->values()['accent_color']);

        Livewire::withQueryParams(['section' => 'branding'])->test(Settings::class)->fillForm(['accent_color' => '#112233'])->call('save');
        $this->assertSame('#112233', app(ApplicationSettings::class)->values()['accent_color']);

        Livewire::withQueryParams(['section' => 'branding'])->test(Settings::class)->fillForm(['remove_accent_color' => true])->call('save');
        $this->assertNull(app(ApplicationSettings::class)->values()['accent_color']);
        $this->assertSame(ApplicationSettings::DEFAULT_ACCENT, app(ApplicationSettings::class)->accentHex());
    }
}
