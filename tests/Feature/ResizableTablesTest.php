<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\ExternalServiceProviders\Pages\ViewExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\RelationManagers\ContactsRelationManager;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\Subnets\Pages\ListSubnets;
use App\Filament\Support\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Models\Asset;
use App\Models\ExternalServiceProvider;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\User;
use Asmit\ResizedColumn\Models\TableSetting;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Rmsramos\Activitylog\Resources\Activitylog\Pages\ListActivitylog;
use Tests\TestCase;

class ResizableTablesTest extends TestCase
{
    use RefreshDatabase;

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    #[DataProvider('tables')]
    public function test_resource_and_plugin_tables_receive_resize_handles(string $page, string $column): void
    {
        $this->administrator();
        if ($page === ListAssets::class) {
            Asset::factory()->create();
        }

        Livewire::test($page)->assertOk()->assertSee('data-column-name="'.$column.'"', false);
    }

    public static function tables(): array
    {
        return ['inventory' => [ListAssets::class, 'name'], 'subnets' => [ListSubnets::class, 'name'],
            'IP addresses' => [ListIpAddresses::class, 'address'], 'vendor activity log' => [ListActivitylog::class, 'log_name']];
    }

    public function test_resizing_persists_per_user_and_table_and_keeps_existing_cell_attributes(): void
    {
        $admin = $this->administrator();
        IpAddress::factory()->create();
        Livewire::test(ListIpAddresses::class)->call('updateColumnWidth', 'address', 240)->assertHasNoErrors();
        Livewire::test(ListSubnets::class)->call('updateColumnWidth', 'name', 320)->assertHasNoErrors();

        $this->assertDatabaseCount('table_settings', 2);
        $this->assertDatabaseHas('table_settings', ['user_id' => $admin->id]);
        $this->assertSame([['address' => ['width' => 240]], ['name' => ['width' => 320]]], TableSetting::orderBy('id')->pluck('styles')->all());
        $page = Livewire::test(ListIpAddresses::class)->assertOk()->assertSee('min-width: 240px', false);
        $this->assertStringContainsString('ifv-mono', $page->instance()->getTable()->getColumn('address')->getExtraCellAttributes()['class']);

        $this->administrator();
        Livewire::test(ListIpAddresses::class)->assertOk()->assertDontSee('min-width: 240px', false);
    }

    public function test_relation_manager_tables_resize_without_modifying_the_owner_record(): void
    {
        $this->administrator();
        $provider = ExternalServiceProvider::factory()->create();
        Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $provider, 'pageClass' => ViewExternalServiceProvider::class])
            ->assertOk()->assertSee('data-column-name="name"', false)->call('updateColumnWidth', 'name', 260)->assertHasNoErrors();

        $this->assertSame(['name' => ['width' => 260]], TableSetting::sole()->styles);
        $this->assertModelExists($provider);
    }

    public function test_support_panel_tables_have_the_same_resize_behavior(): void
    {
        $this->seed(SupportPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole('support_user');
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('support'));

        Livewire::test(ListSupportTickets::class)->assertOk()->assertSee('data-column-name="subject"', false)
            ->call('updateColumnWidth', 'subject', 280)->assertHasNoErrors();
        $this->assertSame($user->id, TableSetting::sole()->user_id);
    }

    #[DataProvider('invalidWidths')]
    public function test_invalid_widths_or_unknown_columns_do_not_change_preferences(mixed $column, mixed $width, string $error): void
    {
        $this->administrator();

        Livewire::test(ListSubnets::class)->call('updateColumnWidth', $column, $width)->assertHasErrors([$error]);

        $this->assertDatabaseCount('table_settings', 0);
    }

    public static function invalidWidths(): array
    {
        return ['unknown column' => ['unconfigured', 240, 'column'], 'too narrow' => ['name', 99, 'width'],
            'too wide' => ['name', 1001, 'width'], 'style injection' => ['name', '200px;color:red', 'width'],
            'unexpected nested input' => [['name'], 240, 'column']];
    }
}
