<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\DeadlineReminders;
use App\Filament\Pages\Calendar;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Contracts\ContractResource;
use App\Filament\Resources\Suppliers\SupplierResource;
use App\Models\ApplicationSetting;
use App\Models\Asset;
use App\Models\Contract;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Modules;
use App\Notifications\DeadlineReminderNotification;
use App\Services\Calendar\CalendarFeed;
use Carbon\CarbonImmutable;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ModulesTest extends TestCase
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

    /** @param list<string> $modules */
    private function disable(User $admin, array $modules): void
    {
        app(ApplicationSettings::class)->save($admin, ['enabled_modules' => array_values(array_diff(array_keys(Modules::MODULES), $modules))],
            ApplicationSetting::query()->find(1)->revision ?? 0);
        app()->forgetScopedInstances();
    }

    public function test_administrators_switch_modules_off_and_on_in_the_settings(): void
    {
        $admin = $this->administrator();

        Livewire::withQueryParams(['section' => 'modules'])->test(Settings::class)->assertOk()
            ->assertFormSet(['enabled_modules' => array_keys(Modules::MODULES)])->assertSee(['Contracts', 'Workflows and scripts'])
            ->fillForm(['enabled_modules' => array_values(array_diff(array_keys(Modules::MODULES), ['tickets', 'contracts']))])->call('save')->assertHasNoFormErrors();

        $this->assertSame(['contracts', 'tickets'], ApplicationSetting::query()->find(1)->values['disabled_modules']);
        app()->forgetScopedInstances();
        $this->assertFalse(Modules::enabled('contracts'));
        $this->assertTrue(Modules::enabled('devices'));
        Livewire::withQueryParams(['section' => 'modules'])->test(Settings::class)
            ->assertFormSet(['enabled_modules' => array_values(array_diff(array_keys(Modules::MODULES), ['contracts', 'tickets']))]);
        $this->expectException(ValidationException::class);
        app(ApplicationSettings::class)->save($admin, ['enabled_modules' => 'contracts'], 1);
    }

    public function test_a_switched_off_module_is_closed_for_everyone_and_back_when_switched_on(): void
    {
        $admin = $this->administrator();
        $contract = Contract::factory()->create(['name' => 'Mobilfunk']);
        $it = User::factory()->create();
        foreach (['ViewAny:Contract', 'View:Contract'] as $permission) {
            $it->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->get('/app')->assertOk()->assertSee(ContractResource::getUrl('index'));

        $this->disable($admin, ['contracts']);

        $this->get('/app')->assertOk()->assertDontSee(ContractResource::getUrl('index'))->assertSee(SupplierResource::getUrl('index'));
        $this->get(ContractResource::getUrl('index'))->assertForbidden();
        $this->get(ContractResource::getUrl('view', ['record' => $contract]))->assertForbidden();
        $this->assertFalse(Gate::forUser($admin)->allows('viewAny', Contract::class));
        $this->assertFalse($it->can('ViewAny:Contract'));
        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', Asset::class));
        app(ApplicationSettings::class)->save($admin, ['api_enabled' => true], ApplicationSetting::query()->find(1)->revision);
        Sanctum::actingAs($admin, ['read']);
        $this->getJson('/api/v1/contracts')->assertForbidden();
        $this->getJson('/api/v1/assets')->assertOk();

        $this->actingAs($admin);
        $this->disable($admin, []);

        $this->get(ContractResource::getUrl('view', ['record' => $contract]))->assertOk()->assertSee('Mobilfunk');
        $this->assertTrue($it->can('ViewAny:Contract'));
    }

    public function test_records_keep_referring_to_a_switched_off_module(): void
    {
        $admin = $this->administrator();
        $supplier = Supplier::factory()->create();
        $this->disable($admin, ['suppliers']);

        $contract = Contract::factory()->create(['supplier_id' => $supplier->id]);

        $this->assertSame($supplier->id, $contract->fresh()->supplier_id);
        $this->get(SupplierResource::getUrl('index'))->assertForbidden();
    }

    public function test_calendar_and_reminders_of_switched_off_modules_stop(): void
    {
        $admin = $this->administrator();
        $admin->assignRole(Role::findOrCreate('it', 'web'));
        Notification::fake();
        Asset::factory()->create(['name' => 'Notebook A', 'warranty_until' => '2026-11-20']);
        Contract::factory()->create(['name' => 'Wartungsvertrag', 'status' => 'active', 'ends_on' => '2026-12-01', 'notice_months' => 1]);
        $this->disable($admin, ['contracts', 'calendar']);

        $this->assertSame(1, DeadlineReminders::run(CarbonImmutable::parse('2026-11-02')));
        Notification::assertSentTo($admin, DeadlineReminderNotification::class,
            fn (DeadlineReminderNotification $notification): bool => collect($notification->items)->pluck('name')->all() === ['Notebook A']);
        $this->assertFalse(Calendar::canAccess());
        $this->get(Calendar::getUrl())->assertForbidden();
        $this->assertFalse(CalendarFeed::enabled());
    }

    public function test_switched_off_support_tickets_close_the_tickets_of_the_support_portal(): void
    {
        $admin = $this->administrator();
        $this->seed(SupportPermissionsSeeder::class);
        $employee = User::factory()->create()->assignRole(Role::findOrCreate('support_user', 'web'));
        $this->actingAs($employee);
        $this->get('/support/tickets')->assertOk();

        $this->actingAs($admin);
        $this->disable($admin, ['tickets']);
        $this->actingAs($employee);

        $this->get('/support/tickets')->assertForbidden();
    }
}
