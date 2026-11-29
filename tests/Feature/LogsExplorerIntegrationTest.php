<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use LaBoiteACode\FilamentLogsExplorer\FilamentLogsExplorerPlugin;
use LaBoiteACode\FilamentLogsExplorer\Pages\LogsExplorer;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LogsExplorerIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_the_panel_login(): void
    {
        $this->get('/infravo/application-logs')->assertRedirect('/infravo/login');
    }

    #[DataProvider('nonAdministratorRoles')]
    public function test_non_administrators_cannot_open_the_page_or_mount_its_livewire_component(?string $role): void
    {
        $this->fakeLogDirectory();
        $user = User::factory()->create();
        if ($role !== null) {
            $user->assignRole(Role::findOrCreate($role, 'web'));
        }
        $this->actingAs($user);

        $this->get('/infravo/application-logs')->assertForbidden();
        Livewire::test(LogsExplorer::class)->assertForbidden();
    }

    public function test_administrator_sees_the_native_german_page_and_published_assets(): void
    {
        $disk = $this->fakeLogDirectory();
        $disk->put('application/laravel.log', 'Technischer Testeintrag');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($user)->get('/infravo/application-logs')->assertOk()
            ->assertSee('Application logs')->assertSee('Update')->assertSee('laravel.log')
            ->assertSee('/css/laboiteacode/filament-logs-explorer/filament-logs-explorer.css', false)
            ->assertSee('/js/laboiteacode/filament-logs-explorer/filament-logs-explorer.js', false)
            ->assertDontSee('lge-file-delete', false);
    }

    public function test_native_viewer_escapes_log_content_and_downloads_the_exact_private_file(): void
    {
        $disk = $this->fakeLogDirectory();
        $content = "[2026-10-09 00:00:00] local.INFO: <script>alert('test')</script>\n";
        $disk->put('application/laravel.log', $content);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $id = FilamentLogsExplorerPlugin::get()->makeChannelRepository()->files()->sole()->id();

        $component = Livewire::test(LogsExplorer::class)
            ->mountAction('viewLog', ['file' => $id])->assertActionMounted('viewLog');
        $viewer = $component->instance()->getMountedAction()->getModalContent()->render();

        $this->assertStringContainsString('&lt;script&gt;', $viewer);
        $this->assertStringNotContainsString("<script>alert('test')</script>", $viewer);
        $this->assertStringContainsString('Search in this file…', $viewer);
        $component->call('downloadFile', $id)->assertFileDownloaded('laravel.log', $content);
        $this->assertSame($content, $disk->get('application/laravel.log'));
    }

    #[DataProvider('serverActions')]
    public function test_revoked_administrator_is_refused_before_any_server_action(string $method, array $arguments): void
    {
        $disk = $this->fakeLogDirectory();
        $disk->put('application/laravel.log', 'Unveraenderter Testinhalt');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $component = Livewire::test(LogsExplorer::class)->assertOk();
        $user->removeRole('super_admin');
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $component->call($method, ...$arguments)->assertForbidden();

        $this->assertSame('Unveraenderter Testinhalt', $disk->get('application/laravel.log'));
    }

    public function test_even_an_administrator_cannot_execute_the_disabled_delete_action(): void
    {
        $disk = $this->fakeLogDirectory();
        $disk->put('application/laravel.log', 'Unveraenderter Testinhalt');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $id = FilamentLogsExplorerPlugin::get()->makeChannelRepository()->files()->sole()->id();

        Livewire::test(LogsExplorer::class)
            ->assertActionHidden('deleteLog')
            ->call('mountAction', 'deleteLog', ['file' => $id])
            ->call('callMountedAction')
            ->assertOk();

        $this->assertFalse(FilamentLogsExplorerPlugin::get()->canDelete());
        $this->assertSame('Unveraenderter Testinhalt', $disk->get('application/laravel.log'));
    }

    #[DataProvider('forgedIdentifiers')]
    public function test_arbitrary_paths_and_identifiers_cannot_read_or_download_other_files(string $mode): void
    {
        $disk = $this->fakeLogDirectory();
        $disk->put('outside/laravel.log', 'Nicht freigegebener Testinhalt');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $id = match ($mode) {
            'raw path' => $disk->path('outside/laravel.log'),
            'traversal' => '../../.env',
            'opaque id' => hash('sha256', $disk->path('outside/laravel.log')),
        };

        $component = Livewire::test(LogsExplorer::class)
            ->mountAction('viewLog', ['file' => $id])->assertActionMounted('viewLog');

        $this->assertNull($component->instance()->getMountedAction()->getModalContent());
        $component->call('downloadFile', $id)->assertNoFileDownloaded();

        $this->assertSame('Nicht freigegebener Testinhalt', $disk->get('outside/laravel.log'));
    }

    public function test_only_configured_laravel_files_inside_the_log_directory_are_listed(): void
    {
        $disk = $this->fakeLogDirectory();
        $disk->put('application/laravel.log', 'Single Testinhalt');
        $disk->put('application/laravel-2026-10-08.log', 'Daily Testinhalt');
        $disk->put('application/laravel-secret.log', 'Andere Datei');
        $disk->put('application/untracked.log', 'Andere Datei');
        $disk->put('outside/laravel.log', 'Nicht freigegebener Testinhalt');
        symlink($disk->path('outside/laravel.log'), $disk->path('application/laravel-2026-10-07.log'));
        config(['logging.channels.other' => ['driver' => 'single', 'path' => $disk->path('outside/laravel.log')]]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        $files = FilamentLogsExplorerPlugin::get()->makeChannelRepository()->files();

        $this->assertSame(['laravel.log', 'laravel-2026-10-08.log'], $files->pluck('name')->all());
        $this->get('/infravo/application-logs')->assertOk()
            ->assertDontSee('laravel-secret.log')->assertDontSee('untracked.log')
            ->assertDontSee('laravel-2026-10-07.log');
    }

    public function test_a_configured_channel_cannot_escape_the_allowed_directory(): void
    {
        $disk = $this->fakeLogDirectory();
        $disk->put('outside/laravel.log', 'Nicht freigegebener Testinhalt');
        config(['logging.channels.single.path' => $disk->path('outside/laravel.log')]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        $this->get('/infravo/application-logs')->assertOk()->assertSee('No log files found');
        Livewire::test(LogsExplorer::class)
            ->call('downloadFile', hash('sha256', $disk->path('outside/laravel.log')))
            ->assertNoFileDownloaded();
    }

    public function test_cached_identifiers_are_rechecked_after_a_file_is_replaced_by_an_external_symlink(): void
    {
        $disk = $this->fakeLogDirectory();
        $disk->put('application/laravel.log', 'Erlaubter Testinhalt');
        $disk->put('outside/laravel.log', 'Nicht freigegebener Testinhalt');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $repository = FilamentLogsExplorerPlugin::get()->makeChannelRepository();
        $id = $repository->files()->sole()->id();
        $disk->delete('application/laravel.log');
        symlink($disk->path('outside/laravel.log'), $disk->path('application/laravel.log'));

        $this->assertNull($repository->find($id));
        Livewire::test(LogsExplorer::class)->call('downloadFile', $id)->assertNoFileDownloaded();
    }

    public static function nonAdministratorRoles(): array
    {
        return ['panel user' => ['panel_user'], 'no panel role' => [null]];
    }

    public static function serverActions(): array
    {
        return [
            'refresh' => ['refreshLogs', []],
            'download' => ['downloadFile', ['unknown']],
            'previous file' => ['previousFileId', ['unknown']],
            'next file' => ['nextFileId', ['unknown']],
            'viewer' => ['mountAction', ['viewLog', ['file' => 'unknown']]],
            'delete' => ['mountAction', ['deleteLog', ['file' => 'unknown']]],
        ];
    }

    public static function forgedIdentifiers(): array
    {
        return ['raw path' => ['raw path'], 'traversal' => ['traversal'], 'opaque id' => ['opaque id']];
    }

    private function fakeLogDirectory(): FilesystemAdapter
    {
        $disk = Storage::fake('logs-explorer');
        $disk->makeDirectory('application');
        config([
            'logging.default' => 'null',
            'logging.channels.single.path' => $disk->path('application/laravel.log'),
            'logging.channels.daily.path' => $disk->path('application/laravel.log'),
        ]);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        FilamentLogsExplorerPlugin::get()->logDirectory($disk->path('application'));

        return $disk;
    }
}
