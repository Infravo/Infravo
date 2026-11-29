<?php

namespace Tests\Feature;

use App\Filament\Resources\IpAddresses\Pages\CreateIpAddress;
use App\Filament\Resources\IpAddresses\Pages\EditIpAddress;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\IpAddresses\Pages\ViewIpAddress;
use App\Models\Asset;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class IpMacAddressTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('validMacAddresses')]
    public function test_mac_addresses_are_optional_and_stored_canonically(?string $input, ?string $expected): void
    {
        $ip = IpAddress::factory()->create(['mac_address' => $input]);
        $this->assertSame($expected, $ip->fresh()->mac_address);
        $ip->update(['note' => 'router.example.test']);
        $this->assertSame($expected, $ip->fresh()->mac_address);
    }

    public static function validMacAddresses(): array
    {
        return [
            'colons' => ['02:ab:cd:00:00:01', '02:AB:CD:00:00:01'],
            'hyphens' => [' 02-ab-cd-00-00-01 ', '02:AB:CD:00:00:01'],
            'dot notation' => ['02ab.cd00.0001', '02:AB:CD:00:00:01'],
            'null' => [null, null],
            'empty' => ['', null],
            'spaces' => ['   ', null],
        ];
    }

    #[DataProvider('invalidMacAddresses')]
    public function test_invalid_mac_addresses_do_not_overwrite_stored_values(string $input): void
    {
        $ip = IpAddress::factory()->withMacAddress()->create();
        $original = $ip->mac_address;
        try {
            $ip->update(['mac_address' => $input]);
            $this->fail('Invalid MAC address was saved.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('mac_address', $exception->errors());
        }
        $this->assertSame($original, $ip->fresh()->mac_address);
        $this->assertSame(0, Activity::forSubject($ip)->forEvent('updated')->count());
    }

    public static function invalidMacAddresses(): array
    {
        return [['invalid'], ['02:00:00:00:01'], ['02:00:00:00:00:GG'], ['0200.0000.001']];
    }

    public function test_records_without_a_mac_still_save_and_the_same_mac_can_belong_to_multiple_ips(): void
    {
        $ip = IpAddress::factory()->create();
        $this->assertNull($ip->fresh()->mac_address);
        $ip->update(['mac_address' => '02:00:00:00:00:01']);
        $other = IpAddress::factory()->create(['mac_address' => $ip->mac_address]);
        $this->assertSame($ip->mac_address, $other->fresh()->mac_address);
    }

    public function test_forms_store_clear_search_and_display_mac_changes_in_the_audit_timeline(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        Livewire::test(CreateIpAddress::class)->fillForm([
            'subnet_id' => $subnet->id, 'address' => '192.0.2.1', 'status' => 'available', 'mac_address' => '02-ab-cd-00-00-01', 'asset_id' => Asset::factory()->create()->id,
        ])->call('create')->assertHasNoFormErrors();
        $ip = IpAddress::sole();
        $this->assertSame('02:AB:CD:00:00:01', $ip->mac_address);
        $other = IpAddress::factory()->create();
        Livewire::test(ListIpAddresses::class)->searchTable('02:AB:CD:00:00:01')
            ->assertCanSeeTableRecords([$ip])->assertCanNotSeeTableRecords([$other]);
        Livewire::test(EditIpAddress::class, ['record' => $ip->id])
            ->assertFormSet(['mac_address' => '02:AB:CD:00:00:01'])
            ->fillForm(['mac_address' => '02:ab:cd:00:00:02'])->call('save')->assertHasNoFormErrors();
        $activity = Activity::forSubject($ip)->forEvent('updated')->sole();
        $this->assertSame('02:AB:CD:00:00:01', $activity->attribute_changes['old']['mac_address']);
        $this->assertSame('02:AB:CD:00:00:02', $activity->attribute_changes['attributes']['mac_address']);
        Livewire::withoutLazyLoading()->test(ViewIpAddress::class, ['record' => $ip->id])
            ->assertSee('MAC address')->assertSee('02:AB:CD:00:00:02')
            ->mountAction('recordHistory')->assertMountedActionModalSee(['02:AB:CD:00:00:01', '02:AB:CD:00:00:02']);
        Livewire::test(EditIpAddress::class, ['record' => $ip->id])->fillForm(['mac_address' => ''])
            ->call('save')->assertHasNoFormErrors();
        $this->assertNull($ip->fresh()->mac_address);
    }

    public function test_the_form_rejects_an_invalid_mac_without_creating_an_ip(): void
    {
        $this->loginAdministrator();
        $subnet = Subnet::factory()->create(['cidr' => '192.0.2.0/24']);
        Livewire::test(CreateIpAddress::class)->fillForm([
            'subnet_id' => $subnet->id, 'address' => '192.0.2.1', 'status' => 'available', 'mac_address' => 'invalid',
        ])->call('create')->assertHasFormErrors(['mac_address' => 'mac_address']);
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    private function loginAdministrator(): void
    {
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
    }
}
