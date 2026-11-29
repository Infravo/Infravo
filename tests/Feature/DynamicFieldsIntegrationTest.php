<?php

namespace Tests\Feature;

use App\Filament\Resources\CustomFields\Pages\CreateCustomField;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spiggle\DynamicFields\Models\CustomField;
use Tests\TestCase;

class DynamicFieldsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('administrationPages')]
    public function test_guest_cannot_access_field_administration(string $path): void
    {
        $this->get($path)->assertRedirect('/infravo/login');
    }

    #[DataProvider('panelUserPages')]
    public function test_panel_user_cannot_access_field_administration_with_missing_or_granted_permissions(string $path, bool $grantPermission): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        if ($grantPermission) {
            $user->givePermissionTo(Permission::findOrCreate('manage_custom_fields', 'web'));
        }

        $this->actingAs($user)->get($path)->assertForbidden();
        $this->assertDatabaseCount('custom_fields', 0);
    }

    #[DataProvider('administrationPages')]
    public function test_administrator_can_open_native_field_pages_without_creating_records(string $path): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($user)->get($path)->assertOk()->assertSee('Custom field');

        $this->assertDatabaseCount('custom_fields', 0);
        $this->assertDatabaseCount('custom_field_options', 0);
        $this->assertDatabaseCount('custom_field_values', 0);
        $this->assertDatabaseCount('subnets', 0);
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    #[DataProvider('permissionStates')]
    public function test_panel_user_cannot_edit_existing_fields_or_authorize_model_mutations(bool $grantPermission): void
    {
        $field = CustomField::factory()->create(['type' => 'text', 'validation_rules' => []]);
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        if ($grantPermission) {
            $user->givePermissionTo(Permission::findOrCreate('manage_custom_fields', 'web'));
        }

        $this->actingAs($user)->get('/infravo/custom-fields/'.$field->id.'/edit')->assertForbidden();
        foreach (['view', 'update', 'delete', 'restore', 'forceDelete', 'replicate'] as $ability) {
            $this->assertFalse(Gate::forUser($user)->allows($ability, $field));
        }
        foreach (['create', 'deleteAny', 'restoreAny', 'forceDeleteAny', 'reorder'] as $ability) {
            $this->assertFalse(Gate::forUser($user)->allows($ability, CustomField::class));
        }
        $this->assertDatabaseCount('custom_fields', 1);
        $this->assertDatabaseHas('custom_fields', ['id' => $field->id, 'type' => 'text']);
    }

    public function test_native_edit_link_reaches_the_protected_application_page(): void
    {
        $field = CustomField::factory()->create(['type' => 'text', 'validation_rules' => []]);
        $path = '/infravo/custom-fields/'.$field->id.'/edit';
        $this->get($path)->assertRedirect('/infravo/login');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($user)->get('/infravo/custom-fields')->assertOk()->assertSee($path, false);
        $this->get($path)->assertOk()->assertSee('Target Model')->assertSee($field->label);
    }

    public function test_native_form_offers_no_business_models_and_requires_a_target_before_saving(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        Livewire::test(CreateCustomField::class)
            ->assertFormFieldExists('target_model', fn (Select $field): bool => $field->getOptions() === [])
            ->fillForm(['name' => 'reference', 'label' => 'Referenz', 'type' => 'text'])
            ->call('create')->assertHasFormErrors(['target_model' => 'required']);

        $this->assertDatabaseCount('custom_fields', 0);
        $this->assertDatabaseCount('custom_field_options', 0);
        $this->assertDatabaseCount('custom_field_values', 0);
    }

    public static function administrationPages(): array
    {
        return [
            'field list' => ['/infravo/custom-fields'],
            'field creation' => ['/infravo/custom-fields/create'],
        ];
    }

    public static function panelUserPages(): array
    {
        return [
            'list without permission' => ['/infravo/custom-fields', false],
            'create without permission' => ['/infravo/custom-fields/create', false],
            'list with permission' => ['/infravo/custom-fields', true],
            'create with permission' => ['/infravo/custom-fields/create', true],
        ];
    }

    public static function permissionStates(): array
    {
        return ['missing permission' => [false], 'granted permission' => [true]];
    }
}
