<?php

namespace Tests\Feature;

use App\Filament\Pages\SystemUpdates;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SsoIdentity;
use App\Models\User;
use App\Services\System\SystemUpdates as Gateway;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class SystemUpdatesTest extends TestCase
{
    use RefreshDatabase;

    private string $run;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $this->run = sys_get_temp_dir().'/infravo-run-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->run.'/status');
        File::ensureDirectoryExists($this->run.'/requests');
        config(['infravo.run_path' => $this->run, 'infravo.version' => '1.0.0']);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->run);
        parent::tearDown();
    }

    private function writeStatus(string $name, array|string $content): void
    {
        file_put_contents($this->run.'/status/'.$name, is_array($content) ? json_encode($content) : $content);
    }

    private function heartbeat(int $secondsAgo = 5): void
    {
        $this->writeStatus('heartbeat', (string) (now()->timestamp - $secondsAgo));
    }

    private function available(string $latest = '1.1.0'): void
    {
        $this->writeStatus('update-status.json', ['checked_at' => now()->toIso8601String(), 'current' => '1.0.0', 'latest' => $latest, 'available' => true, 'changelog_url' => 'https://example.test/c', 'php_version' => '8.5.1', 'breaking' => false]);
    }

    private function administrator(): User
    {
        $user = User::factory()->create(['password' => Hash::make('geheim-passwort-1')]);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    private function viewer(array $permissions): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach ($permissions as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);

        return $user;
    }

    /** @return list<array<string, mixed>> */
    private function requests(): array
    {
        return array_map(fn (string $file): array => json_decode((string) file_get_contents($file), true), glob($this->run.'/requests/req-*.json') ?: []);
    }

    public function test_the_updater_counts_as_available_only_with_a_fresh_heartbeat(): void
    {
        $gateway = Gateway::make();
        $this->assertFalse($gateway->updaterAvailable());
        $this->heartbeat(300);
        $this->assertFalse($gateway->updaterAvailable());
        $this->heartbeat(5);
        $this->assertTrue($gateway->updaterAvailable());
    }

    public function test_requests_are_written_atomically_with_a_fixed_shape(): void
    {
        $this->heartbeat();

        Gateway::make()->request('update', '1.2.3-rc.1', "Ina <script>\nAdmin@firma.test");

        $requests = $this->requests();
        $this->assertCount(1, $requests);
        $this->assertSame(['action', 'requested_at', 'requested_by', 'version'], collect(array_keys($requests[0]))->sort()->values()->all());
        $this->assertSame('update', $requests[0]['action']);
        $this->assertSame('1.2.3-rc.1', $requests[0]['version']);
        $this->assertSame('Ina scriptAdmin@firma.test', $requests[0]['requested_by']);
        $this->assertSame([], glob($this->run.'/requests/*.tmp'));
    }

    public function test_invalid_actions_and_versions_are_rejected_without_writing_anything(): void
    {
        $this->heartbeat();

        foreach ([['rm -rf', null], ['update', '1.0; reboot'], ['update', '../../etc'], ['update', 'v1']] as [$action, $version]) {
            try {
                Gateway::make()->request($action, $version, 'x');
                $this->fail('The request should have been rejected: '.$action.' '.$version);
            } catch (ValidationException) {
            }
        }

        $this->assertSame([], $this->requests());
    }

    public function test_no_second_request_is_accepted_while_a_job_runs_or_is_pending(): void
    {
        $this->heartbeat();
        Gateway::make()->request('check', null, 'x');

        $this->expectException(ValidationException::class);
        Gateway::make()->request('backup', null, 'x');
    }

    public function test_requests_need_a_running_updater(): void
    {
        $this->expectException(ValidationException::class);

        Gateway::make()->request('check', null, 'x');
    }

    public function test_status_files_are_parsed_and_unsafe_links_are_dropped(): void
    {
        $this->writeStatus('update-status.json', ['checked_at' => '2026-11-01T10:00:00Z', 'current' => '1.0.0', 'latest' => '1.1.0', 'available' => true, 'changelog_url' => 'javascript:alert(1)', 'php_version' => '8.5.1', 'breaking' => true, 'channel' => 'rm -rf']);
        $this->writeStatus('job.json', ['id' => '1-2', 'action' => 'update', 'version' => '1.1.0', 'requested_by' => 'ina', 'state' => 'running', 'step' => 'Datenbank migrieren', 'started_at' => '2026-11-01T10:00:00Z', 'finished_at' => '', 'exit_code' => null]);
        $this->writeStatus('job.log', "==> a\n==> b\n==> c");

        $gateway = Gateway::make();

        $this->assertSame('stable', $gateway->updateStatus()['channel']);
        $this->assertSame('1.1.0', $gateway->updateStatus()['latest']);
        $this->assertNull($gateway->updateStatus()['changelog_url']);
        $this->assertTrue($gateway->updateStatus()['breaking']);
        $this->assertSame('running', $gateway->job()['state']);
        $this->assertTrue($gateway->isBusy());
        $this->assertSame("==> b\n==> c", $gateway->jobLog(2));
    }

    private function changelog(): string
    {
        return <<<'MD'
            # Changelog

            ## [Unreleased]

            - Not released yet

            ## [1.2.0] - 2026-12-20

            - Newer than the latest release

            ## [1.1.0] - 2026-12-10

            ### Added
            - **Asset labels** with QR codes
            - <script>alert(1)</script> and [a link](javascript:alert)

            ## [1.0.1] - 2026-12-05

            ### Fixed
            - Backup restore

            ## [1.0.0] - 2026-12-01

            - Already installed

            [1.1.0]: https://example.test/compare/v1.0.1...v1.1.0
            MD;
    }

    public function test_the_changes_between_the_installed_and_the_latest_version_are_read_from_the_changelog_newest_first(): void
    {
        $this->available('1.1.0');
        $this->writeStatus('changelog.md', $this->changelog());

        $changes = Gateway::make()->changes();

        $this->assertSame(['1.1.0', '1.0.1'], array_column($changes, 'version'));
        $this->assertSame('2026-12-10', $changes[0]['date']);
        $this->assertStringContainsString('<strong>Asset labels</strong>', $changes[0]['html']->toHtml());
        $this->assertStringContainsString('&lt;script&gt;', $changes[0]['html']->toHtml());
        $this->assertStringNotContainsString('href="javascript', $changes[0]['html']->toHtml());
        $this->assertStringNotContainsString('example.test/compare', $changes[0]['html']->toHtml());
        $this->assertStringContainsString('Backup restore', $changes[1]['html']->toHtml());
    }

    public function test_there_are_no_changes_without_a_changelog_or_an_update_status(): void
    {
        $this->available('1.1.0');
        $this->assertSame([], Gateway::make()->changes());

        File::delete($this->run.'/status/update-status.json');
        $this->writeStatus('changelog.md', $this->changelog());
        $this->assertSame([], Gateway::make()->changes());
    }

    public function test_the_changes_open_in_a_modal_and_fall_back_to_the_release_link_without_a_changelog(): void
    {
        $this->heartbeat();
        $this->available('1.1.0');
        $this->viewer(['View:SystemUpdates']);

        Livewire::test(SystemUpdates::class)->assertActionHidden('viewChanges')->assertSeeHtml('href="https://example.test/c"');

        $this->writeStatus('changelog.md', $this->changelog());
        Livewire::test(SystemUpdates::class)->assertActionVisible('viewChanges')->assertDontSeeHtml('href="https://example.test/c"')
            ->mountAction('viewChanges')->assertMountedActionModalSee(['Changes in 1.1.0', 'Installed: 1.0.0', 'Asset labels', 'Backup restore', 'Open on GitHub'])
            ->assertMountedActionModalDontSee(['Already installed', 'Newer than the latest release']);
    }

    public function test_a_rollback_is_only_possible_right_after_a_completed_update_of_the_installed_version(): void
    {
        $this->writeStatus('state.json', ['from' => '0.9.0', 'to' => '1.0.0', 'status' => 'ok', 'started_at' => 'x', 'backup' => 'infravo-0.9.0.tar.gz']);
        $this->assertTrue(Gateway::make()->canRollback());

        $this->writeStatus('state.json', ['from' => '0.9.0', 'to' => '1.0.0', 'status' => 'rolled_back', 'started_at' => 'x', 'backup' => 'a']);
        $this->assertFalse(Gateway::make()->canRollback());

        $this->writeStatus('state.json', ['from' => '0.8.0', 'to' => '0.9.0', 'status' => 'ok', 'started_at' => 'x', 'backup' => 'a']);
        $this->assertFalse(Gateway::make()->canRollback());
    }

    public function test_the_page_needs_the_view_permission(): void
    {
        $this->viewer([]);
        $this->get('/app/system-updates')->assertForbidden();

        $this->viewer(['View:SystemUpdates']);
        $this->get('/app/system-updates')->assertOk()->assertSee('1.0.0')->assertSee('The updater is not set up');
    }

    public function test_the_page_shows_the_available_update_and_hides_actions_without_the_update_permission(): void
    {
        $this->heartbeat();
        $this->available();
        $this->viewer(['View:SystemUpdates']);

        Livewire::test(SystemUpdates::class)->assertSee('Update available')->assertSee('PHP 8.5.1')->assertActionHidden('installUpdate')->assertActionHidden('checkNow');

        $this->viewer(['View:SystemUpdates', 'Update:SystemUpdates']);
        Livewire::test(SystemUpdates::class)->assertActionVisible('installUpdate')->assertActionVisible('checkNow')->assertActionVisible('backupNow')->assertActionHidden('rollback');
    }

    public function test_installing_needs_only_the_password_and_is_recorded_in_the_audit_log(): void
    {
        $this->heartbeat();
        $this->available('1.1.0');
        $this->administrator();

        Livewire::test(SystemUpdates::class)->mountAction('installUpdate')
            ->assertMountedActionModalSee(['Update to 1.1.0', 'Your password'])->assertMountedActionModalDontSee('Enter the target version to confirm');
        Livewire::test(SystemUpdates::class)->callAction('installUpdate', ['password' => 'falsch'])->assertHasActionErrors(['password']);
        Livewire::test(SystemUpdates::class)->callAction('installUpdate')->assertHasActionErrors(['password' => 'required']);
        $this->assertSame([], $this->requests());

        Livewire::test(SystemUpdates::class)->callAction('installUpdate', ['password' => 'geheim-passwort-1'])->assertHasNoActionErrors();

        $this->assertSame('1.1.0', $this->requests()[0]['version']);
        $entry = AuditLog::where('event', 'update.requested')->firstOrFail();
        $this->assertSame('warning', $entry->severity);
        $this->assertSame('update', $entry->data()['action']);
    }

    public function test_users_who_only_sign_in_via_sso_confirm_the_update_without_a_password(): void
    {
        $this->heartbeat();
        $this->available('1.1.0');
        SsoIdentity::factory()->for($this->administrator())->create();

        Livewire::test(SystemUpdates::class)->mountAction('installUpdate')->assertMountedActionModalDontSee('Your password');
        Livewire::test(SystemUpdates::class)->callAction('installUpdate')->assertHasNoActionErrors();

        $this->assertSame('1.1.0', $this->requests()[0]['version']);
    }

    public function test_a_rollback_request_needs_the_typed_confirmation(): void
    {
        $this->heartbeat();
        $this->administrator();
        $this->writeStatus('state.json', ['from' => '0.9.0', 'to' => '1.0.0', 'status' => 'ok', 'started_at' => 'x', 'backup' => 'infravo-0.9.0.tar.gz']);
        Livewire::test(SystemUpdates::class)->assertActionVisible('rollback')->callAction('rollback', ['confirmation' => 'ja', 'password' => 'geheim-passwort-1'])->assertHasActionErrors(['confirmation']);
        Livewire::test(SystemUpdates::class)->callAction('rollback', ['confirmation' => 'RESET', 'password' => 'geheim-passwort-1'])->assertHasNoActionErrors();

        $this->assertSame('rollback', $this->requests()[0]['action']);
    }

    public function test_the_status_endpoint_returns_the_job_and_is_protected(): void
    {
        $this->heartbeat();
        $this->writeStatus('job.json', ['id' => '1-2', 'action' => 'update', 'version' => '1.1.0', 'requested_by' => 'ina', 'state' => 'running', 'step' => 'Neue Version starten', 'started_at' => '2026-11-01T10:00:00Z', 'finished_at' => '', 'exit_code' => null]);
        $this->viewer([]);
        $this->getJson('/app/system-updates/status')->assertForbidden();

        $this->administrator();
        $this->getJson('/app/system-updates/status')->assertOk()->assertJsonPath('job.step', 'Neue Version starten')->assertJsonPath('version', '1.0.0')->assertJsonPath('busy', true);
    }
}
