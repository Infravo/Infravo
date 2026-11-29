<?php

namespace Tests\Feature;

use App\Filament\FileExplorer;
use App\Models\Role;
use App\Models\User;
use App\OperationsFileStorage;
use Ardavan\FilamentFileExplorer\Support\FileExplorerManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\TestCase;
use ZipArchive;

class FileExplorerIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_and_panel_users_cannot_open_file_management_or_create_its_root(): void
    {
        $this->get('/infravo/file-manager')->assertRedirect('/infravo/login');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $this->actingAs($user)->get('/infravo/file-manager')->assertForbidden();

        $this->assertDatabaseCount('file_explorer_folders', 0);
        $this->assertDatabaseCount('media', 0);
    }

    public function test_administrator_can_open_the_native_explorer_with_one_empty_technical_root(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($user)->get('/infravo/file-manager')->assertOk()
            ->assertSee('Operating files')->assertSee('fe-finder', false)
            ->assertSee('/css/ardavan/filament-file-explorer/filament-file-explorer.css', false)
            ->assertSee('/js/ardavan/filament-file-explorer/filament-file-explorer.js', false);
        $this->get('/infravo/file-manager')->assertOk();

        $this->assertDatabaseCount('file_explorer_folders', 1);
        $this->assertDatabaseHas('file_explorer_folders', ['parent_id' => null, 'disk' => OperationsFileStorage::DISK]);
        $this->assertDatabaseCount('media', 0);
        $this->assertDatabaseCount('subnets', 0);
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    #[DataProvider('componentAliases')]
    public function test_both_native_component_aliases_refuse_panel_users(string $alias): void
    {
        $root = OperationsFileStorage::root();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);

        Livewire::test($alias, ['scopeKey' => OperationsFileStorage::SCOPE, 'rootFolderId' => $root->id])->assertForbidden();
    }

    #[DataProvider('invalidContexts')]
    public function test_administrator_cannot_mount_a_different_scope_or_root(string $scope, bool $useForeignRoot): void
    {
        $root = OperationsFileStorage::root();
        $foreign = app(FileExplorerManager::class)->createRoot('Anderer Bereich');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        Livewire::test(FileExplorer::class, [
            'scopeKey' => $scope, 'rootFolderId' => $useForeignRoot ? $foreign->id : $root->id,
        ])->assertForbidden();
    }

    public function test_root_identifier_cannot_be_changed_in_a_livewire_request(): void
    {
        $root = OperationsFileStorage::root();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $component = Livewire::test(FileExplorer::class, [
            'scopeKey' => OperationsFileStorage::SCOPE, 'rootFolderId' => $root->id,
        ])->assertOk();

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $component->set('rootFolderId', 99999);
    }

    public function test_revoked_admin_role_is_checked_before_the_next_action(): void
    {
        $root = OperationsFileStorage::root();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $component = Livewire::test(FileExplorer::class, [
            'scopeKey' => OperationsFileStorage::SCOPE, 'rootFolderId' => $root->id,
        ])->assertOk();
        $user->removeRole('super_admin');
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $component->call('loadFolders')->assertForbidden();
        $this->assertDatabaseCount('file_explorer_folders', 1);
    }

    public function test_native_upload_download_and_delete_use_private_storage(): void
    {
        Storage::fake(OperationsFileStorage::DISK, ['visibility' => config('filesystems.disks.operations-files.visibility')]);
        Storage::fake('local');
        $root = OperationsFileStorage::root();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $component = Livewire::test(FileExplorer::class, [
            'scopeKey' => OperationsFileStorage::SCOPE, 'rootFolderId' => $root->id,
        ]);

        $component->set('files', [UploadedFile::fake()->createWithContent('Pruefung.txt', 'Technische Dateipruefung')])->assertHasNoErrors();
        $media = Media::query()->sole();
        $path = $media->getPathRelativeToRoot();
        $this->assertSame(OperationsFileStorage::DISK, $media->disk);
        Storage::disk(OperationsFileStorage::DISK)->assertExists($path);
        $this->assertSame('private', Storage::disk(OperationsFileStorage::DISK)->getVisibility($path));
        $response = $this->get(route('filament-file-explorer.media.show', [
            'scopeKey' => OperationsFileStorage::SCOPE, 'media' => $media, 'download' => 1,
        ]))->assertOk();
        $this->assertSame('Technische Dateipruefung', $response->streamedContent());
        $this->assertStringContainsString('attachment;', $response->headers->get('Content-Disposition'));
        $this->get('/storage/'.$path)->assertForbidden();

        $component->call('deleteSelected', [], [$media->id])->assertHasNoErrors();
        $this->assertDatabaseCount('media', 0);
        Storage::disk(OperationsFileStorage::DISK)->assertMissing($path);
    }

    #[DataProvider('downloadRoutes')]
    public function test_downloads_require_authentication_and_admin_role(string $route): void
    {
        Storage::fake(OperationsFileStorage::DISK);
        $root = OperationsFileStorage::root();
        $media = $root->addMedia(UploadedFile::fake()->createWithContent('pruefung.txt', 'Privater Testinhalt'))
            ->toMediaCollection(config('filament-file-explorer.collection'));
        $url = route('filament-file-explorer.media.'.$route, [
            'scopeKey' => OperationsFileStorage::SCOPE, 'media' => $media, 'folder' => $root, 'root' => $root->id,
        ]);

        $this->get($url)->assertRedirect('/infravo/login');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user)->get($url)->assertForbidden();
        Storage::disk(OperationsFileStorage::DISK)->assertExists($media->getPathRelativeToRoot());
    }

    #[DataProvider('zipRoutes')]
    public function test_administrator_can_download_native_zip_archives(string $route): void
    {
        Storage::fake(OperationsFileStorage::DISK);
        $root = OperationsFileStorage::root();
        $media = $root->addMedia(UploadedFile::fake()->createWithContent('pruefung.txt', 'Privater Testinhalt'))
            ->toMediaCollection(config('filament-file-explorer.collection'));
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $response = $this->actingAs($user)->get(route('filament-file-explorer.media.'.$route, [
            'scopeKey' => OperationsFileStorage::SCOPE, 'media' => $media, 'folder' => $root, 'root' => $root->id,
        ]))->assertOk()->assertHeader('Content-Type', 'application/zip');

        $disk = Storage::disk(OperationsFileStorage::DISK);
        $disk->put('archive.zip', $response->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($disk->path('archive.zip')));
        try {
            $this->assertSame(1, $zip->numFiles);
            $this->assertSame('Privater Testinhalt', $zip->getFromIndex(0));
        } finally {
            $zip->close();
            $disk->delete('archive.zip');
        }
    }

    #[DataProvider('foreignMediaStates')]
    public function test_download_refuses_media_from_other_models_disks_collections_and_roots(array $attributes): void
    {
        Storage::fake(OperationsFileStorage::DISK);
        Storage::fake('public');
        $root = OperationsFileStorage::root();
        $media = $root->addMedia(UploadedFile::fake()->createWithContent('pruefung.txt', 'Privater Testinhalt'))
            ->toMediaCollection(config('filament-file-explorer.collection'));
        if ($attributes === []) {
            $foreign = app(FileExplorerManager::class)->createRoot('Anderer Bereich');
            $attributes = ['model_id' => $foreign->id];
        }
        $media->forceFill($attributes)->save();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($user)->get(route('filament-file-explorer.media.show', [
            'scopeKey' => OperationsFileStorage::SCOPE, 'media' => $media,
        ]))->assertForbidden();
    }

    #[DataProvider('foreignMediaActions')]
    public function test_actions_refuse_a_foreign_model_even_when_its_id_matches_the_root(string $action): void
    {
        Storage::fake(OperationsFileStorage::DISK);
        $root = OperationsFileStorage::root();
        $media = $root->addMedia(UploadedFile::fake()->createWithContent('pruefung.txt', 'Privater Testinhalt'))
            ->toMediaCollection(config('filament-file-explorer.collection'));
        $media->forceFill(['model_type' => User::class])->save();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        $component = Livewire::test(FileExplorer::class, [
            'scopeKey' => OperationsFileStorage::SCOPE, 'rootFolderId' => $root->id,
        ]);

        if (in_array($action, ['showInfo', 'startRename'], true)) {
            $component->call($action, 'file', $media->id)->assertForbidden();
        } elseif ($action === 'deleteSelected') {
            $component->call($action, [], [$media->id])->assertForbidden();
        } else {
            $component->call($action, $root->id, [], [$media->id])->assertForbidden();
        }
        $this->assertDatabaseHas('media', ['id' => $media->id, 'model_type' => User::class]);
        Storage::disk(OperationsFileStorage::DISK)->assertExists($media->getPathRelativeToRoot());
    }

    public function test_root_cannot_be_deleted_and_other_folders_cannot_be_opened_or_used_for_upload(): void
    {
        $root = OperationsFileStorage::root();
        $foreign = app(FileExplorerManager::class)->createRoot('Anderer Bereich');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        Livewire::test(FileExplorer::class, [
            'scopeKey' => OperationsFileStorage::SCOPE, 'rootFolderId' => $root->id,
        ])->call('deleteSelected', [$root->id], [])->assertOk();
        $this->assertDatabaseHas('file_explorer_folders', ['id' => $root->id]);
        foreach (['navigateToFolder', 'prepareUploadToFolder'] as $action) {
            Livewire::test(FileExplorer::class, [
                'scopeKey' => OperationsFileStorage::SCOPE, 'rootFolderId' => $root->id,
            ])->call($action, $foreign->id)->assertForbidden();
        }
    }

    public static function componentAliases(): array
    {
        return [['filament-file-explorer::file-explorer'], ['filament-file-explorer.file-explorer']];
    }

    public static function invalidContexts(): array
    {
        return ['different scope' => ['foreign', false], 'different root' => [OperationsFileStorage::SCOPE, true]];
    }

    public static function downloadRoutes(): array
    {
        return [['show'], ['zip-media'], ['zip-folder']];
    }

    public static function zipRoutes(): array
    {
        return [['zip-media'], ['zip-folder']];
    }

    public static function foreignMediaStates(): array
    {
        return [
            'different model' => [['model_type' => User::class]],
            'different disk' => [['disk' => 'public']],
            'different collection' => [['collection_name' => 'other']],
            'different root' => [[]],
        ];
    }

    public static function foreignMediaActions(): array
    {
        return [['showInfo'], ['startRename'], ['moveItemsToFolder'], ['copyItemsToFolder'], ['deleteSelected']];
    }
}
