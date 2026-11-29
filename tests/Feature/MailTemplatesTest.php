<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Filament\Resources\MailTemplates\Pages\EditMailTemplate;
use App\Filament\Resources\MailTemplates\Pages\ListMailTemplates;
use App\Mail\MailTemplates;
use App\Models\MailTemplate;
use App\Models\Role;
use App\Models\User;
use App\Notifications\MailTemplatePreviewNotification;
use App\Notifications\ProcurementNotification;
use App\Notifications\SupportTicketNotification;
use Database\Seeders\SoftwarePermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MailTemplatesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    /** @return array<string, array{string}> */
    public static function templateKeys(): array
    {
        return array_map(fn (string $key): array => [$key], array_combine(MailTemplates::keys(), MailTemplates::keys()));
    }

    #[DataProvider('templateKeys')]
    public function test_every_template_renders_a_branded_outlook_safe_layout(string $key): void
    {
        $html = MailTemplates::previewHtml($key);

        $this->assertStringContainsString('xmlns:v="urn:schemas-microsoft-com:vml"', $html);
        $this->assertStringContainsString('<!--[if mso]>', $html);
        $this->assertStringContainsString('v:roundrect', $html);
        $this->assertStringContainsString('bgcolor="#2563eb"', $html);
        $this->assertMatchesRegularExpression('/<img src="data:image\/png;base64,[^"]+" alt="[^"]*" width="\d+" height="\d+"/', $html);
        $this->assertStringContainsString('role="presentation"', $html);
        $this->assertStringContainsString('width="600"', $html);
        $this->assertStringContainsString('Your IT support', $html);
        foreach (['<svg', 'display:flex', 'display:grid', 'position:absolute', 'background-image', '<link ', '<script'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $html, $forbidden);
        }
        $this->assertStringNotContainsString('data:image/svg', $html);
    }

    public function test_accent_color_logo_signature_and_footer_apply_to_the_mail(): void
    {
        $admin = $this->administrator();
        app(ApplicationSettings::class)->save($admin, ['accent_color' => '#fde047', 'mail_signature_html' => '<p><strong>Ihr Team vom Service-Desk</strong><br>Tel. 123</p>', 'mail_footer_text' => 'Nicht antworten.', 'support_email' => 'help@example.test'], 0);

        $html = MailTemplates::previewHtml('support_ticket');

        $this->assertStringContainsString('bgcolor="#fde047"', $html);
        $this->assertStringContainsString('color:#18181b;font-family', $html, 'Light accent colors get dark text on the button.');
        $this->assertStringContainsString('Ihr Team vom Service-Desk', $html);
        $this->assertStringContainsString('Nicht antworten.', $html);
        $this->assertStringContainsString('help@example.test', $html);
        $this->assertSame('#18181b', app(ApplicationSettings::class)->accentContrast());
    }

    public function test_dark_accent_colors_get_white_button_text(): void
    {
        app(ApplicationSettings::class)->save($this->administrator(), ['accent_color' => '#0f766e'], 0);

        $this->assertSame('#ffffff', app(ApplicationSettings::class)->accentContrast());
        $this->assertStringContainsString('color:#ffffff;font-family', MailTemplates::previewHtml('procurement'));
    }

    public function test_the_logo_is_embedded_as_a_content_id_image_when_sending(): void
    {
        $recipient = User::factory()->create();

        Notification::route('mail', $recipient->email)->notify(new MailTemplatePreviewNotification('document_approval'));

        $message = Mail::mailer()->getSymfonyTransport()->messages()->first()->getOriginalMessage();
        $this->assertStringContainsString('cid:', (string) $message->getHtmlBody());
        $this->assertNotEmpty($message->getAttachments());
        $this->assertStringStartsWith('[Test] ', $message->getSubject());
        $this->assertStringContainsString('Your approval is needed', (string) $message->getTextBody());
    }

    public function test_saved_texts_replace_the_defaults_and_placeholders_are_escaped(): void
    {
        MailTemplates::ensureRows();
        MailTemplate::where('key', 'support_ticket')->where('locale', 'en')->update(['subject' => 'Ticket {{ ticket }}: {{ subject }}', 'greeting' => 'Hallo,', 'intro' => "Erster Absatz.\n\nZweiter Absatz zu {{ subject }}.", 'outro' => '', 'button_label' => 'Ticket öffnen']);

        $mail = SupportTicketNotification::mail('support_ticket', 'SUP-000007', '<b>Drucker</b>', 'Neue Antwort', 'Text', 'https://example.test/t/7');
        $html = (string) $mail->render();

        $this->assertSame('Ticket SUP-000007: <b>Drucker</b>', $mail->subject);
        $this->assertSame('Ticket öffnen', $mail->actionText);
        $this->assertStringContainsString('Hallo,', $html);
        $this->assertStringContainsString('Zweiter Absatz zu &lt;b&gt;Drucker&lt;/b&gt;.', $html);
        $this->assertStringNotContainsString('<b>Drucker</b>', $html);
        $this->assertStringContainsString('Ticket öffnen', $html);
    }

    public function test_signature_html_is_sanitized_when_saved_and_when_rendered(): void
    {
        $admin = $this->administrator();
        $dirty = '<p style="color:#333;font-size:13px">Gruß <a href="https://example.test">Link</a> <a href="javascript:alert(1)">böse</a></p><script>alert(1)</script><img src="http://insecure.test/a.png"><img src="https://example.test/logo.png" alt="x" width="80"><p style="background:url(http://track.test/x)">Pixel</p><form action="x"><input></form>';

        Livewire::withQueryParams(['section' => 'mail'])->test(Settings::class)->fillForm(['mail_signature_html' => $dirty, 'mail_footer_text' => '  Fußzeile  '])->call('save');

        $stored = (string) app(ApplicationSettings::class)->values()['mail_signature_html'];
        $this->assertStringContainsString('href="https://example.test"', $stored);
        $this->assertStringContainsString('src="https://example.test/logo.png"', $stored);
        $this->assertStringContainsString('style="color:#333;font-size:13px"', $stored);
        foreach (['javascript:', '<script', '<form', '<input', 'http://insecure', 'track.test'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $stored, $forbidden);
        }
        $this->assertSame('Fußzeile', app(ApplicationSettings::class)->values()['mail_footer_text']);
        $this->assertStringNotContainsString('<script', (string) MailTemplates::using('support_ticket', [], fn () => MailTemplates::signatureHtml()));
        unset($admin);
    }

    public function test_templates_list_shows_all_notifications_and_the_editor_offers_preview_placeholders_and_reset(): void
    {
        $this->administrator();

        Livewire::test(ListMailTemplates::class)->assertSee('Ticket: update for the requester')->assertSee('Document approval')->assertSee('Deadline reminder')->assertSee('Default');
        $this->assertDatabaseCount('mail_templates', count(MailTemplates::keys()) * 2);
        $template = MailTemplate::where('key', 'document_approval')->where('locale', 'en')->sole();

        $editor = Livewire::test(EditMailTemplate::class, ['record' => $template->id])->assertSee('Preview')->assertSee('srcdoc', false)->assertSee('Hello Erika Example,')
            ->assertFormSet(['greeting' => 'Hello {{ name }},', 'button_label' => 'Review document'])
            ->fillForm(['button_label' => 'Jetzt entscheiden', 'intro' => 'Bitte heute noch erledigen.'])->assertSee('Jetzt entscheiden');
        $editor->call('save')->assertHasNoFormErrors();

        $template->refresh();
        $this->assertSame(['Jetzt entscheiden', 'Bitte heute noch erledigen.'], [$template->button_label, $template->intro]);
        $this->assertNull($template->subject, 'Unchanged default texts are not saved.');
        $this->assertSame('Jetzt entscheiden', MailTemplates::fields('document_approval')['button_label']);

        $editor->callAction('resetDefaults');
        $this->assertNull($template->fresh()->button_label);
        $this->assertSame('Review document', MailTemplates::fields('document_approval')['button_label']);
    }

    public function test_templates_are_customized_per_language_and_mails_use_the_recipients_language(): void
    {
        $this->administrator();
        MailTemplates::ensureRows();
        $german = MailTemplate::where('key', 'document_approval')->where('locale', 'de')->sole();
        $german->forceFill(['button_label' => 'Jetzt prüfen'])->save();

        $this->assertSame('Review document', MailTemplates::fields('document_approval', 'en')['button_label']);
        $this->assertSame(['Guten Tag {{ name }},', 'Jetzt prüfen'], [MailTemplates::fields('document_approval', 'de')['greeting'], MailTemplates::fields('document_approval', 'de')['button_label']]);
        Livewire::test(EditMailTemplate::class, ['record' => $german->id])->assertSee('Deutsch')->assertFormSet(['greeting' => 'Guten Tag {{ name }},', 'button_label' => 'Jetzt prüfen'])
            ->assertSee('Guten Tag Erika Muster,');

        User::factory()->create(['locale' => 'de'])->notify(new MailTemplatePreviewNotification('document_approval'));
        User::factory()->create(['locale' => 'en'])->notify(new MailTemplatePreviewNotification('document_approval'));

        [$toGerman, $toEnglish] = Mail::mailer()->getSymfonyTransport()->messages()->map(fn ($message): string => (string) $message->getOriginalMessage()->getTextBody())->all();
        $this->assertStringContainsString('Ihre Freigabe ist gefragt', $toGerman);
        $this->assertStringContainsString('Jetzt prüfen', $toGerman);
        $this->assertStringContainsString('Your approval is needed', $toEnglish);
        $this->assertStringContainsString('Review document', $toEnglish);
        $this->assertSame('en', app()->getLocale());
    }

    public function test_an_emptied_text_stays_empty_instead_of_falling_back_to_the_default(): void
    {
        $this->administrator();
        $template = MailTemplate::where('key', 'software_advisory')->where('locale', 'en')->firstOr(fn () => tap(new MailTemplate, fn (MailTemplate $new) => $new->forceFill(['key' => 'software_advisory', 'locale' => 'en'])->save()));

        Livewire::test(EditMailTemplate::class, ['record' => $template->id])->fillForm(['outro' => ''])->call('save')->assertHasNoFormErrors();

        $this->assertSame('', MailTemplates::fields('software_advisory')['outro']);
        $this->assertStringNotContainsString('Matches are based on the product name', MailTemplates::previewHtml('software_advisory'));
    }

    public function test_test_mail_goes_to_the_current_user_with_the_unsaved_texts(): void
    {
        Notification::fake();
        $admin = $this->administrator();
        MailTemplates::ensureRows();
        $template = MailTemplate::where('key', 'deadline_reminder')->where('locale', 'en')->sole();

        Livewire::test(EditMailTemplate::class, ['record' => $template->id])->fillForm(['button_label' => 'Ungespeichert'])->callAction('sendTest');

        Notification::assertSentOnDemand(MailTemplatePreviewNotification::class, fn (MailTemplatePreviewNotification $notification, array $channels, $notifiable): bool => $notifiable->routes['mail'] === $admin->email
            && $notification->key === 'deadline_reminder' && $notification->overrides['button_label'] === 'Ungespeichert');
        $this->assertNull($template->fresh()->button_label);
    }

    public function test_only_administrators_manage_templates_and_mail_settings(): void
    {
        $this->seed(SoftwarePermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('it'));

        $this->get('/infravo/mail-templates')->assertForbidden();
        $this->get('/infravo/settings?section=mail')->assertForbidden();
    }

    public function test_plain_text_version_contains_link_and_signature_without_markup(): void
    {
        app(ApplicationSettings::class)->save($this->administrator(), ['mail_signature_html' => '<p>Mit Gruß<br><strong>Service-Desk</strong></p>'], 0);
        $mail = ProcurementNotification::mail('BE-000001', 'Monitore', 'Antrag freigegeben', 'https://example.test/b/1');

        $text = (string) Mail::mailer()->render(['mail.branded', 'mail.branded-text'], $mail->data());
        $plain = view('mail.branded-text', $mail->data())->render();

        $this->assertStringContainsString('View procurement: https://example.test/b/1', $plain);
        $this->assertStringContainsString('Service-Desk', $plain);
        $this->assertStringNotContainsString('<strong>', $plain);
        $this->assertNotSame('', $text);
    }
}
