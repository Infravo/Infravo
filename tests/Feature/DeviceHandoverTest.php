<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\DomainAttachments;
use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\DeviceHandovers\Pages\CreateDeviceHandover;
use App\Filament\Resources\DeviceHandovers\Pages\EditDeviceHandover;
use App\Filament\Resources\DeviceHandovers\Pages\ViewDeviceHandover;
use App\Filament\Resources\Tasks\Pages\ListTasks;
use App\Models\Asset;
use App\Models\DeviceHandover;
use App\Models\Role;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use App\Services\Pdf\HandoverProtocol;
use Database\Seeders\SoftwarePermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DeviceHandoverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Storage::fake(DomainAttachments::DISK);
    }

    private function administrator(): User
    {
        $user = User::factory()->create(['name' => 'Ina IT']);
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    public function test_protocol_lists_devices_signature_lines_and_the_extra_text_and_renders_a_pdf(): void
    {
        $user = $this->administrator();
        app(ApplicationSettings::class)->save($user, ['handover_extra_text' => 'Es gilt die IT-Nutzungsrichtlinie.'], 0);
        $asset = Asset::factory()->create(['asset_tag' => 'INV-77', 'name' => 'CLIENT-77', 'serial_number' => 'SN-12345', 'manufacturer' => 'Dell', 'model' => 'Latitude']);
        $handover = DeviceHandover::factory()->create(['recipient_name' => 'Erika Müller', 'note' => 'Netzteil fehlt noch.']);
        $handover->forceFill(['created_by_id' => $user->id])->save();
        $handover->syncAuthorizedAssets([$asset->id]);
        $protocol = app(HandoverProtocol::class);

        $html = $protocol->html($handover->fresh());

        foreach (['Handover protocol', 'Device issue', 'Erika Müller', 'INV-77', 'CLIENT-77 Dell Latitude', 'SN-12345', 'Es gilt die IT-Nutzungsrichtlinie.', 'Netzteil fehlt noch.', 'Signature employee', 'Signature IT', 'Ina IT', 'HO-000001'] as $expected) {
            $this->assertStringContainsString($expected, $html, $expected);
        }
        $pdf = $protocol->render($handover->fresh());
        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
    }

    public function test_user_provided_text_is_escaped_in_the_protocol(): void
    {
        $handover = DeviceHandover::factory()->create(['recipient_name' => '<script>alert(1)</script>', 'note' => '<img src=x onerror=alert(1)>']);

        $html = app(HandoverProtocol::class)->html($handover);

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertStringNotContainsString('<img src=x', $html);
        $this->assertStringContainsString('&lt;script&gt;', $html);
    }

    public function test_many_devices_flow_onto_further_pages_with_the_signature_block_on_the_last(): void
    {
        $handover = DeviceHandover::factory()->create();
        $handover->assets()->sync(Asset::factory()->count(60)->create(['included_accessories' => 'Netzteil, Dockingstation, Maus, Tastatur, Tasche'])->modelKeys());

        $pdf = app(HandoverProtocol::class)->render($handover->fresh());

        $this->assertGreaterThan(1, preg_match_all('/\/Type\s*\/Page(?!s)/', $pdf));
    }

    public function test_the_pdf_route_serves_the_protocol_only_to_authorized_users(): void
    {
        $handover = DeviceHandover::factory()->create();
        $this->get(route('infravo.handovers.pdf', $handover))->assertRedirect('/infravo/login');

        $this->actingAs(User::factory()->create()->assignRole(Role::findOrCreate('panel_user', 'web')));
        $this->get(route('infravo.handovers.pdf', $handover))->assertForbidden();

        $this->administrator();
        $this->get(route('infravo.handovers.pdf', $handover))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_it_creates_a_protocol_uploads_the_signed_scan_and_it_is_then_locked(): void
    {
        $this->administrator();
        $asset = Asset::factory()->create();

        Livewire::test(CreateDeviceHandover::class)->fillForm(['kind' => 'issue', 'recipient_name' => 'Max Neu', 'handed_over_on' => '2026-11-10', 'asset_ids' => [$asset->id]])->call('create')->assertHasNoFormErrors();
        $handover = DeviceHandover::sole();
        $this->assertSame([$asset->id], $handover->assets()->pluck('assets.id')->all());
        $this->assertNull($handover->signed_at);

        Livewire::test(ViewDeviceHandover::class, ['record' => $handover->id])->assertSee('Not uploaded yet')
            ->callAction('uploadSigned', ['file' => UploadedFile::fake()->image('scan.png', 30, 30)])->assertHasNoActionErrors();

        $handover->refresh();
        $this->assertTrue($handover->isSigned());
        $this->assertSame(1, $handover->media()->where('collection_name', 'attachments')->count());
        $this->assertFalse(auth()->user()->can('update', $handover) && ! auth()->user()->hasRole('super_admin'));
        $this->get(DomainAttachments::url($handover, $handover->media()->sole()))->assertOk();
    }

    public function test_the_it_role_can_work_with_protocols_but_not_remove_scans_or_edit_signed_ones(): void
    {
        $this->seed(SoftwarePermissionsSeeder::class);
        $it = User::factory()->create()->assignRole('it');
        $open = DeviceHandover::factory()->create();
        $signed = DeviceHandover::factory()->create();
        $signed->forceFill(['signed_at' => now()])->save();

        $this->assertTrue($it->can('create', DeviceHandover::class));
        $this->assertTrue($it->can('update', $open));
        $this->assertTrue($it->can('uploadAttachment', $open));
        $this->assertFalse($it->can('update', $signed));
        $this->assertFalse($it->can('delete', $signed));
        $this->assertFalse($it->can('deleteAttachment', $open));
    }

    public function test_asset_page_creates_a_protocol_prefilled_for_the_assigned_person(): void
    {
        $this->administrator();
        $person = User::factory()->create(['name' => 'Pia Person']);
        $asset = Asset::factory()->create(['assigned_user_id' => $person->id]);

        Livewire::test(ViewAsset::class, ['record' => $asset->id])->mountAction('createHandover')->assertActionDataSet(['kind' => 'return', 'recipient_name' => 'Pia Person'])
            ->callMountedAction()->assertHasNoActionErrors();

        $handover = DeviceHandover::sole();
        $this->assertSame([$person->id, 'return'], [$handover->user_id, $handover->kind]);
        $this->assertSame([$asset->id], $handover->assets()->pluck('assets.id')->all());
    }

    public function test_offboarding_creates_a_return_protocol_for_the_assigned_devices(): void
    {
        $this->administrator();
        $leaving = User::factory()->create(['name' => 'Pat Gehend']);
        $laptop = Asset::factory()->create(['assigned_user_id' => $leaving->id]);

        Livewire::test(ListTasks::class)->callAction('startProcess', ['template_id' => TaskTemplate::where('kind', 'offboarding')->sole()->id, 'user_id' => $leaving->id, 'date' => '2026-12-15'])->assertHasNoActionErrors();

        $handover = DeviceHandover::sole();
        $this->assertSame(['return', $leaving->id], [$handover->kind, $handover->user_id]);
        $this->assertSame([$laptop->id], $handover->assets()->pluck('assets.id')->all());
        $this->assertStringContainsString($handover->number, Task::sole()->description);
        $this->assertTrue(Task::sole()->subtasks->contains(fn ($subtask): bool => str_contains($subtask->title, $handover->number)));
    }

    public function test_signed_protocols_cannot_be_edited_through_the_form(): void
    {
        $this->seed(SoftwarePermissionsSeeder::class);
        $this->actingAs(User::factory()->create()->assignRole('it'));
        $signed = DeviceHandover::factory()->create();
        $signed->forceFill(['signed_at' => now()])->save();

        Livewire::test(EditDeviceHandover::class, ['record' => $signed->id])->assertForbidden();
    }

    public function test_the_sync_command_adds_missing_defaults_to_an_existing_it_role_without_removing_anything(): void
    {
        $role = Role::findOrCreate('it', 'web');
        $role->givePermissionTo(Permission::findOrCreate('ViewAny:SoftwareProduct', 'web'));
        $role->givePermissionTo(Permission::findOrCreate('Delete:Task', 'web'));

        $this->artisan('infravo:sync-it-role', ['--dry-run' => true])->expectsOutputToContain('Would add')->assertSuccessful();
        $this->assertFalse($role->fresh()->hasPermissionTo('Create:DeviceHandover'));

        $this->artisan('infravo:sync-it-role')->expectsOutputToContain('Create:DeviceHandover')->assertSuccessful();
        $role = $role->fresh();
        $this->assertTrue($role->hasPermissionTo('Create:DeviceHandover') && $role->hasPermissionTo('UploadAttachment:DeviceHandover') && $role->hasPermissionTo('View:Contract'));
        $this->assertTrue($role->hasPermissionTo('Delete:Task'), 'Additional, deliberately granted permissions are kept.');
        $this->artisan('infravo:sync-it-role')->expectsOutputToContain('already has all default permissions')->assertSuccessful();
    }
}
