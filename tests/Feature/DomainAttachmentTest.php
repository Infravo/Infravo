<?php

namespace Tests\Feature;

use App\DomainAttachments;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\Contracts\Pages\ViewContract;
use App\Models\Asset;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DomainAttachmentTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $u = User::factory()->create();
        $u->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($u);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $u;
    }

    private function file(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('test.pdf', "%PDF-1.4\nTest fixture\n%%EOF");
    }

    public function test_private_attachment_is_owned_and_downloadable_only_with_record_read_permission(): void
    {
        Storage::fake('domain-attachments');
        $this->admin();
        $asset = Asset::factory()->create();
        $media = DomainAttachments::upload($asset, $this->file());
        $this->assertSame('domain-attachments', $media->disk);
        $this->assertSame('domain-attachments', $media->conversions_disk);
        $this->get('/infravo/attachments/'.$media->id)->assertOk()->assertDownload($media->file_name)->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user)->get('/infravo/attachments/'.$media->id)->assertForbidden();
        foreach (['ViewAny:Asset', 'View:Asset'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->get('/infravo/attachments/'.$media->id)->assertOk();
        $user->revokePermissionTo('View:Asset');
        $this->get('/infravo/attachments/'.$media->id)->assertForbidden();
        Storage::disk('domain-attachments')->assertExists($media->getPathRelativeToRoot());
    }

    public function test_guest_is_redirected_to_login_for_private_downloads(): void
    {
        $this->get('/infravo/attachments/999999')->assertRedirect('/infravo/login');
    }

    #[DataProvider('protectedOwners')]
    public function test_blocked_owner_deletion_preserves_its_private_attachment(string $model): void
    {
        Storage::fake('domain-attachments');
        $this->admin();
        $owner = $model::factory()->create();
        $media = DomainAttachments::upload($owner, $this->file());
        $dependency = $owner instanceof Asset ? Contract::factory()->for($owner)->create() : BudgetLine::factory()->for($owner)->create();
        try {
            $owner->delete();
            $this->fail('Owner with dependencies deleted');
        } catch (ValidationException) {
            $this->assertModelExists($owner);
            $this->assertModelExists($media);
        }
        Storage::disk('domain-attachments')->assertExists($media->getPathRelativeToRoot());
        $this->get('/infravo/attachments/'.$media->id)->assertOk()->assertDownload($media->file_name);
        $dependency->delete();
        $owner->delete();
        $this->assertModelMissing($media);
        Storage::disk('domain-attachments')->assertMissing($media->getPathRelativeToRoot());
    }

    public static function protectedOwners(): array
    {
        return [[Asset::class], [Contract::class]];
    }

    public function test_invalid_mime_and_extension_are_rejected_without_a_media_record(): void
    {
        Storage::fake('domain-attachments');
        $this->admin();
        $asset = Asset::factory()->create();
        try {
            DomainAttachments::upload($asset, UploadedFile::fake()->createWithContent('evil.png', '<?php echo 1;'));
            $this->fail('Invalid file accepted');
        } catch (ValidationException) {
            $this->assertDatabaseCount('media', 0);
        }
        Storage::disk('domain-attachments')->assertDirectoryEmpty('/');
    }

    public function test_cross_record_delete_cannot_remove_an_attachment_of_another_asset(): void
    {
        Storage::fake('domain-attachments');
        $this->admin();
        $first = Asset::factory()->create();
        $second = Asset::factory()->create();
        $media = DomainAttachments::upload($second, $this->file());
        try {
            DomainAttachments::remove($first, $media->id);
            $this->fail('Foreign media deleted');
        } catch (ModelNotFoundException) {
            $this->assertModelExists($media);
        }
        Storage::disk('domain-attachments')->assertExists($media->getPathRelativeToRoot());
    }

    public function test_symlink_to_an_external_file_and_wrong_disk_are_refused(): void
    {
        Storage::fake('domain-attachments');
        Storage::fake('attachment-outside');
        $this->admin();
        $asset = Asset::factory()->create();
        $media = DomainAttachments::upload($asset, $this->file());
        Storage::disk('attachment-outside')->put('outside.pdf', 'Outside fixture');
        $path = $media->getPath();
        unlink($path);
        symlink(Storage::disk('attachment-outside')->path('outside.pdf'), $path);
        $this->get('/infravo/attachments/'.$media->id)->assertNotFound();
        $media->forceFill(['disk' => 'operations-files'])->save();
        $this->get('/infravo/attachments/'.$media->id)->assertNotFound();
        Storage::disk('attachment-outside')->assertExists('outside.pdf');
        unlink($path);
    }

    public function test_native_upload_and_download_actions_use_owned_private_media(): void
    {
        Storage::fake('domain-attachments');
        $this->admin();
        $contract = Contract::factory()->create();
        $page = Livewire::test(ViewContract::class, ['record' => $contract->id]);
        $page->mountAction('uploadAttachment')->fillForm(['file' => $this->file()])->callMountedAction()->assertHasNoFormErrors();
        $media = $contract->media()->sole();
        $page->mountAction('downloadAttachment')->fillForm(['media_id' => $media->id])->callMountedAction()->assertFileDownloaded($media->file_name);
        Storage::disk('domain-attachments')->assertExists($media->getPathRelativeToRoot());
    }

    public function test_forged_upload_and_delete_actions_require_separate_write_permissions(): void
    {
        Storage::fake('domain-attachments');
        $this->admin();
        $asset = Asset::factory()->create();
        $media = DomainAttachments::upload($asset, $this->file());
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Asset', 'View:Asset', 'Update:Asset'] as $name) {
            $user->givePermissionTo(Permission::findOrCreate($name, 'web'));
        }
        $this->actingAs($user);
        Livewire::test(ViewAsset::class, ['record' => $asset->id])->mountAction('uploadAttachment')->assertActionNotMounted('uploadAttachment')->mountAction('deleteAttachment')->assertActionNotMounted('deleteAttachment');
        $this->assertModelExists($media);
        Storage::disk('domain-attachments')->assertExists($media->getPathRelativeToRoot());
    }
}
