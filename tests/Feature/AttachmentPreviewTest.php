<?php

namespace Tests\Feature;

use App\DomainAttachments;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\BudgetExpenses\Pages\ViewBudgetExpense;
use App\Filament\Resources\Contracts\Pages\ViewContract;
use App\Models\Asset;
use App\Models\BudgetExpense;
use App\Models\Contract;
use App\Models\Role;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class AttachmentPreviewTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('attachmentOwners')]
    public function test_each_owner_renders_file_rows_and_serves_private_pdf_preview_and_direct_download(string $model, string $pageClass, string $type): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $owner = $model::factory()->create();
        $file = UploadedFile::fake()->createWithContent('Vertragsunterlagen.pdf', "%PDF-1.4\nPrivate fixture\n%%EOF");
        $media = DomainAttachments::upload($owner, $file);
        $count = Activity::count();
        $downloadUrl = route('infravo.attachments.file', ['ownerType' => $type, 'owner' => $owner->id, 'media' => $media->id]);
        $previewUrl = route('infravo.attachments.preview', ['ownerType' => $type, 'owner' => $owner->id, 'media' => $media->id]);

        Livewire::test($pageClass, ['record' => $owner->id])->assertOk()
            ->assertSee('Vertragsunterlagen.pdf')->assertSee($downloadUrl, false)
            ->mountAction(TestAction::make('previewAttachment')->schemaComponent('attachments', 'infolist')->arguments(['media_id' => $media->id]))
            ->assertMountedActionModalSee(['PDF preview: Vertragsunterlagen.pdf', $downloadUrl])
            ->assertMountedActionModalSee('<canvas', false);
        $preview = $this->get($previewUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Content-Disposition', 'inline; filename=Vertragsunterlagen.pdf');
        $this->assertSame("%PDF-1.4\nPrivate fixture\n%%EOF", file_get_contents($preview->baseResponse->getFile()->getPathname()));
        $this->get($downloadUrl)->assertOk()->assertDownload('Vertragsunterlagen.pdf')
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('Cache-Control', 'no-store, private');

        $this->assertDatabaseCount('activity_log', $count);
        Storage::disk(DomainAttachments::DISK)->assertExists($media->getPathRelativeToRoot());
    }

    public static function attachmentOwners(): array
    {
        return [
            'contract' => [Contract::class, ViewContract::class, 'contract'],
            'asset' => [Asset::class, ViewAsset::class, 'asset'],
            'expense' => [BudgetExpense::class, ViewBudgetExpense::class, 'budget-expense'],
        ];
    }

    #[DataProvider('images')]
    public function test_verified_image_mime_selects_the_image_icon_and_modal_even_with_a_pdf_display_name(string $extension, string $mime): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $owner = Contract::factory()->create();
        $media = DomainAttachments::upload($owner, UploadedFile::fake()->image('aufnahme.'.$extension, 120, 80));
        $media->forceFill(['name' => 'aufnahme.pdf'])->save();

        Livewire::test(ViewContract::class, ['record' => $owner->id])->assertSee('Image:')
            ->mountAction(TestAction::make('previewAttachment')->schemaComponent('attachments', 'infolist')->arguments(['media_id' => $media->id]))
            ->assertMountedActionModalSee('<img', false)->assertMountedActionModalDontSee('<iframe', false);
        $this->get(DomainAttachments::url($owner, $media, preview: true))->assertOk()->assertHeader('Content-Type', $mime)
            ->assertHeader('Content-Disposition', 'inline; filename=aufnahme.pdf');
    }

    public static function images(): array
    {
        return ['png' => ['png', 'image/png'], 'jpeg' => ['jpg', 'image/jpeg']];
    }

    public function test_rendered_preview_buttons_send_their_own_media_id_and_open_different_files_in_sequence(): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $owner = Contract::factory()->create();
        $pdf = DomainAttachments::upload($owner, $this->pdf());
        $image = DomainAttachments::upload($owner, UploadedFile::fake()->image('bild.png'));
        $page = Livewire::test(ViewContract::class, ['record' => $owner->id]);
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $handlers = (new DOMXPath($document))->query('//button[starts-with(@aria-label, "Preview:")]/@*[name()="wire:click"]');
        $this->assertCount(2, $handlers);
        $mediaIds = [$pdf->id, $image->id];
        $names = ['unterlagen.pdf', 'bild.png'];

        foreach ($handlers as $index => $handler) {
            $this->assertSame(1, preg_match("/mountAction\('previewAttachment', JSON.parse\('(.*?)'\),/", $handler->value, $matches));
            $arguments = json_decode(str_replace('\u0022', '"', $matches[1]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($mediaIds[$index], $arguments['media_id']);
            $page->mountAction(TestAction::make('previewAttachment')->schemaComponent('attachments', 'infolist')->arguments($arguments))
                ->assertMountedActionModalSee($names[$index])->unmountAction();
        }
    }

    #[DataProvider('unsupportedTypes')]
    public function test_unsupported_files_have_only_download_and_cannot_be_served_inline(string $mime, string $content): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $owner = Contract::factory()->create();
        $media = DomainAttachments::upload($owner, $this->pdf());
        $media->forceFill(['mime_type' => $mime])->save();
        Storage::disk(DomainAttachments::DISK)->put($media->getPathRelativeToRoot(), $content);

        Livewire::test(ViewContract::class, ['record' => $owner->id])->assertSee('File:')
            ->assertDontSee('Preview: unterlagen.pdf')->assertSee('Download: unterlagen.pdf');
        $this->get(DomainAttachments::url($owner, $media, preview: true))->assertUnsupportedMediaType();
        $this->get(DomainAttachments::url($owner, $media))->assertOk()->assertDownload('unterlagen.pdf')
            ->assertHeader('Content-Type', 'application/octet-stream')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public static function unsupportedTypes(): array
    {
        return [
            'svg' => ['image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'],
            'html' => ['text/html', '<html><script>alert(1)</script></html>'],
            'unknown' => ['application/octet-stream', 'Unknown file content'],
        ];
    }

    #[DataProvider('fileRoutes')]
    public function test_guests_are_redirected_and_record_read_permission_is_rechecked_for_every_file_request(string $route): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $owner = Asset::factory()->create();
        $media = DomainAttachments::upload($owner, $this->pdf());
        $url = route($route, ['ownerType' => 'asset', 'owner' => $owner->id, 'media' => $media->id]);
        auth()->logout();
        $this->get($url)->assertRedirect('/infravo/login');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);
        $this->get($url)->assertForbidden();
        foreach (['ViewAny:Asset', 'View:Asset'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->get($url)->assertOk();
        $user->revokePermissionTo('View:Asset');

        $this->get($url)->assertForbidden();
        $this->assertModelExists($media);
    }

    #[DataProvider('fileRoutes')]
    public function test_foreign_media_and_forged_owner_types_return_404(string $route): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $first = Asset::factory()->create();
        $second = Asset::factory()->create();
        $contract = Contract::factory()->create();
        $media = DomainAttachments::upload($second, $this->pdf());

        $this->get(route($route, ['ownerType' => 'asset', 'owner' => $first->id, 'media' => $media->id]))->assertNotFound();
        $this->get(route($route, ['ownerType' => 'contract', 'owner' => $contract->id, 'media' => $media->id]))->assertNotFound();
        $this->get(route($route, ['ownerType' => 'user', 'owner' => $first->id, 'media' => $media->id]))->assertNotFound();
    }

    #[DataProvider('fileRoutes')]
    public function test_missing_or_deleted_files_and_deleted_owners_return_404(string $route): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $owner = Asset::factory()->create();
        $media = DomainAttachments::upload($owner, $this->pdf());
        $url = route($route, ['ownerType' => 'asset', 'owner' => $owner->id, 'media' => $media->id]);
        Storage::disk(DomainAttachments::DISK)->delete($media->getPathRelativeToRoot());

        $this->get($url)->assertNotFound();
        $media->delete();
        $this->get($url)->assertNotFound();
        $owner->delete();
        $this->get($url)->assertNotFound();
    }

    public static function fileRoutes(): array
    {
        return ['download' => ['infravo.attachments.file'], 'preview' => ['infravo.attachments.preview']];
    }

    public function test_inline_response_rejects_a_mime_mismatch_and_an_external_symlink(): void
    {
        Storage::fake(DomainAttachments::DISK);
        Storage::fake('attachment-preview-outside');
        $this->admin();
        $owner = Asset::factory()->create();
        $media = DomainAttachments::upload($owner, $this->pdf());
        $media->forceFill(['mime_type' => 'image/png'])->save();
        $this->get(DomainAttachments::url($owner, $media, preview: true))->assertUnsupportedMediaType();
        $path = $media->getPath();
        Storage::disk('attachment-preview-outside')->put('outside.pdf', "%PDF-1.4\nOutside\n%%EOF");
        unlink($path);
        symlink(Storage::disk('attachment-preview-outside')->path('outside.pdf'), $path);

        $this->get(DomainAttachments::url($owner, $media, preview: true))->assertNotFound();
        $this->get(DomainAttachments::url($owner, $media))->assertNotFound();
        unlink($path);
        Storage::disk('attachment-preview-outside')->assertExists('outside.pdf');
    }

    public function test_preview_action_rejects_a_foreign_media_argument_and_revoked_record_read_rights(): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $first = Asset::factory()->create();
        $second = Asset::factory()->create();
        $media = DomainAttachments::upload($second, $this->pdf());
        Livewire::test(ViewAsset::class, ['record' => $first->id])
            ->mountAction(TestAction::make('previewAttachment')->schemaComponent('attachments', 'infolist')->arguments(['media_id' => $media->id]))->assertNotFound();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Asset', 'View:Asset'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
        $page = Livewire::test(ViewAsset::class, ['record' => $second->id]);
        $user->revokePermissionTo('View:Asset');

        $page->mountAction(TestAction::make('previewAttachment')->schemaComponent('attachments', 'infolist')->arguments(['media_id' => $media->id]))->assertForbidden();
    }

    public function test_names_are_escaped_and_unicode_download_names_are_preserved(): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $owner = Contract::factory()->create();
        $media = DomainAttachments::upload($owner, $this->pdf());
        $name = '<img src=x onerror=alert(1)>.pdf';
        $media->forceFill(['name' => $name])->save();
        Livewire::test(ViewContract::class, ['record' => $owner->id])->assertSee($name)->assertDontSee($name, false);
        $media->forceFill(['name' => 'Kündigung – Übersicht.pdf'])->save();

        $response = $this->get(DomainAttachments::url($owner, $media))->assertOk();

        $this->assertStringContainsString("filename*=utf-8''K%C3%BCndigung%20%E2%80%93%20%C3%9Cbersicht.pdf", $response->headers->get('Content-Disposition'));
    }

    public function test_uploading_and_deleting_refreshes_the_rows_on_the_existing_detail_page(): void
    {
        Storage::fake(DomainAttachments::DISK);
        $this->admin();
        $owner = Contract::factory()->create();
        $page = Livewire::test(ViewContract::class, ['record' => $owner->id])->assertSee('No attachments');

        $page->mountAction('uploadAttachment')->fillForm(['file' => $this->pdf()])->callMountedAction()->assertHasNoFormErrors()->assertSee('unterlagen.pdf');
        $media = $owner->media()->sole();
        $page->mountAction('deleteAttachment')->fillForm(['media_id' => $media->id])->callMountedAction()->assertHasNoFormErrors()
            ->assertSee('No attachments')->assertDontSee('Download: unterlagen.pdf');

        $this->assertModelMissing($media);
        Storage::disk(DomainAttachments::DISK)->assertMissing($media->getPathRelativeToRoot());
    }

    private function admin(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('unterlagen.pdf', "%PDF-1.4\nPrivate fixture\n%%EOF");
    }
}
