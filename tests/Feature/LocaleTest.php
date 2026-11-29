<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Eur;
use App\Filament\Pages\Auth\EditProfile;
use App\Locales;
use App\Models\ApplicationSetting;
use App\Models\Role;
use App\Models\User;
use BezhanSalleh\FilamentShield\Facades\FilamentShield;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web'));
    }

    private function setDefault(string $locale): void
    {
        app(ApplicationSettings::class)->save($this->admin(), ['default_locale' => $locale], (int) (ApplicationSetting::find(1)?->revision ?? 0));
        app()->forgetInstance(ApplicationSettings::class);
    }

    public function test_english_is_the_default_and_the_setting_and_the_users_choice_override_it(): void
    {
        $user = $this->admin();
        $this->assertSame('en', Locales::for($user));
        $this->actingAs($user)->get('/infravo')->assertOk()->assertSee('Management')->assertDontSee('Verwaltung');

        $this->setDefault('de');
        $this->assertSame('de', Locales::for($user->fresh()));
        $this->get('/infravo')->assertOk()->assertSee('Verwaltung');

        $user->forceFill(['locale' => 'en'])->save();
        $this->assertSame('en', $user->fresh()->preferredLocale());
        $this->actingAs($user->fresh())->get('/infravo')->assertOk()->assertSee('Management');
    }

    public function test_users_choose_their_language_in_the_profile(): void
    {
        $user = $this->admin();
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        Livewire::test(EditProfile::class)->fillForm(['locale' => 'de'])->call('save')->assertHasNoFormErrors()->assertRedirect(EditProfile::getUrl());
        $this->assertSame('de', $user->fresh()->locale);

        Livewire::test(EditProfile::class)->fillForm(['locale' => 'fr'])->call('save')->assertHasFormErrors(['locale']);
        Livewire::test(EditProfile::class)->fillForm(['locale' => null])->call('save')->assertHasNoFormErrors();
        $this->assertNull($user->fresh()->locale);
    }

    public function test_the_default_language_must_be_supported(): void
    {
        $this->expectException(ValidationException::class);

        $this->setDefault('fr');
    }

    public function test_notifications_use_the_recipients_language(): void
    {
        Notification::fake();
        $german = User::factory()->create(['locale' => 'de']);
        $english = User::factory()->create();

        $this->assertSame('de', $german->preferredLocale());
        $this->assertSame('en', $english->preferredLocale());
        Notification::send([$german, $english], new LocaleProbeNotification);

        Notification::assertSentTo($german, LocaleProbeNotification::class, fn (LocaleProbeNotification $notification, array $channels, object $notifiable, string $locale): bool => $locale === 'de');
        Notification::assertSentTo($english, LocaleProbeNotification::class, fn (LocaleProbeNotification $notification, array $channels, object $notifiable, string $locale): bool => $locale === 'en');
    }

    public function test_custom_permission_labels_in_the_role_editor_are_translated(): void
    {
        $this->assertContains('Support: view own tickets', Locales::using('en', fn (): array => FilamentShield::transformCustomPermissions(localized: true)));
        $this->assertContains('Support: eigene Tickets anzeigen', Locales::using('de', fn (): array => FilamentShield::transformCustomPermissions(localized: true)));
    }

    public function test_dates_and_amounts_follow_the_language(): void
    {
        $date = CarbonImmutable::parse('2026-11-27 14:30:00');

        Locales::use('en');
        $this->assertSame(['27 Nov 2026', '27 Nov 2026, 14:30', '€1,234.56', '−€5.00', '1.5', 'November 2026'], [Locales::date($date), Locales::dateTime($date), Eur::format(123456), Eur::format(-500), Eur::quantity(150), Locales::month($date)]);

        Locales::use('de');
        $this->assertSame(['27.11.2026', '27.11.2026 14:30', '1.234,56 €', '−5,00 €', '1,5', 'November 2026'], [Locales::date($date), Locales::dateTime($date), Eur::format(123456), Eur::format(-500), Eur::quantity(150), Locales::month($date)]);
        $this->assertSame('März 2026', Locales::month(CarbonImmutable::parse('2026-03-01')));
    }
}

class LocaleProbeNotification extends \Illuminate\Notifications\Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }
}
