<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\CreateAsset;
use App\Filament\Resources\Contracts\Pages\CreateContract;
use App\Filament\Resources\DocumentApprovals\Pages\CreateDocumentApproval;
use App\Filament\Resources\ProcurementRequests\Pages\CreateProcurementRequest;
use App\Filament\Resources\Suppliers\Pages\CreateSupplier;
use App\Filament\Resources\Suppliers\Pages\EditSupplier;
use App\Models\Asset;
use App\Models\Contract;
use App\Models\DocumentApproval;
use App\Models\ProcurementRequest;
use App\Models\ProcurementRequestItem;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\ProcurementPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class SuppliersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        Storage::fake('domain-attachments');
        Notification::fake();
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    public function test_supplier_crud_is_german_validated_and_audited(): void
    {
        $this->administrator();
        $this->get('/infravo/suppliers')->assertOk()->assertSee('Suppliers')->assertSee('No suppliers yet');
        Livewire::test(CreateSupplier::class)->fillForm(['name' => '  Beispiel IT GmbH  ', 'vat_id' => 'DE123456789', 'customer_number' => 'K-12', 'contact_name' => 'Alex Beispiel', 'email' => 'office@example.test', 'phone' => '+49 30 100', 'address' => 'Testweg 1', 'website' => 'https://example.test', 'note' => 'Rahmenvertrag vorhanden.'])
            ->call('create')->assertHasNoFormErrors();
        $supplier = Supplier::sole();
        $this->assertSame('Beispiel IT GmbH', $supplier->name);
        $this->assertSame('K-12', $supplier->customer_number);
        Livewire::test(EditSupplier::class, ['record' => $supplier->id])->fillForm(['name' => 'Beispiel IT Services', 'note' => '  '])->call('save')->assertHasNoFormErrors();
        $this->assertNull($supplier->fresh()->note);
        $this->assertSame('Beispiel IT Services', $supplier->fresh()->name);
        $this->assertSame('Beispiel IT GmbH', Activity::forSubject($supplier)->forEvent('updated')->sole()->attribute_changes['old']['name']);
        $this->get('/infravo/suppliers/'.$supplier->id)->assertOk()->assertSee('Change history')->assertSee('Alex Beispiel');
        $supplier->delete();
        $this->assertModelMissing($supplier);
    }

    public function test_employees_and_baseline_panel_users_cannot_access_supplier_data(): void
    {
        $supplier = Supplier::factory()->create();
        $this->get('/infravo/suppliers')->assertRedirect('/infravo/login');
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);
        $this->get('/infravo/suppliers')->assertForbidden();
        $this->get('/infravo/suppliers/'.$supplier->id)->assertForbidden();
        $this->get('/infravo/suppliers/create')->assertForbidden();
    }

    public function test_duplicate_supplier_names_and_invalid_contacts_are_rejected(): void
    {
        $this->administrator();
        $supplier = Supplier::factory()->create();
        $form = Livewire::test(CreateSupplier::class)->fillForm(['name' => $supplier->name, 'email' => 'not-an-email'])->call('create')->assertHasFormErrors(['name', 'email']);
        $this->assertSame(['The Company name has already been taken.'], $form->errors()->get('data.name'));
        $this->assertSame(['The E-mail field must be a valid email address.'], $form->errors()->get('data.email'));
        $this->assertDatabaseCount('suppliers', 1);
        Livewire::test(CreateSupplier::class)->fillForm(['name' => ''])->call('create')->assertSee('The Company name field is required.');
    }

    public function test_optional_supplier_selects_are_preloaded_and_fill_existing_name_fields(): void
    {
        $this->administrator();
        $supplier = Supplier::factory()->create(['name' => 'Lieferant Beispiel GmbH']);
        foreach ([CreateContract::class => 'provider', CreateDocumentApproval::class => 'supplier_name'] as $page => $nameField) {
            Livewire::test($page)->assertFormFieldExists('supplier_id', fn (Select $field): bool => $field->isPreloaded() && ! $field->isRequired())
                ->set('data.supplier_id', $supplier->id)->assertFormSet([$nameField => $supplier->name]);
        }
        Livewire::test(CreateAsset::class)->assertFormFieldExists('supplier_id');
        $procurement = Livewire::test(CreateProcurementRequest::class);
        $key = array_key_first($procurement->get('data.items'));
        $procurement->set('data.items.'.$key.'.supplier_id', $supplier->id)->assertFormSet(['items.'.$key.'.vendor_name' => $supplier->name]);
    }

    public function test_relations_persist_without_rewriting_historical_provider_names_on_supplier_rename(): void
    {
        $admin = $this->administrator();
        $supplier = Supplier::factory()->create(['name' => 'Alter Firmenname GmbH']);
        $contract = Contract::factory()->create(['supplier_id' => $supplier->id, 'provider' => $supplier->name]);
        $asset = Asset::factory()->create(['supplier_id' => $supplier->id]);
        $document = DocumentApproval::factory()->create(['created_by_id' => $admin->id, 'supplier_id' => $supplier->id, 'supplier_name' => $supplier->name]);
        $fingerprint = DocumentApproval::fingerprint($document->snapshot());
        $supplier->update(['name' => 'Neuer Firmenname GmbH']);
        $this->assertSame($supplier->id, $asset->supplier->id);
        $this->assertSame($supplier->id, $contract->supplier->id);
        $this->assertSame('Alter Firmenname GmbH', $contract->fresh()->provider);
        $this->assertSame('Alter Firmenname GmbH', $document->fresh()->supplier_name);
        $this->assertSame($fingerprint, DocumentApproval::fingerprint($document->fresh()->snapshot()));
        $this->expectException(ValidationException::class);
        $supplier->delete();
    }

    public function test_procurement_supplier_references_persist_and_can_be_cleared(): void
    {
        $admin = $this->administrator();
        $supplier = Supplier::factory()->create();
        $item = ProcurementRequestItem::factory()->raw(['supplier_id' => $supplier->id, 'vendor_name' => $supplier->name]);
        $request = ProcurementRequest::open($admin, ['title' => 'Beschaffung'], [$item]);
        $this->assertSame($supplier->id, $request->items()->sole()->supplier->id);
        $revision = $request->revision;
        $request->revise($admin, [], [[...$item, 'supplier_id' => null]], $request->revision);
        $this->assertNull($request->items()->sole()->supplier_id);
        $this->assertGreaterThan($revision, $request->revision);
        $this->assertNull($request->statusLogs()->latest('id')->first()->meta['items'][0]['supplier_id']);
    }

    public function test_requesters_cannot_forge_supplier_links_and_omitted_links_survive_permission_loss(): void
    {
        $admin = $this->administrator();
        $supplier = Supplier::factory()->create();
        $this->seed(ProcurementPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole([Role::findOrCreate('procurement_requester', 'web'), Role::findOrCreate('panel_user', 'web')]);
        foreach (['ViewAny:Supplier', 'View:Supplier'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $request = ProcurementRequest::open($user, ['title' => 'Beschaffung'], [ProcurementRequestItem::factory()->raw(['supplier_id' => $supplier->id])]);
        $user->revokePermissionTo(['ViewAny:Supplier', 'View:Supplier']);
        try {
            ProcurementRequest::open($user, ['title' => 'Manipuliert'], [ProcurementRequestItem::factory()->raw(['supplier_id' => $supplier->id])]);
            $this->fail('Unauthorized supplier link was accepted.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
        $item = $request->items()->sole();
        $request->revise($user, [], [ProcurementRequestItem::factory()->raw(['id' => $item->id])], $request->revision);
        $this->assertSame($supplier->id, $request->items()->sole()->supplier_id);
    }

    public function test_missing_supplier_aborts_procurement_and_linked_suppliers_cannot_be_deleted(): void
    {
        $admin = $this->administrator();
        try {
            ProcurementRequest::open($admin, ['title' => 'Unbekannter Lieferant'], [ProcurementRequestItem::factory()->raw(['supplier_id' => 999999])]);
            $this->fail('Missing supplier was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items.0.supplier_id', $exception->errors());
        }
        $this->assertDatabaseCount('procurement_requests', 0);
        $supplier = Supplier::factory()->create();
        ProcurementRequest::open($admin, ['title' => 'Beschaffung'], [ProcurementRequestItem::factory()->raw(['supplier_id' => $supplier->id])]);
        $this->expectException(ValidationException::class);
        $supplier->delete();
    }

    public function test_supplier_reference_requires_permission_on_contract_model_writes_too(): void
    {
        $supplier = Supplier::factory()->create();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($user);
        $this->expectException(AuthorizationException::class);
        Contract::factory()->create(['supplier_id' => $supplier->id]);
    }
}
