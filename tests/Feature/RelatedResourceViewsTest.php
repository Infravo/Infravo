<?php

namespace Tests\Feature;

use App\Filament\Resources\Assets\Pages\ViewAsset;
use App\Filament\Resources\Assets\RelationManagers\ContractsRelationManager;
use App\Filament\Resources\Assets\RelationManagers\HandoversRelationManager;
use App\Filament\Resources\Assets\RelationManagers\TasksRelationManager;
use App\Filament\Resources\Assets\RelationManagers\TicketsRelationManager;
use App\Filament\Resources\Suppliers\Pages\ViewSupplier;
use App\Filament\Resources\Suppliers\RelationManagers\AssetsRelationManager as SupplierAssets;
use App\Filament\Resources\Suppliers\RelationManagers\ContractsRelationManager as SupplierContracts;
use App\Filament\Resources\Suppliers\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Suppliers\RelationManagers\ProcurementItemsRelationManager;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\AssetsRelationManager as UserAssets;
use App\Models\Asset;
use App\Models\Contract;
use App\Models\DeviceHandover;
use App\Models\DocumentApproval;
use App\Models\ProcurementRequest;
use App\Models\ProcurementRequestItem;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupportTicket;
use App\Models\Task;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class RelatedResourceViewsTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(string $role = 'super_admin', array $permissions = []): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    public function test_supplier_relations_show_only_its_own_assets_and_contracts_with_read_only_actions(): void
    {
        $this->signIn();
        $supplier = Supplier::factory()->create();
        $other = Supplier::factory()->create();
        $asset = Asset::factory()->for($supplier)->create();
        $foreignAsset = Asset::factory()->for($other)->create();
        $contract = Contract::factory()->for($supplier)->create();
        $foreignContract = Contract::factory()->for($other)->create();

        Livewire::test(SupplierAssets::class, ['ownerRecord' => $supplier, 'pageClass' => ViewSupplier::class])
            ->assertOk()->assertCanSeeTableRecords([$asset])->assertCanNotSeeTableRecords([$foreignAsset])
            ->assertTableActionDoesNotExist('edit')->assertTableActionDoesNotExist('delete')->assertTableActionExists('view');
        Livewire::test(SupplierContracts::class, ['ownerRecord' => $supplier, 'pageClass' => ViewSupplier::class])
            ->assertOk()->assertCanSeeTableRecords([$contract])->assertCanNotSeeTableRecords([$foreignContract]);
    }

    public function test_asset_detail_lists_contracts_tickets_and_tasks_with_a_visible_task_title(): void
    {
        $this->signIn();
        $asset = Asset::factory()->create();
        $other = Asset::factory()->create();
        $contract = Contract::factory()->for($asset)->create();
        $foreignContract = Contract::factory()->for($other)->create();
        $ticket = SupportTicket::factory()->create();
        $foreignTicket = SupportTicket::factory()->create();
        $ticket->assets()->attach($asset);
        $foreignTicket->assets()->attach($other);
        $task = Task::factory()->create(['title' => 'Reparatur organisieren']);
        $foreignTask = Task::factory()->create();
        $task->assets()->attach($asset);
        $foreignTask->assets()->attach($other);

        $this->get('/infravo/assets/'.$asset->id)->assertOk();
        Livewire::test(ContractsRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
            ->assertOk()->assertCanSeeTableRecords([$contract])->assertCanNotSeeTableRecords([$foreignContract]);
        Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
            ->assertOk()->assertCanSeeTableRecords([$ticket])->assertCanNotSeeTableRecords([$foreignTicket]);
        Livewire::test(TasksRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
            ->assertOk()->assertCanSeeTableRecords([$task])->assertSee('Reparatur organisieren')->assertCanNotSeeTableRecords([$foreignTask])
            ->assertSee('Create task');
    }

    public function test_asset_detail_lists_its_handovers_without_an_ambiguous_sort_column(): void
    {
        $this->signIn();
        $asset = Asset::factory()->create();
        $handover = DeviceHandover::factory()->create();
        $foreignHandover = DeviceHandover::factory()->create();
        $handover->assets()->attach($asset);
        $foreignHandover->assets()->attach(Asset::factory()->create());

        $this->get('/infravo/assets/'.$asset->id)->assertOk();
        DB::enableQueryLog();
        Livewire::test(HandoversRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
            ->assertOk()->assertCanSeeTableRecords([$handover])->assertCanNotSeeTableRecords([$foreignHandover]);

        $listing = collect(DB::getQueryLog())->pluck('query')->first(fn (string $sql): bool => str_contains($sql, 'asset_device_handover') && str_contains($sql, 'order by'));
        $this->assertNotNull($listing);
        $this->assertStringNotContainsString(' `id` desc', str_replace('"', '`', $listing), 'MySQL lehnt die mehrdeutige Spalte id in der Join-Abfrage ab.');
    }

    public function test_asset_ticket_list_keeps_the_pivot_join_out_of_the_sorted_query(): void
    {
        $this->signIn();
        $asset = Asset::factory()->create();
        $ticket = SupportTicket::factory()->create();
        $ticket->assets()->attach($asset);

        DB::enableQueryLog();
        Livewire::test(TicketsRelationManager::class, ['ownerRecord' => $asset, 'pageClass' => ViewAsset::class])
            ->assertOk()->assertCanSeeTableRecords([$ticket]);

        $listing = collect(DB::getQueryLog())->pluck('query')->first(fn (string $sql): bool => str_contains($sql, 'asset_support_ticket') && str_contains($sql, 'order by'));
        $this->assertNotNull($listing);
        $outer = (string) preg_replace('/\((?:[^()]++|(?R))*\)/', '()', $listing);
        $this->assertStringNotContainsString('join', $outer, 'Pivot-Spalten wie updated_at machen die Sortierung unter MySQL mehrdeutig.');
    }

    public function test_user_detail_lists_only_assigned_devices(): void
    {
        $this->signIn();
        $employee = User::factory()->create();
        $own = Asset::factory()->create(['assigned_user_id' => $employee->id]);
        $other = Asset::factory()->create();

        Livewire::test(UserAssets::class, ['ownerRecord' => $employee, 'pageClass' => ViewUser::class])
            ->assertOk()->assertCanSeeTableRecords([$own])->assertCanNotSeeTableRecords([$other]);
    }

    public function test_supplier_view_does_not_bypass_document_accounting_scope(): void
    {
        Storage::fake('document-approvals');
        $admin = $this->signIn();
        $supplier = Supplier::factory()->create();
        $document = DocumentApproval::factory()->invoice()->create(['supplier_id' => $supplier->id, 'created_by_id' => $admin->id]);
        $private = DocumentApproval::factory()->invoice()->create(['supplier_id' => $supplier->id, 'created_by_id' => $admin->id]);
        $accountant = $this->signIn('document_accounting', ['Account:DocumentApproval', 'ViewAny:Supplier', 'View:Supplier']);
        DB::table('document_approvals')->where('id', $document->id)->update(['accountant_id' => $accountant->id, 'status' => 'handed_over']);

        Livewire::test(DocumentsRelationManager::class, ['ownerRecord' => $supplier, 'pageClass' => ViewSupplier::class])
            ->assertOk()->assertCanSeeTableRecords([$document])->assertCanNotSeeTableRecords([$private])->assertDontSee($private->reference);
    }

    public function test_supplier_procurement_list_uses_supplier_items_and_authorizes_the_parent_request(): void
    {
        $admin = $this->signIn();
        $supplier = Supplier::factory()->create();
        $other = Supplier::factory()->create();
        $request = ProcurementRequest::open($admin, ['title' => 'Lieferanteneinkauf'], [ProcurementRequestItem::factory()->raw(['supplier_id' => $supplier->id])]);
        $foreign = ProcurementRequest::open($admin, ['title' => 'Anderer Lieferant'], [ProcurementRequestItem::factory()->raw(['supplier_id' => $other->id])]);

        Livewire::test(ProcurementItemsRelationManager::class, ['ownerRecord' => $supplier, 'pageClass' => ViewSupplier::class])
            ->assertOk()->assertCanSeeTableRecords($request->items)->assertCanNotSeeTableRecords($foreign->items)->assertTableActionExists('open');
    }

    public function test_related_lists_are_hidden_and_direct_mount_is_forbidden_without_target_permissions(): void
    {
        $this->signIn();
        $supplier = Supplier::factory()->create();
        $asset = Asset::factory()->for($supplier)->create();
        $this->signIn('panel_user', ['ViewAny:Supplier', 'View:Supplier']);
        $this->assertFalse(SupplierAssets::canViewForRecord($supplier, ViewSupplier::class));

        $this->get('/infravo/suppliers/'.$supplier->id)->assertOk()->assertDontSee($asset->asset_tag);
        Livewire::test(SupplierAssets::class, ['ownerRecord' => $supplier, 'pageClass' => ViewSupplier::class])->assertForbidden();
    }
}
