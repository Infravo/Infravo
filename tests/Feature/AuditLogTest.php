<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Resources\AuditLogs\AuditLogResource;
use App\Filament\Resources\AuditLogs\Pages\ListAuditLogs;
use App\Jobs\ForwardAuditLog;
use App\Models\ApplicationSetting;
use App\Models\Asset;
use App\Models\AuditForwarding;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Policies\AuditLogPolicy;
use App\Services\Audit\AuditHash;
use App\Services\Audit\AuditSchema;
use App\Services\Audit\AuditTrail;
use App\Services\Audit\AuditVerifier;
use App\Services\Audit\SiemForwarder;
use App\Services\Audit\SyslogMessage;
use Filament\Facades\Filament;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use LogicException;
use Mockery;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function administrator(): User
    {
        $user = User::firstWhere('email', 'ina@firma.test') ?? User::factory()->create(['name' => 'Ina IT', 'email' => 'ina@firma.test']);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    /** @param array<string, mixed> $changes */
    private function configureSiem(array $changes = []): void
    {
        $current = ApplicationSetting::query()->find(1);
        app(ApplicationSettings::class)->save($this->administrator(), ['siem_enabled' => true, 'siem_host' => '127.0.0.1', 'siem_port' => 514, 'siem_protocol' => 'tcp', 'siem_format' => 'rfc3164', ...$changes], $current?->revision ?? 0);
    }

    private function openTrap(): array
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
        $this->assertNotFalse($server, (string) $message);

        return [$server, (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1)];
    }

    private function dropTriggers(): void
    {
        DB::statement('DROP TRIGGER audit_logs_no_update');
        DB::statement('DROP TRIGGER audit_logs_no_delete');
    }

    public function test_entries_are_chained_and_the_chain_verifies(): void
    {
        $first = AuditTrail::record('test.one', 'Erstes Ereignis', ['properties' => ['b' => 2, 'a' => 1]]);
        $second = AuditTrail::record('test.two', 'Zweites Ereignis', ['severity' => 'warning', 'actor_name' => 'Systemtest']);

        $this->assertSame([1, 2], [$first, $second]);
        $logs = AuditLog::query()->orderBy('seq')->get();
        $this->assertSame(AuditHash::GENESIS, $logs[0]->prev_hash);
        $this->assertSame($logs[0]->hash, $logs[1]->prev_hash);
        $this->assertSame('{"a":1,"b":2}', $logs[0]->properties);
        $result = app(AuditVerifier::class)->verify();
        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['checked']);
    }

    public function test_entries_cannot_be_changed_or_deleted(): void
    {
        AuditTrail::record('test.one', 'Erstes Ereignis');

        foreach ([fn () => DB::table('audit_logs')->update(['description' => 'manipuliert']), fn () => DB::table('audit_logs')->delete()] as $attempt) {
            try {
                $attempt();
                $this->fail('The database should have rejected the change.');
            } catch (QueryException $exception) {
                $this->assertStringContainsString('immutable', $exception->getMessage());
            }
        }
        $this->assertSame('Erstes Ereignis', AuditLog::firstOrFail()->description);
        $this->expectException(LogicException::class);
        AuditLog::firstOrFail()->delete();
    }

    public function test_tampering_and_removed_entries_are_detected(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            AuditTrail::record('test.'.$name, 'Ereignis '.$name);
        }
        $this->dropTriggers();

        DB::table('audit_logs')->where('seq', 2)->update(['description' => 'Ereignis x']);
        $changed = app(AuditVerifier::class)->verify();
        $this->assertFalse($changed['ok']);
        $this->assertSame(2, $changed['failure']['seq']);
        $this->assertSame('Content was changed', $changed['failure']['reason']);

        DB::table('audit_logs')->where('seq', 2)->update(['description' => 'Ereignis b']);
        $this->assertTrue(app(AuditVerifier::class)->verify()['ok']);
        DB::table('audit_logs')->where('seq', 2)->delete();
        $removed = app(AuditVerifier::class)->verify();
        $this->assertFalse($removed['ok']);
        $this->assertSame(3, $removed['failure']['seq']);
    }

    public function test_credentials_are_redacted_from_event_data(): void
    {
        AuditTrail::record('test.secret', 'Mit Geheimnis', ['properties' => ['changed' => ['smtp_password' => 'geheim', 'host' => 'mail'], 'api_token' => 'abc']]);

        $data = AuditLog::firstOrFail()->data();

        $this->assertSame('[verborgen]', $data['api_token']);
        $this->assertSame('[verborgen]', $data['changed']['smtp_password']);
        $this->assertSame('mail', $data['changed']['host']);
    }

    public function test_sign_ins_failures_and_data_changes_are_recorded(): void
    {
        $user = User::factory()->create(['name' => 'Max Muster', 'email' => 'max@firma.test']);

        Event::dispatch(new Login('web', $user, false));
        Event::dispatch(new Failed('web', null, ['email' => 'fremd@firma.test', 'password' => 'geheim']));
        $this->actingAs($user);
        Asset::factory()->create(['name' => 'CLIENT-9']);

        $login = AuditLog::where('event', 'auth.login')->firstOrFail();
        $this->assertSame('Max Muster', $login->actor_name);
        $this->assertSame('authentication', $login->category);
        $failed = AuditLog::where('event', 'auth.failed')->firstOrFail();
        $this->assertSame('fremd@firma.test', $failed->actor_email);
        $this->assertSame('warning', $failed->severity);
        $this->assertStringNotContainsString('geheim', (string) $failed->properties);
        $created = AuditLog::where('event', 'data.created')->where('subject_type', 'Asset')->firstOrFail();
        $this->assertSame('Max Muster', $created->actor_name);
        $this->assertSame('CLIENT-9', $created->subject_label);
    }

    public function test_settings_changes_are_recorded_without_values(): void
    {
        $this->configureSiem();

        $entry = AuditLog::where('event', 'settings.updated')->firstOrFail();

        $this->assertSame('settings', $entry->category);
        $this->assertContains('siem_host', $entry->data()['changed_fields']);
        $this->assertStringNotContainsString('127.0.0.1', (string) $entry->properties);
    }

    public function test_syslog_lines_carry_priority_and_json_for_both_formats(): void
    {
        AuditTrail::record('test.one', 'Ereignis mit Umlaut ä', ['severity' => 'critical', 'actor_name' => 'Ina IT', 'ip_address' => '10.0.0.5']);
        $row = (array) DB::table('audit_logs')->first();

        $classic = SyslogMessage::format($row, 'rfc3164', 'infravo-host');
        $modern = SyslogMessage::format($row, 'rfc5424', 'infravo-host');

        $this->assertMatchesRegularExpression('/^<130>[A-Z][a-z]{2} \d{1,2} \d{2}:\d{2}:\d{2} infravo-host infravo\[1\]: \{/', $classic);
        $this->assertMatchesRegularExpression('/^<130>1 \d{4}-\d{2}-\d{2}T[\d:.]+Z infravo-host infravo - test\.one - \{/', $modern);
        $payload = json_decode(substr($classic, strpos($classic, '{')), true);
        $this->assertSame('Ereignis mit Umlaut ä', $payload['description']);
        $this->assertSame('10.0.0.5', $payload['srcip']);
        $this->assertSame($row['hash'], $payload['hash']);
        $this->assertStringNotContainsString("\n", $classic);
    }

    public function test_pending_entries_are_forwarded_in_order_and_the_cursor_advances(): void
    {
        [$server, $port] = $this->openTrap();
        $this->configureSiem(['siem_port' => $port]);
        AuditTrail::record('test.one', 'Erstes');
        AuditTrail::record('test.two', 'Zweites');
        $total = AuditLog::count();

        $result = app(SiemForwarder::class)->forwardPending();

        $this->assertSame($total, $result['sent']);
        $connection = stream_socket_accept($server, 2);
        $lines = array_filter(explode("\n", stream_get_contents($connection)));
        $this->assertCount($total, $lines);
        $this->assertStringContainsString('"event":"test.two"', $lines[$total - 1]);
        $this->assertSame($total, AuditForwarding::state()->last_seq);
        $this->assertSame(0, app(SiemForwarder::class)->forwardPending()['sent']);
    }

    public function test_a_failed_transfer_keeps_the_cursor_and_is_retried(): void
    {
        [$server, $port] = $this->openTrap();
        fclose($server);
        $this->configureSiem(['siem_port' => $port]);
        AuditTrail::record('test.one', 'Erstes');

        try {
            app(SiemForwarder::class)->forwardPending();
            $this->fail('The transfer should have failed.');
        } catch (RuntimeException) {
            $state = AuditForwarding::state();
            $this->assertSame(0, $state->last_seq);
            $this->assertSame(1, $state->consecutive_failures);
            $this->assertNotNull($state->last_error);
        }

        [$server, $port] = $this->openTrap();
        $this->configureSiem(['siem_port' => $port]);
        $this->assertGreaterThan(0, app(SiemForwarder::class)->forwardPending()['sent']);
        $this->assertSame(0, AuditForwarding::state()->consecutive_failures);
    }

    public function test_new_entries_schedule_a_forwarding_job_only_when_enabled(): void
    {
        Queue::fake();
        AuditTrail::record('test.one', 'Ohne SIEM');
        Queue::assertNothingPushed();

        $this->configureSiem();
        Queue::fake();
        AuditTrail::record('test.two', 'Mit SIEM');

        Queue::assertPushed(ForwardAuditLog::class);
    }

    public function test_siem_settings_are_validated(): void
    {
        $admin = $this->administrator();

        $this->expectException(ValidationException::class);
        app(ApplicationSettings::class)->save($admin, ['siem_enabled' => true, 'siem_host' => 'https://wazuh/pfad', 'siem_port' => 514, 'siem_protocol' => 'tcp', 'siem_format' => 'rfc3164'], 0);
    }

    public function test_only_permitted_users_see_the_log_and_viewing_it_is_recorded(): void
    {
        $this->actingAs(User::factory()->create());
        $this->assertFalse(AuditLogResource::canViewAny());

        $this->administrator();
        $this->assertTrue(AuditLogResource::canViewAny());
        $entry = AuditTrail::record('test.one', 'Sichtbares Ereignis');

        Livewire::test(ListAuditLogs::class)->assertCanSeeTableRecords(AuditLog::where('seq', $entry)->get());

        $this->assertTrue(AuditLog::where('event', 'audit.viewed')->exists());
        $policy = new AuditLogPolicy;
        $this->assertFalse($policy->update(auth()->user(), AuditLog::firstOrFail()));
        $this->assertFalse($policy->delete(auth()->user(), AuditLog::firstOrFail()));
    }

    public function test_the_chain_can_be_verified_and_exported_from_the_list(): void
    {
        $this->administrator();
        AuditTrail::record('test.one', 'Ereignis');

        Livewire::test(ListAuditLogs::class)->callAction('verifyChain')->assertNotified()->callAction('exportCsv')->assertFileDownloaded();

        $this->assertTrue(AuditLog::where('event', 'audit.verified')->exists());
        $this->assertTrue(AuditLog::where('event', 'export.csv')->exists());
        $this->assertTrue(app(AuditVerifier::class)->verify()['ok']);
    }

    public function test_the_provision_command_grants_only_insert_and_select(): void
    {
        config(['database.connections.mysql_audit.password' => "pw'1", 'database.connections.mysql_audit.username' => 'infravo_audit', 'database.connections.mysql_audit.database' => 'infravo_audit']);

        $this->artisan('audit:provision')
            ->expectsOutputToContain('GRANT SELECT, INSERT ON `infravo_audit`.`audit_logs` TO \'infravo_audit\'@\'%\';')
            ->expectsOutputToContain('BEFORE UPDATE')
            ->expectsOutputToContain("IDENTIFIED BY 'pw\\'1'")
            ->assertSuccessful();
    }

    public function test_system_events_can_be_noted_from_the_command_line(): void
    {
        $this->artisan('audit:note', ['event' => 'backup.completed', 'description' => 'Sicherung erstellt', '--property' => ['file=infravo.tar.gz', 'size=12'], '--severity' => 'notice'])->assertSuccessful();

        $entry = AuditLog::where('event', 'backup.completed')->firstOrFail();

        $this->assertSame('system', $entry->category);
        $this->assertSame('notice', $entry->severity);
        $this->assertSame(['file' => 'infravo.tar.gz', 'size' => '12'], $entry->data());
        $this->artisan('audit:note', ['event' => 'auth.login', 'description' => 'Gefälscht'])->assertFailed();
        $this->assertFalse(AuditLog::where('description', 'Gefälscht')->exists());
    }

    public function test_audit_table_is_installed_without_triggers_when_mysql_denies_them(): void
    {
        Log::spy();
        $executed = [];
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('unprepared')->andReturnUsing(function (string $statement) use (&$executed): bool {
            if (str_starts_with($statement, 'CREATE TRIGGER')) {
                $denied = new PDOException('You do not have the SUPER privilege and binary logging is enabled');
                $denied->errorInfo = ['HY000', 1419, 'You do not have the SUPER privilege and binary logging is enabled'];

                throw new QueryException('mysql', $statement, [], $denied);
            }
            $executed[] = $statement;

            return true;
        });

        $this->assertFalse(AuditSchema::install($connection, 'audit_logs'));
        $this->assertCount(1, $executed);
        $this->assertStringStartsWith('CREATE TABLE IF NOT EXISTS `audit_logs`', $executed[0]);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_audit_installation_still_fails_on_other_database_errors(): void
    {
        $connection = Mockery::mock(Connection::class);
        $connection->shouldReceive('getDriverName')->andReturn('mysql');
        $connection->shouldReceive('unprepared')->andThrow(new QueryException('mysql', 'CREATE TABLE', [], new PDOException('Access denied')));

        $this->expectException(QueryException::class);
        AuditSchema::install($connection, 'audit_logs');
    }
}
