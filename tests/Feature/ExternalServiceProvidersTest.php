<?php

namespace Tests\Feature;

use App\Filament\Resources\ExternalServiceProviders\ExternalServiceProviderResource;
use App\Filament\Resources\ExternalServiceProviders\Pages\CreateExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\Pages\EditExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\Pages\ListExternalServiceProviders;
use App\Filament\Resources\ExternalServiceProviders\Pages\ViewExternalServiceProvider;
use App\Filament\Resources\ExternalServiceProviders\RelationManagers\ContactsRelationManager;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\OperationsPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ExternalServiceProvidersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function user(array $company = ['ViewAny', 'View', 'Create', 'Update', 'Delete'], array $contacts = ['ViewAny', 'View', 'Create', 'Update', 'Delete']): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ExternalServiceProvider' => $company, 'ExternalServiceContact' => $contacts] as $model => $actions) {
            foreach ($actions as $action) {
                $user->givePermissionTo(Permission::findOrCreate($action.':'.$model, 'web'));
            }
        }
        $this->actingAs($user);

        return $user;
    }

    private function manager(ExternalServiceProvider $provider): Testable
    {
        return Livewire::test(ContactsRelationManager::class, ['ownerRecord' => $provider, 'pageClass' => ViewExternalServiceProvider::class]);
    }

    public function test_empty_resource_and_create_form_are_english_and_create_no_demo_data(): void
    {
        $this->user();
        $this->get('/infravo/external-service-providers')->assertOk()->assertSee('External Service Providers')->assertSee('No external service providers yet');
        $this->get('/infravo/external-service-providers/create')->assertOk()->assertSee('Company name')->assertSee('Central e-mail')->assertSee('Address');
        $this->assertDatabaseCount('external_service_providers', 0);
        $this->assertDatabaseCount('external_service_contacts', 0);
    }

    public function test_guests_and_baseline_panel_users_cannot_access_the_resource(): void
    {
        $this->get('/infravo/external-service-providers')->assertRedirect('/infravo/login');
        $this->user([], []);
        $this->get('/infravo/external-service-providers')->assertForbidden();
        $this->get('/infravo/external-service-providers/create')->assertForbidden();
    }

    public function test_company_forms_persist_optional_data_normalize_blanks_and_audit_changes(): void
    {
        $this->user();
        Livewire::test(CreateExternalServiceProvider::class)->fillForm([
            'name' => '  Beispiel IT GmbH  ', 'specialty' => 'Netzwerk', 'email' => 'zentrale@example.test',
            'phone' => '+49 30 1234', 'website' => 'https://example.test/support', 'address' => "Musterstraße 1\n12345 Musterstadt", 'note' => 'Erreichbar werktags.',
        ])->call('create')->assertHasNoFormErrors();
        $provider = ExternalServiceProvider::query()->sole();
        $this->assertDatabaseHas('external_service_providers', ['id' => $provider->id, 'name' => 'Beispiel IT GmbH', 'specialty' => 'Netzwerk', 'email' => 'zentrale@example.test', 'phone' => '+49 30 1234', 'website' => 'https://example.test/support', 'address' => "Musterstraße 1\n12345 Musterstadt", 'note' => 'Erreichbar werktags.']);
        Livewire::test(EditExternalServiceProvider::class, ['record' => $provider->id])->assertFormSet(['phone' => '+49 30 1234'])->fillForm(['name' => 'Beispiel IT Services', 'note' => '   ', 'phone' => ''])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Beispiel IT Services', $provider->fresh()->name);
        $this->assertNull($provider->fresh()->note);
        $this->assertNull($provider->fresh()->phone);
        $change = Activity::forSubject($provider)->forEvent('updated')->sole();
        $this->assertSame('Beispiel IT GmbH', $change->attribute_changes['old']['name']);
        $this->assertSame('Beispiel IT Services', $change->attribute_changes['attributes']['name']);
        $this->get('/infravo/external-service-providers/'.$provider->id)->assertOk()->assertSee('Change history');
    }

    public function test_multiple_contacts_can_be_created_viewed_edited_and_deleted_from_their_company(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $other = ExternalServiceProvider::factory()->create();
        $this->user();
        $manager = $this->manager($provider);
        $manager->callAction(TestAction::make('create')->table(), data: [
            'name' => 'Anna Beispiel', 'role' => 'Technischer Support', 'email' => 'anna@example.test', 'phone' => '+49 30 100',
            'mobile' => '+49 170 100', 'note' => 'Direkter Kontakt.', 'external_service_provider_id' => $other->id,
        ])->assertHasNoActionErrors();
        $manager->callAction(TestAction::make('create')->table(), data: ['name' => 'Ben Beispiel'])->assertHasNoActionErrors();
        $contact = $provider->contacts()->where('name', 'Anna Beispiel')->sole();
        $this->assertSame(2, $provider->contacts()->count());
        $this->assertSame(0, $other->contacts()->count());
        $this->assertDatabaseHas('external_service_contacts', ['id' => $contact->id, 'external_service_provider_id' => $provider->id, 'role' => 'Technischer Support', 'email' => 'anna@example.test', 'phone' => '+49 30 100', 'mobile' => '+49 170 100', 'note' => 'Direkter Kontakt.']);
        $manager->mountAction(TestAction::make('view')->table($contact))->assertActionMounted(TestAction::make('view')->table($contact))
            ->assertActionDataSet(['name' => 'Anna Beispiel', 'role' => 'Technischer Support', 'note' => 'Direkter Kontakt.'])->unmountAction();
        $manager->callAction(TestAction::make('edit')->table($contact), data: ['name' => 'Anna Neu', 'role' => 'Supportleitung', 'external_service_provider_id' => $other->id])->assertHasNoActionErrors();
        $this->assertSame('Anna Neu', $contact->fresh()->name);
        $this->assertSame($provider->id, $contact->fresh()->external_service_provider_id);
        $manager->callAction(TestAction::make('delete')->table($contact))->assertHasNoActionErrors();
        $this->assertModelMissing($contact);
        $this->assertSame(1, $provider->contacts()->count());
        $this->assertSame(['created', 'updated', 'deleted'], Activity::forSubject($contact)->orderBy('id')->pluck('event')->all());
    }

    public function test_list_shows_contact_names_counts_and_supports_company_search_and_sort(): void
    {
        $zulu = ExternalServiceProvider::factory()->create(['name' => 'Zulu IT']);
        $alpha = ExternalServiceProvider::factory()->create(['name' => 'Alpha IT', 'email' => 'zentrale@example.test']);
        $contacts = ExternalServiceContact::factory()->for($alpha, 'provider')->count(2)->create();
        $this->user();
        Livewire::test(ListExternalServiceProviders::class)->assertCanSeeTableRecords([$alpha, $zulu], inOrder: true)
            ->assertTableColumnStateSet('contacts_count', 2, $alpha)->assertSee($contacts[0]->name)->assertSee($contacts[1]->name)
            ->searchTable('zentrale@example.test')->assertCanSeeTableRecords([$alpha])->assertCanNotSeeTableRecords([$zulu]);
    }

    public function test_contacts_and_contact_counts_are_hidden_without_contact_read_permissions(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $contact = ExternalServiceContact::factory()->for($provider, 'provider')->create(['name' => 'Vertraulicher Ansprechpartner']);
        $this->user(['ViewAny', 'View'], []);
        Livewire::test(ListExternalServiceProviders::class)->assertDontSee($contact->name)->assertTableColumnHidden('contacts_count')->assertTableColumnHidden('contacts.name');
        $this->get('/infravo/external-service-providers/'.$provider->id)->assertOk()->assertDontSee($contact->name);
        $this->assertArrayNotHasKey('contacts_count', ExternalServiceProviderResource::getEloquentQuery()->firstOrFail()->getAttributes());
        $this->manager($provider)->assertForbidden();
    }

    #[DataProvider('missingReads')]
    public function test_direct_relation_manager_mounts_require_company_and_contact_read_rights(array $company, array $contacts): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $this->user($company, $contacts);
        $this->manager($provider)->assertForbidden();
    }

    public static function missingReads(): array
    {
        return [[[], ['ViewAny', 'View']], [['ViewAny'], ['ViewAny', 'View']], [['View'], ['ViewAny', 'View']], [['ViewAny', 'View'], ['ViewAny']], [['ViewAny', 'View'], ['View']]];
    }

    #[DataProvider('contactWriteAbilities')]
    public function test_each_contact_write_requires_its_own_permission_and_parent_update(string $ability, string $permission): void
    {
        $contact = ExternalServiceContact::factory()->create();
        $user = $this->user(['ViewAny', 'View', 'Update'], ['ViewAny', 'View']);
        $subject = $ability === 'create' ? ExternalServiceContact::class : $contact;
        $this->assertFalse(Gate::allows($ability, $subject));
        $user->givePermissionTo(Permission::findOrCreate($permission.':ExternalServiceContact', 'web'));
        $this->assertTrue(Gate::allows($ability, $subject));
        $user->revokePermissionTo('Update:ExternalServiceProvider');
        $this->assertFalse(Gate::allows($ability, $subject));
    }

    public static function contactWriteAbilities(): array
    {
        return [['create', 'Create'], ['update', 'Update'], ['delete', 'Delete']];
    }

    public function test_read_only_users_cannot_forge_company_or_contact_write_actions(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $contact = ExternalServiceContact::factory()->for($provider, 'provider')->create();
        $this->user(['ViewAny', 'View'], ['ViewAny', 'View']);
        Livewire::test(CreateExternalServiceProvider::class)->assertForbidden();
        Livewire::test(EditExternalServiceProvider::class, ['record' => $provider->id])->assertForbidden();
        Livewire::test(ListExternalServiceProviders::class)->mountAction(TestAction::make('delete')->table($provider))->assertActionNotMounted();
        $manager = $this->manager($provider);
        $manager->mountAction(TestAction::make('create')->table())->assertActionNotMounted();
        foreach (['edit', 'delete'] as $action) {
            $manager->mountAction(TestAction::make($action)->table($contact))->assertActionNotMounted();
        }
        $this->assertModelExists($provider);
        $this->assertSame($contact->name, $contact->fresh()->name);
        $this->assertSame(1, Activity::forSubject($contact)->count());
    }

    public function test_relation_manager_cannot_resolve_contacts_from_a_different_company(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $own = ExternalServiceContact::factory()->for($provider, 'provider')->create();
        $foreign = ExternalServiceContact::factory()->create(['name' => 'Fremder Kontakt']);
        $this->user();
        $manager = $this->manager($provider)->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$foreign]);
        foreach (['view', 'edit', 'delete'] as $action) {
            $manager->mountAction(TestAction::make($action)->table($foreign))->assertActionNotMounted();
        }
        $this->assertSame('Fremder Kontakt', $foreign->fresh()->name);
        $this->assertSame(1, Activity::forSubject($foreign)->count());
    }

    public function test_relation_owner_cannot_be_replaced_by_a_forged_livewire_property(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $other = ExternalServiceProvider::factory()->create();
        $this->user();
        $this->expectException(CannotUpdateLockedPropertyException::class);
        $this->manager($provider)->set('ownerRecord', $other);
    }

    public function test_revoked_contact_write_permissions_are_rechecked_before_saving(): void
    {
        $contact = ExternalServiceContact::factory()->create();
        $user = $this->user();
        $manager = $this->manager($contact->provider)->mountAction(TestAction::make('edit')->table($contact))->fillForm(['name' => 'Unzulässige Änderung']);
        $user->revokePermissionTo('Update:ExternalServiceContact');
        $manager->callMountedAction();
        $this->assertSame($contact->name, $contact->fresh()->name);
        $this->assertSame(1, Activity::forSubject($contact)->count());
    }

    public function test_revoked_parent_read_permission_blocks_an_existing_relation_manager(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $user = $this->user();
        $manager = $this->manager($provider);
        $user->revokePermissionTo('View:ExternalServiceProvider');
        $manager->call('$refresh')->assertForbidden();
    }

    #[DataProvider('invalidCompanies')]
    public function test_invalid_company_data_is_rejected_without_audit_or_persistence(array $attributes, string $field): void
    {
        try {
            ExternalServiceProvider::factory()->create($attributes);
            $this->fail('Invalid company accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
        $this->assertDatabaseCount('external_service_providers', 0);
        $this->assertSame(0, Activity::query()->where('subject_type', ExternalServiceProvider::class)->count());
    }

    public static function invalidCompanies(): array
    {
        return [
            'blank name' => [['name' => '  '], 'name'], 'long name' => [['name' => str_repeat('x', 256)], 'name'],
            'long specialty' => [['specialty' => str_repeat('x', 256)], 'specialty'], 'invalid email' => [['email' => 'not-mail'], 'email'],
            'long phone' => [['phone' => str_repeat('1', 51)], 'phone'], 'unsafe website' => [['website' => 'javascript:alert(1)'], 'website'],
            'ftp website' => [['website' => 'ftp://example.test'], 'website'], 'long address' => [['address' => str_repeat('x', 2001)], 'address'],
            'long note' => [['note' => str_repeat('x', 10001)], 'note'],
        ];
    }

    #[DataProvider('invalidContacts')]
    public function test_invalid_contact_data_is_rejected_without_audit_or_persistence(array $attributes, string $field): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        try {
            ExternalServiceContact::factory()->for($provider, 'provider')->create($attributes);
            $this->fail('Invalid contact accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($field, $exception->errors());
        }
        $this->assertDatabaseCount('external_service_contacts', 0);
        $this->assertSame(0, Activity::query()->where('subject_type', ExternalServiceContact::class)->count());
    }

    public static function invalidContacts(): array
    {
        return [
            'blank name' => [['name' => '  '], 'name'], 'long name' => [['name' => str_repeat('x', 256)], 'name'],
            'long role' => [['role' => str_repeat('x', 256)], 'role'], 'invalid email' => [['email' => 'not-mail'], 'email'],
            'long phone' => [['phone' => str_repeat('1', 51)], 'phone'], 'long mobile' => [['mobile' => str_repeat('1', 51)], 'mobile'],
            'long note' => [['note' => str_repeat('x', 10001)], 'note'], 'missing parent' => [['external_service_provider_id' => 999999], 'external_service_provider_id'],
        ];
    }

    public function test_forms_report_validation_errors_for_company_and_contact(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $this->user();
        Livewire::test(CreateExternalServiceProvider::class)->fillForm(['name' => '', 'email' => 'invalid'])->call('create')->assertHasFormErrors(['name' => 'required', 'email' => 'email']);
        $this->manager($provider)->callAction(TestAction::make('create')->table(), data: ['name' => '', 'email' => 'invalid'])->assertHasActionErrors(['name' => 'required', 'email' => 'email']);
        $this->assertDatabaseCount('external_service_contacts', 0);
        $this->assertDatabaseCount('external_service_providers', 1);
    }

    public function test_contact_parent_cannot_be_changed_even_by_a_direct_model_update(): void
    {
        $contact = ExternalServiceContact::factory()->create();
        $other = ExternalServiceProvider::factory()->create();
        try {
            $contact->update(['external_service_provider_id' => $other->id]);
            $this->fail('Contact moved to another company');
        } catch (ValidationException $exception) {
            $this->assertSame('A contact person cannot be moved to another company.', $exception->errors()['external_service_provider_id'][0]);
        }
        $this->assertSame(0, $other->contacts()->count());
        $this->assertSame(1, Activity::forSubject($contact)->count());
    }

    public function test_company_with_contacts_cannot_be_deleted_in_model_or_table_action(): void
    {
        $contact = ExternalServiceContact::factory()->create();
        $provider = $contact->provider;
        try {
            $provider->delete();
            $this->fail('Company with contacts deleted');
        } catch (ValidationException $exception) {
            $this->assertSame('This service provider still has contact persons. Please remove the contacts first.', $exception->errors()['name'][0]);
        }
        $this->user();
        Livewire::test(ListExternalServiceProviders::class)->callAction(TestAction::make('delete')->table($provider))->assertNotified('Service provider cannot be deleted');
        $this->assertModelExists($provider);
        $this->assertModelExists($contact);
        $this->assertSame(0, Activity::forSubject($provider)->forEvent('deleted')->count());
    }

    public function test_company_without_contacts_can_be_deleted_and_is_audited(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $this->user();
        Livewire::test(ListExternalServiceProviders::class)->callAction(TestAction::make('delete')->table($provider))->assertHasNoActionErrors();
        $this->assertModelMissing($provider);
        $this->assertSame(1, Activity::forSubject($provider)->forEvent('deleted')->count());
    }

    public function test_audit_respects_contact_read_rights_independently_of_company_read_rights(): void
    {
        $contact = ExternalServiceContact::factory()->create();
        $this->user(['ViewAny', 'View'], []);
        $this->assertSame(1, Activity::forSubject($contact->provider)->count());
        $this->assertSame(0, Activity::forSubject($contact)->count());
    }

    public function test_company_and_contact_user_text_is_escaped(): void
    {
        $provider = ExternalServiceProvider::factory()->create(['name' => '<script>alert(1)</script>']);
        $contact = ExternalServiceContact::factory()->for($provider, 'provider')->create(['name' => '<img src=x onerror=alert(2)>']);
        $this->user();
        Livewire::test(ListExternalServiceProviders::class)->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $this->manager($provider)->assertDontSee('<img src=x onerror=alert(2)>', false)->assertSee('&lt;img src=x onerror=alert(2)&gt;', false);
    }

    public function test_super_admin_can_access_company_and_contact_management_without_extra_grants(): void
    {
        $provider = ExternalServiceProvider::factory()->create();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user)->get('/infravo/external-service-providers')->assertOk();
        $this->manager($provider)->assertActionVisible(TestAction::make('create')->table());
    }

    public function test_permission_seeder_is_idempotent_and_creates_no_business_records_or_role_grants(): void
    {
        $this->seed(OperationsPermissionsSeeder::class);
        $this->seed(OperationsPermissionsSeeder::class);
        $this->assertSame(10, Permission::query()->where('name', 'like', '%:ExternalService%')->count());
        $this->assertDatabaseCount('external_service_providers', 0);
        $this->assertDatabaseCount('external_service_contacts', 0);
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('role_has_permissions', 0);
    }
}
