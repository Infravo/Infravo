<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Pages\Settings;
use App\Models\Role;
use App\Models\User;
use App\Services\Mail\SmtpConnection;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Tests\TestCase;

class SmtpSettingsTest extends TestCase
{
    use RefreshDatabase;

    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        parent::tearDown();
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    /** @param array<string, mixed> $changes */
    private function save(array $changes, int $revision = 0): void
    {
        app(ApplicationSettings::class)->save(auth()->user(), ['mail_enabled' => true, 'mail_host' => 'smtp.example.test', 'mail_port' => 587, 'mail_encryption' => 'tls',
            'mail_from_address' => 'it@example.test', ...$changes], $revision);
        app()->forgetInstance(ApplicationSettings::class);
    }

    public function test_form_saves_the_server_and_keeps_the_password_as_an_encrypted_secret(): void
    {
        $this->administrator();

        Livewire::withQueryParams(['section' => 'smtp'])->test(Settings::class)
            ->fillForm(['mail_enabled' => true, 'mail_host' => 'smtp.example.test', 'mail_port' => 465, 'mail_encryption' => 'ssl', 'mail_username' => 'it-versand', 'mail_password' => 'geheim', 'mail_from_address' => 'it@example.test'])
            ->call('save')->assertHasNoFormErrors();

        $settings = app(ApplicationSettings::class);
        $this->assertSame(['smtp.example.test', 465, 'ssl', 'it-versand'], [$settings->values()['mail_host'], $settings->values()['mail_port'], $settings->values()['mail_encryption'], $settings->values()['mail_username']]);
        $this->assertSame('geheim', $settings->secret('mail_password'));
        $this->assertArrayNotHasKey('mail_password', $settings->values());
        $this->assertStringNotContainsString('geheim', (string) \DB::table('application_settings')->value('values'));
    }

    public function test_enabling_requires_valid_host_and_sender_and_rejects_urls(): void
    {
        $this->administrator();

        foreach ([['mail_host' => null, 'mail_from_address' => 'it@example.test'], ['mail_host' => 'smtp://evil.test/pfad', 'mail_from_address' => 'it@example.test'], ['mail_host' => 'smtp.example.test', 'mail_from_address' => null], ['mail_host' => 'smtp.example.test', 'mail_from_address' => 'kein-mail']] as $data) {
            try {
                $this->save($data);
                $this->fail('Invalid SMTP settings were saved.');
            } catch (ValidationException) {
                $this->assertFalse(app(ApplicationSettings::class)->values()['mail_enabled']);
            }
        }
    }

    public function test_enabled_settings_replace_the_server_configuration_and_encryption_modes_map_to_transport_options(): void
    {
        $this->administrator();
        $this->save(['mail_username' => 'it-versand', 'mail_password' => 'geheim', 'mail_verify_peer' => false]);

        app(ApplicationSettings::class)->applyMail();

        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('it@example.test', config('mail.from.address'));
        $this->assertEquals(['smtp', 'smtp.example.test', 587, 'it-versand', 'geheim', true, true, false], [config('mail.mailers.smtp.scheme'), config('mail.mailers.smtp.host'), config('mail.mailers.smtp.port'),
            config('mail.mailers.smtp.username'), config('mail.mailers.smtp.password'), config('mail.mailers.smtp.require_tls'), config('mail.mailers.smtp.auto_tls') === true, config('mail.mailers.smtp.verify_peer')]);
        $this->assertInstanceOf(EsmtpTransport::class, Mail::mailer('smtp')->getSymfonyTransport());

        $this->save(['mail_encryption' => 'ssl', 'mail_port' => 465], 1);
        app(ApplicationSettings::class)->applyMail();
        $this->assertSame(['smtps', 465, false], [config('mail.mailers.smtp.scheme'), config('mail.mailers.smtp.port'), config('mail.mailers.smtp.require_tls')]);

        $this->save(['mail_encryption' => 'none', 'mail_port' => 25], 2);
        app(ApplicationSettings::class)->applyMail();
        $this->assertSame([false, false], [config('mail.mailers.smtp.require_tls'), config('mail.mailers.smtp.auto_tls')]);
    }

    public function test_without_the_switch_the_environment_configuration_stays_untouched(): void
    {
        $this->administrator();
        $before = config('mail.default');

        app(ApplicationSettings::class)->applyMail();

        $this->assertSame($before, config('mail.default'));
        $this->assertTrue(Event::hasListeners(JobProcessing::class), 'Queue-Worker laden die Einstellungen vor jedem Auftrag neu.');
    }

    public function test_connection_check_reports_an_unreachable_server_in_german(): void
    {
        $this->administrator();
        $this->save(['mail_host' => '127.0.0.1', 'mail_port' => 9, 'mail_encryption' => 'none']);
        app(ApplicationSettings::class)->applyMail();

        try {
            app(SmtpConnection::class)->test();
            $this->fail('The connection should have failed.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('cannot be reached', $exception->errors()['mail'][0]);
        }
        Livewire::withQueryParams(['section' => 'smtp'])->test(Settings::class)->call('testMailConnection')->assertNotified('Connection not confirmed');
    }

    public function test_connection_check_succeeds_against_a_server_that_greets_and_accepts_ehlo(): void
    {
        $this->administrator();
        $script = '$s = stream_socket_server("tcp://127.0.0.1:0", $e, $m); fwrite(STDOUT, stream_socket_get_name($s, false)."\n"); fflush(STDOUT);'
            .'stream_set_timeout($s, 8); $c = @stream_socket_accept($s, 8); if (! $c) { exit(1); } fwrite($c, "220 test ESMTP\r\n");'
            .'while (($l = fgets($c)) !== false) { if (stripos($l, "EHLO") === 0 || stripos($l, "HELO") === 0) { fwrite($c, "250 test\r\n"); } elseif (stripos($l, "QUIT") === 0) { fwrite($c, "221 bye\r\n"); break; } else { fwrite($c, "250 ok\r\n"); } }';
        $this->server = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $this->assertIsResource($this->server);
        stream_set_timeout($pipes[1], 5);
        $port = (int) substr((string) strrchr(trim((string) fgets($pipes[1])), ':'), 1);
        $this->assertGreaterThan(0, $port, 'The test SMTP server could not be started.');
        $this->save(['mail_host' => '127.0.0.1', 'mail_port' => $port, 'mail_encryption' => 'none']);
        app(ApplicationSettings::class)->applyMail();

        $this->assertSame('Connection and sign-in to the SMTP server were confirmed.', app(SmtpConnection::class)->test());
    }

    public function test_only_administrators_open_the_mail_delivery_settings(): void
    {
        $this->actingAs(User::factory()->create()->assignRole(Role::findOrCreate('panel_user', 'web')));

        $this->get('/infravo/settings?section=smtp')->assertForbidden();
    }
}
