<?php

namespace Tests\Feature;

use App\Filament\Imports\AssetImporter;
use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Assets\Pages\EditAsset;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\DeviceTypes\Pages\ManageDeviceTypes;
use App\Filament\Resources\Subnets\Pages\CreateSubnet;
use App\Filament\Resources\Subnets\Pages\EditSubnet;
use App\Models\Asset;
use App\Models\DeviceType;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DeviceTypeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    public function test_admin_can_create_rename_and_delete_an_unused_device_type(): void
    {
        $this->loginAdministrator();
        Livewire::test(ManageDeviceTypes::class)->callAction('create', data: ['name' => 'Accesspoint'])
            ->assertHasNoActionErrors();
        $type = DeviceType::query()->where('name', 'Accesspoint')->sole();
        Livewire::test(ManageDeviceTypes::class)->callAction(TestAction::make('edit')->table($type), data: ['name' => 'WLAN Accesspoint'])
            ->assertHasNoActionErrors();
        $this->assertSame('WLAN Accesspoint', $type->fresh()->name);
        $this->assertSame($type->code, $type->fresh()->code);

        Livewire::test(ManageDeviceTypes::class)->callAction(TestAction::make('delete')->table($type))->assertHasNoActionErrors();

        $this->assertModelMissing($type);
    }

    public function test_duplicate_and_empty_type_names_are_rejected_without_creating_a_type(): void
    {
        $this->loginAdministrator();
        $page = Livewire::test(ManageDeviceTypes::class);

        $page->callAction('create', data: ['name' => 'Server'])->assertHasActionErrors(['name' => 'unique']);
        $page->unmountAction()->callAction('create', data: ['name' => ''])->assertHasActionErrors(['name' => 'required']);

        $this->assertDatabaseCount('device_types', 7);
    }

    public function test_device_type_administration_requires_login_and_an_administrator_role(): void
    {
        $this->get('/infravo/device-types')->assertRedirect('/infravo/login');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);
        $this->get('/infravo/device-types')->assertForbidden();
        Livewire::test(ManageDeviceTypes::class)->assertForbidden();
        $this->assertDatabaseCount('device_types', 7);
    }

    public function test_revoked_admin_cannot_save_a_previously_opened_type_form(): void
    {
        $user = $this->loginAdministrator();
        $page = Livewire::test(ManageDeviceTypes::class)->mountAction('create')->fillForm(['name' => 'Unauthorized']);
        $user->removeRole('super_admin');
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $page->callMountedAction()->assertForbidden();

        $this->assertDatabaseMissing('device_types', ['name' => 'Unauthorized']);
    }

    public function test_renaming_an_existing_type_updates_asset_labels_and_import_choices_without_changing_assignments(): void
    {
        $this->loginAdministrator();
        $asset = Asset::factory()->create(['category' => 'client']);
        $type = DeviceType::query()->where('code', 'client')->sole();

        Livewire::test(ManageDeviceTypes::class)->callAction(TestAction::make('edit')->table($type), data: ['name' => 'Arbeitsplatzgerät'])
            ->assertHasNoActionErrors();

        $this->assertSame('client', $asset->fresh()->category);
        Livewire::test(ListAssets::class)->assertSee('Arbeitsplatzgerät');
        $column = collect(AssetImporter::getColumns())->first(fn ($column): bool => $column->getName() === 'category');
        $this->assertSame('client', $column->castState('Arbeitsplatzgerät'));
    }

    public function test_used_types_cannot_be_deleted_until_asset_and_subnet_assignments_are_removed(): void
    {
        $this->loginAdministrator();
        $assetType = DeviceType::query()->where('code', 'client')->sole();
        $asset = Asset::factory()->create(['category' => 'client']);
        $subnetType = DeviceType::query()->where('code', 'network')->sole();
        $subnet = Subnet::factory()->create(['device_type_codes' => ['network']]);
        $page = Livewire::test(ManageDeviceTypes::class);
        $page->assertActionHidden(TestAction::make('delete')->table($assetType))
            ->assertActionHidden(TestAction::make('delete')->table($subnetType));
        foreach ([$assetType, $subnetType] as $type) {
            try {
                $type->delete();
                $this->fail('Used device type was deleted');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('still used by devices or subnets', $exception->errors()['name'][0]);
            }
            $this->assertModelExists($type);
        }
        $asset->delete();
        $subnet->update(['device_type_codes' => []]);
        $assetType->delete();
        $subnetType->delete();
        $this->assertModelMissing($assetType);
        $this->assertModelMissing($subnetType);
        $replacement = Asset::factory()->make();
        unset($replacement->category);
        $replacement->save();
        $this->assertSame('other', $replacement->fresh()->category);
    }

    public function test_iot_is_a_default_type_that_subnets_can_be_restricted_to(): void
    {
        $this->loginAdministrator();
        $this->assertSame('IoT', DeviceType::query()->where('code', 'iot')->value('name'));

        Livewire::test(CreateSubnet::class)->fillForm(['name' => 'IoT', 'cidr' => '198.51.100.0/24', 'device_type_codes' => ['iot']])
            ->call('create')->assertHasNoFormErrors();

        $this->assertSame('IoT', DeviceType::describe(Subnet::sole()->getRawOriginal('device_type_codes')));
    }

    public function test_subnet_form_can_assign_multiple_types_and_rejects_unknown_types(): void
    {
        $this->loginAdministrator();
        Livewire::test(CreateSubnet::class)->fillForm(['name' => 'Clients', 'cidr' => '192.0.2.0/24', 'device_type_codes' => ['client', 'network']])
            ->call('create')->assertHasNoFormErrors();
        $subnet = Subnet::sole();
        $this->assertSame(['client', 'network'], $subnet->device_type_codes);
        $this->assertSame('Client / Notebook, Network device', DeviceType::describe($subnet->getRawOriginal('device_type_codes')));

        Livewire::test(EditSubnet::class, ['record' => $subnet->id])->fillForm(['device_type_codes' => ['missing']])
            ->call('save')->assertHasFormErrors();

        $this->assertSame(['client', 'network'], $subnet->fresh()->device_type_codes);
    }

    public function test_asset_ip_choices_follow_the_selected_type_and_keep_only_the_current_assignment_when_editing(): void
    {
        $this->loginAdministrator();
        $clients = Subnet::factory()->create(['cidr' => '192.0.2.0/24', 'device_type_codes' => ['client']]);
        $network = Subnet::factory()->create(['cidr' => '198.51.100.0/24', 'device_type_codes' => ['network']]);
        $shared = Subnet::factory()->create(['cidr' => '203.0.113.0/24']);
        $clientIp = IpAddress::factory()->for($clients)->create(['address' => '192.0.2.1']);
        $networkIp = IpAddress::factory()->for($network)->create(['address' => '198.51.100.1']);
        $sharedIp = IpAddress::factory()->for($shared)->create(['address' => '203.0.113.1']);
        $occupiedIp = IpAddress::factory()->for($clients)->create(['address' => '192.0.2.2']);
        Asset::factory()->create(['ip_address_id' => $occupiedIp->id]);
        $page = Livewire::test(CreateAsset::class)->assertFormFieldExists('ip_address_id', function (Select $field) use ($clientIp, $sharedIp): bool {
            $this->assertEqualsCanonicalizing([$clientIp->id, $sharedIp->id], array_keys($field->getOptions()));

            return true;
        });

        $page->set('data.ip_address_id', $clientIp->id)->set('data.category', 'network')->assertSet('data.ip_address_id', null)
            ->assertFormFieldExists('ip_address_id', function (Select $field) use ($networkIp, $sharedIp): bool {
                $this->assertEqualsCanonicalizing([$networkIp->id, $sharedIp->id], array_keys($field->getOptions()));

                return true;
            });
        $asset = Asset::factory()->create(['ip_address_id' => $clientIp->id]);
        Livewire::test(EditAsset::class, ['record' => $asset->id])->assertFormSet(['ip_address_id' => $clientIp->id])
            ->assertFormFieldExists('ip_address_id', function (Select $field) use ($clientIp, $sharedIp): bool {
                $this->assertEqualsCanonicalizing([$clientIp->id, $sharedIp->id], array_keys($field->getOptions()));

                return true;
            });
    }

    public function test_forged_ip_assignment_and_type_changes_cannot_bypass_subnet_restrictions(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['device_type_codes' => ['network']]);
        $ip = IpAddress::factory()->for($subnet)->create();
        Livewire::test(CreateAsset::class)->fillForm(['asset_tag' => 'AST-FORGED', 'name' => 'Client', 'category' => 'client', 'ip_address_id' => $ip->id])
            ->call('create')->assertHasFormErrors(['ip_address_id']);
        $this->assertDatabaseMissing('assets', ['asset_tag' => 'AST-FORGED']);
        $asset = Asset::factory()->create(['category' => 'network', 'ip_address_id' => $ip->id]);

        try {
            $asset->update(['category' => 'client']);
            $this->fail('Invalid device type change was accepted');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not enabled for the', $exception->errors()['ip_address_id'][0]);
        }

        $this->assertSame('network', $asset->fresh()->category);
    }

    public function test_subnet_restrictions_and_ip_moves_cannot_invalidate_existing_asset_assignments(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        $target = Subnet::factory()->create(['cidr' => '192.0.2.0/25', 'device_type_codes' => ['network']]);
        $ip = IpAddress::factory()->for($subnet)->create(['address' => '192.0.2.1']);
        Asset::factory()->create(['category' => 'client', 'ip_address_id' => $ip->id]);

        Livewire::test(EditSubnet::class, ['record' => $subnet->id])->fillForm(['device_type_codes' => ['network']])
            ->call('save')->assertHasFormErrors(['device_type_codes']);
        $this->assertNull($subnet->fresh()->device_type_codes);
        try {
            $ip->update(['subnet_id' => $target->id]);
            $this->fail('Invalid subnet move was accepted');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('not enabled for the', $exception->errors()['subnet_id'][0]);
        }
        $this->assertSame($subnet->id, $ip->fresh()->subnet_id);
    }

    public function test_asset_editors_can_use_types_without_receiving_settings_administration(): void
    {
        $type = DeviceType::factory()->create(['name' => 'Accesspoint']);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Asset', 'View:Asset', 'Create:Asset'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);

        Livewire::test(CreateAsset::class)->fillForm(['asset_tag' => 'AP-1', 'name' => 'WLAN', 'category' => $type->code])
            ->call('create')->assertHasNoFormErrors();

        $this->assertDatabaseHas('assets', ['asset_tag' => 'AP-1', 'category' => $type->code]);
        $this->get('/infravo/device-types')->assertForbidden();
    }

    public function test_type_names_are_escaped_and_internal_codes_cannot_be_changed(): void
    {
        $this->loginAdministrator();
        $type = DeviceType::factory()->create(['name' => '<script>alert(1)</script>']);
        Livewire::test(ManageDeviceTypes::class)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', escape: false)
            ->assertDontSee('<script>alert(1)</script>', escape: false);

        try {
            $type->code = 'client';
            $type->save();
            $this->fail('Internal code was changed');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('internal code', $exception->errors()['name'][0]);
        }

        $this->assertNotSame('client', $type->fresh()->code);
    }

    private function loginAdministrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }
}
