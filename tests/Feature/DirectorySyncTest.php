<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Resources\DirectoryUsers\DirectoryUserResource;
use App\Filament\Resources\DirectoryUsers\Pages\ListDirectoryUsers;
use App\Jobs\SyncDirectory;
use App\Models\ApplicationSetting;
use App\Models\Asset;
use App\Models\DirectoryUser;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Policies\DirectoryUserPolicy;
use App\Services\Directory\DirectorySource;
use App\Services\Directory\DirectorySync;
use App\Services\Directory\LdapEntry;
use Carbon\CarbonImmutable;
use Database\Seeders\SoftwarePermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class DirectorySyncTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string, mixed>> */
    private array $directory = [];

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $this->directory = [];
        $this->app->bind(DirectorySource::class, fn (): DirectorySource => new class($this) implements DirectorySource
        {
            public function __construct(private DirectorySyncTest $test) {}

            public function users(): iterable
            {
                return $this->test->entries();
            }
        });
        TaskTemplate::factory()->create(['name' => 'Eintritt', 'kind' => 'onboarding', 'items' => ['Konto prüfen']]);
        TaskTemplate::factory()->create(['name' => 'Austritt', 'kind' => 'offboarding', 'items' => ['Zugänge sperren']]);
    }

    /** @return array<int, array<string, mixed>> */
    public function entries(): array
    {
        return $this->directory;
    }

    /** @param array<string, mixed> $overrides */
    private function account(string $guid, string $name, array $overrides = []): void
    {
        $this->directory[$guid] = [
            'guid' => $guid, 'sam' => strtolower(str_replace(' ', '.', $name)), 'upn' => strtolower(str_replace(' ', '.', $name)).'@firma.test', 'email' => strtolower(str_replace(' ', '.', $name)).'@firma.test',
            'display_name' => $name, 'department' => 'Vertrieb', 'job_title' => null, 'dn' => 'CN='.$name.',DC=firma,DC=test', 'enabled' => true,
            'expires_at' => null, 'created_at' => CarbonImmutable::now()->subDay(), 'last_logon_at' => null, ...$overrides,
        ];
    }

    private function sync(): array
    {
        return app(DirectorySync::class)->run();
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    /** @param array<string, mixed> $changes */
    private function configure(array $changes = []): void
    {
        $settings = app(ApplicationSettings::class);
        $current = ApplicationSetting::query()->find(1);
        $settings->save($this->administrator(), [
            'directory_enabled' => true, 'directory_sync_enabled' => true, 'directory_host' => 'dc.example.test', 'directory_port' => 636, 'directory_security' => 'ldaps',
            'directory_base_dn' => 'DC=example,DC=test', 'directory_bind_dn' => 'svc@example.test', 'directory_password' => 'synthetic-bind-password', ...$changes,
        ], $current?->revision ?? 0);
    }

    public function test_entries_are_parsed_from_ldap_attributes(): void
    {
        $guid = hex2bin('33221100554477668899aabbccddeeff');
        $entry = LdapEntry::normalize([
            'dn' => 'CN=Erika Müller,OU=Benutzer,DC=firma,DC=test', 'objectguid' => [$guid], 'samaccountname' => ['emueller'], 'mail' => ['erika@firma.test'], 'displayname' => ['Erika Müller'],
            'useraccountcontrol' => ['514'], 'accountexpires' => ['9223372036854775807'], 'whencreated' => ['20260110093000.0Z'], 'lastlogontimestamp' => ['133500000000000000'],
        ]);

        $this->assertSame('00112233-4455-6677-8899-aabbccddeeff', $entry['guid']);
        $this->assertSame('emueller', $entry['sam']);
        $this->assertFalse($entry['enabled']);
        $this->assertNull($entry['expires_at']);
        $this->assertSame('2026-01-10 09:30:00', $entry['created_at']->format('Y-m-d H:i:s'));
        $this->assertNotNull($entry['last_logon_at']);
        $this->assertTrue(LdapEntry::normalize(['dn' => 'CN=x', 'objectguid' => [$guid], 'useraccountcontrol' => ['512']])['enabled']);
        $this->assertNull(LdapEntry::normalize(['dn' => 'CN=x', 'objectguid' => ['kurz']]));
        $this->assertNull(LdapEntry::fileTime('0'));
    }

    public function test_the_first_run_only_records_the_baseline_without_tasks(): void
    {
        $this->account('a', 'Anna Alt');
        $this->account('b', 'Bernd Gesperrt', ['enabled' => false]);

        $result = $this->sync();

        $this->assertTrue($result['baseline']);
        $this->assertSame(2, $result['created']);
        $this->assertSame(0, Task::count());
        $this->assertTrue(DirectoryUser::where('guid', 'a')->firstOrFail()->baseline);
    }

    public function test_a_new_account_starts_an_onboarding_task_once(): void
    {
        $this->account('a', 'Anna Alt');
        $this->sync();
        $this->account('n', 'Nora Neu');

        $result = $this->sync();
        $this->sync();

        $this->assertSame(1, $result['tasks']);
        $this->assertSame(1, Task::count());
        $this->assertSame('Onboarding: Nora Neu', Task::firstOrFail()->title);
        $this->assertNotNull(DirectoryUser::where('guid', 'n')->firstOrFail()->onboarding_task_id);
    }

    public function test_old_accounts_that_appear_later_do_not_count_as_new_hires(): void
    {
        $this->account('a', 'Anna Alt');
        $this->sync();
        $this->account('o', 'Otto Ohne', ['created_at' => CarbonImmutable::now()->subYears(3)]);

        $this->sync();

        $this->assertSame(0, Task::count());
    }

    public function test_disabling_an_account_starts_offboarding_with_its_devices(): void
    {
        $this->account('a', 'Anna Alt');
        $this->account('b', 'Bernd Bleibt');
        $this->sync();
        Asset::factory()->create(['asset_tag' => 'INV-1', 'name' => 'CLIENT-1', 'assigned_to' => 'ANNA ALT']);
        Asset::factory()->create(['asset_tag' => 'INV-2', 'name' => 'CLIENT-2', 'assigned_to' => 'Bernd Bleibt']);
        $this->directory['a']['enabled'] = false;

        $result = $this->sync();
        $this->sync();

        $this->assertSame(1, $result['disabled']);
        $this->assertSame(1, Task::count());
        $task = Task::firstOrFail();
        $this->assertSame('Offboarding: Anna Alt', $task->title);
        $items = $task->subtasks()->pluck('title')->implode("\n");
        $this->assertStringContainsString('CLIENT-1', $items);
        $this->assertStringNotContainsString('CLIENT-2', $items);
        $this->assertSame(['INV-1'], $task->assets()->pluck('asset_tag')->all());
        $this->assertNotNull(DirectoryUser::where('guid', 'a')->firstOrFail()->disabled_at);
    }

    public function test_accounts_missing_from_the_directory_are_marked_removed_without_a_task(): void
    {
        $this->account('a', 'Anna Alt');
        $this->account('b', 'Bernd Bleibt');
        $this->sync();
        unset($this->directory['a']);

        $result = $this->sync();

        $this->assertSame(1, $result['removed']);
        $this->assertFalse(DirectoryUser::where('guid', 'a')->firstOrFail()->is_present);
        $this->assertSame(0, Task::count());
    }

    public function test_an_empty_result_aborts_the_sync(): void
    {
        $this->account('a', 'Anna Alt');
        $this->sync();
        $this->directory = [];

        $this->expectException(RuntimeException::class);
        try {
            $this->sync();
        } finally {
            $this->assertTrue(DirectoryUser::where('guid', 'a')->firstOrFail()->is_present);
        }
    }

    public function test_losing_more_than_half_of_the_accounts_aborts_the_sync(): void
    {
        foreach (range(1, 12) as $number) {
            $this->account('g'.$number, 'Person '.chr(64 + $number));
        }
        $this->sync();
        $this->directory = array_slice($this->directory, 0, 4, true);

        try {
            $this->sync();
            $this->fail('The sync should have been aborted.');
        } catch (RuntimeException) {
            $this->assertSame(12, DirectoryUser::where('is_present', true)->count());
        }
    }

    public function test_automatic_tasks_can_be_switched_off(): void
    {
        $this->account('a', 'Anna Alt');
        $this->sync();
        $this->configure(['directory_auto_tasks_enabled' => false]);
        $this->account('n', 'Nora Neu');

        $this->sync();

        $this->assertSame(0, Task::count());
    }

    public function test_accounts_are_linked_to_local_users_by_email_and_devices_by_assignment(): void
    {
        $local = User::factory()->create(['email' => 'Anna.Alt@firma.test']);
        $this->account('a', 'Anna Alt');
        $this->sync();
        $asset = Asset::factory()->create(['assigned_user_id' => $local->id, 'assigned_to' => null]);
        Asset::factory()->create(['assigned_to' => 'Jemand Anders']);

        $person = DirectoryUser::where('guid', 'a')->firstOrFail();

        $this->assertSame($local->id, $person->user_id);
        $this->assertSame([$asset->id], $person->assignedAssets()->pluck('id')->all());
    }

    public function test_the_scheduled_job_is_only_due_when_enabled_and_the_interval_has_passed(): void
    {
        $this->assertFalse(SyncDirectory::isDueForScheduledSync());
        $this->configure();
        $this->assertTrue(SyncDirectory::isDueForScheduledSync());

        Cache::put('directory:sync-job', ['status' => 'completed', 'message' => null, 'at' => now()->subMinutes(5)->toIso8601String()]);
        $this->assertFalse(SyncDirectory::isDueForScheduledSync());

        Cache::put('directory:sync-job', ['status' => 'completed', 'message' => null, 'at' => now()->subHours(3)->toIso8601String()]);
        $this->assertTrue(SyncDirectory::isDueForScheduledSync());
    }

    public function test_the_job_runs_the_sync_and_records_its_status(): void
    {
        $this->account('a', 'Anna Alt');

        (new SyncDirectory)->handle(app(DirectorySync::class));

        $this->assertSame(1, DirectoryUser::count());
        $this->assertSame('completed', Cache::get('directory:sync-job')['status']);
        $this->assertSame(1, Cache::get('directory:sync')['users']);
    }

    public function test_the_resource_is_read_only_and_requires_the_permission(): void
    {
        $this->configure();
        $person = DirectoryUser::factory()->create();
        $this->actingAs(User::factory()->create());
        $this->assertFalse(DirectoryUserResource::canViewAny());

        $admin = $this->administrator();

        $this->assertTrue(DirectoryUserResource::canViewAny());
        $this->assertTrue(DirectoryUserResource::shouldRegisterNavigation());
        $this->assertFalse(DirectoryUserResource::canCreate());
        $policy = new DirectoryUserPolicy;
        $this->assertFalse($policy->create($admin));
        $this->assertFalse($policy->update($admin, $person));
        $this->assertFalse($policy->delete($admin, $person));
    }

    public function test_the_it_role_receives_the_view_permissions(): void
    {
        $this->assertContains('ViewAny:DirectoryUser', array_map(fn ($permission): string => $permission->name, SoftwarePermissionsSeeder::itPermissions()));
    }

    public function test_the_list_shows_active_accounts_and_starts_an_offboarding_task(): void
    {
        $this->configure();
        $active = DirectoryUser::factory()->create(['display_name' => 'Anna Aktiv']);
        $gone = DirectoryUser::factory()->create(['display_name' => 'Gerd Gesperrt', 'account_enabled' => false]);

        Livewire::test(ListDirectoryUsers::class)
            ->assertCanSeeTableRecords([$active])
            ->assertCanNotSeeTableRecords([$gone])
            ->callTableAction('startOffboarding', $active);

        $this->assertNotNull($active->fresh()->offboarding_task_id);
        $this->assertSame(1, Task::count());
    }
}
