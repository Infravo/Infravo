<?php

namespace Tests\Feature\Api;

use App\Api\ResourceRegistry;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\Department;
use App\Models\DeviceHandover;
use App\Models\DeviceType;
use App\Models\DocumentApproval;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\InvoiceInboxItem;
use App\Models\IpAddress;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Subnet;
use App\Models\Supplier;
use App\Models\SupportTicket;
use App\Models\SupportTicketComment;
use App\Models\Task;
use App\Models\User;
use App\Models\Vulnerability;
use App\Services\Audit\AuditTrail;
use Database\Seeders\SupportPermissionsSeeder;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;

class ApiResourcesTest extends ApiTestCase
{
    /** @return array<string, array{string}> */
    public static function slugs(): array
    {
        return collect(array_keys((new ResourceRegistry)->all()))->mapWithKeys(fn (string $slug): array => [$slug => [$slug]])->all();
    }

    private function seedRecord(string $slug): void
    {
        match ($slug) {
            'assets' => Asset::factory()->create(),
            'suppliers' => Supplier::factory()->create(),
            'ip-addresses' => IpAddress::factory()->create(),
            'software-installations' => SoftwareInstallation::factory()->create(),
            'support-tickets' => SupportTicket::factory()->create(),
            'support-ticket-comments' => SupportTicketComment::factory()->create(),
            'device-types' => DeviceType::factory()->create(),
            'departments' => Department::factory()->create(),
            'service-providers' => ExternalServiceProvider::factory()->create(),
            'service-contacts' => ExternalServiceContact::factory()->create(),
            'contracts' => Contract::factory()->create(),
            'software-products' => SoftwareProduct::factory()->create(),
            'software-licenses' => SoftwareLicense::factory()->create(),
            'subnets' => Subnet::factory()->create(),
            'tasks' => Task::factory()->create(),
            'budgets' => Budget::factory()->create(),
            'budget-lines' => BudgetLine::factory()->create(),
            'budget-expenses' => BudgetExpense::factory()->create(),
            'procurement-requests' => ProcurementRequest::factory()->create(),
            'document-approvals' => DocumentApproval::factory()->create(),
            'invoice-inbox-items' => InvoiceInboxItem::factory()->create(),
            'device-handovers' => DeviceHandover::factory()->create(),
            'advisory-matches' => SoftwareAdvisoryMatch::factory()->create(),
            'vulnerabilities' => Vulnerability::factory()->create(),
            'audit-log' => AuditTrail::record('test.event', 'Testereignis'),
            'users' => null,
        };
    }

    #[DataProvider('slugs')]
    public function test_every_resource_lists_and_shows_a_record_for_an_administrator(string $slug): void
    {
        $this->administrator();
        $this->seedRecord($slug);

        $list = $this->getJson('/api/v1/'.$slug)->assertOk();
        $this->assertGreaterThanOrEqual(1, $list->json('meta.total'));
        $row = $list->json('data.0');
        $this->assertNotEmpty($row);
        $key = $row['id'] ?? $row['seq'];
        $this->getJson('/api/v1/'.$slug.'/'.$key)->assertOk()->assertJsonPath('data.'.(isset($row['id']) ? 'id' : 'seq'), $key);
        $this->assertArrayHasKey($slug, $this->getJson('/api/v1/resources')->assertOk()->json('data'));
    }

    public function test_sensitive_attributes_are_never_part_of_any_response(): void
    {
        $this->administrator();
        SoftwareLicense::factory()->create(['license_key' => 'GEHEIM-LIZENZ-1234']);
        User::factory()->create(['password' => 'geheimes-passwort']);
        Contract::factory()->create();

        foreach (['software-licenses', 'users', 'contracts'] as $slug) {
            $json = $this->getJson('/api/v1/'.$slug)->assertOk()->getContent();
            $this->assertStringNotContainsString('GEHEIM-LIZENZ', $json);
            $this->assertStringNotContainsString('password', $json);
            $this->assertStringNotContainsString('remember_token', $json);
        }
    }

    public function test_master_data_can_be_created_updated_and_deleted(): void
    {
        $this->administrator();
        $supplier = Supplier::factory()->create();
        $product = SoftwareProduct::factory()->create();

        $provider = $this->postJson('/api/v1/service-providers', ['name' => 'IT-Dienst GmbH', 'specialty' => 'Backup'])->assertCreated()->json('data.id');
        $this->postJson('/api/v1/service-contacts', ['external_service_provider_id' => $provider, 'name' => 'Erika Example', 'email' => 'erika@example.test'])->assertCreated();
        $this->patchJson('/api/v1/service-providers/'.$provider, ['phone' => '0123'])->assertOk()->assertJsonPath('data.phone', '0123');

        $license = $this->postJson('/api/v1/software-licenses', ['software_product_id' => $product->id, 'name' => 'Bürolizenz', 'license_type' => 'per_user', 'quantity' => 3, 'pack_size' => 10, 'unit_price_cents' => 14950])
            ->assertCreated()->assertJsonPath('data.seats', 30)->assertJsonPath('data.unit_price_eur', '149.50')->json('data.id');
        $this->deleteJson('/api/v1/software-licenses/'.$license)->assertNoContent();

        $this->postJson('/api/v1/tasks', ['title' => 'Backup prüfen', 'priority' => 'high'])->assertCreated()->assertJsonPath('data.status', 'todo');
        $this->postJson('/api/v1/departments', ['name' => 'Einkauf', 'cost_center' => '4711'])->assertCreated();
        $this->postJson('/api/v1/device-types', ['name' => 'Drucker'])->assertCreated()->assertJsonPath('data.name', 'Drucker');
        $this->postJson('/api/v1/budgets', ['year' => 2031, 'name' => 'IT 2031'])->assertCreated();
        $this->postJson('/api/v1/contracts', ['supplier_id' => $supplier->id, 'name' => 'Maintenance', 'contract_number' => 'V-1', 'provider' => 'Nordwind', 'type' => 'support', 'status' => 'active', 'starts_on' => '2026-01-01', 'billing_interval' => 'yearly', 'amount_cents' => 100000])->assertCreated();
    }

    public function test_read_only_resources_refuse_every_write(): void
    {
        $this->administrator();
        foreach (['procurement-requests', 'document-approvals', 'invoice-inbox-items', 'device-handovers', 'advisory-matches', 'audit-log', 'users'] as $slug) {
            $this->postJson('/api/v1/'.$slug, ['title' => 'x'])->assertStatus(405);
            $this->patchJson('/api/v1/'.$slug.'/1', ['title' => 'x'])->assertStatus(405);
            $this->deleteJson('/api/v1/'.$slug.'/1')->assertStatus(405);
        }
    }

    public function test_only_manual_software_installations_are_writable(): void
    {
        $this->administrator();
        $product = SoftwareProduct::factory()->create();
        $asset = Asset::factory()->create();

        $id = $this->postJson('/api/v1/software-installations', ['software_product_id' => $product->id, 'asset_id' => $asset->id, 'version' => ' 9.1 '])
            ->assertCreated()->assertJsonPath('data.source', 'manual')->assertJsonPath('data.version', '9.1')->json('data.id');
        $this->patchJson('/api/v1/software-installations/'.$id, ['version' => '9.2'])->assertOk()->assertJsonPath('data.version', '9.2');
        $this->patchJson('/api/v1/software-installations/'.$id, ['software_product_id' => 5])->assertUnprocessable();
        $this->postJson('/api/v1/software-installations', ['version' => '1'])->assertUnprocessable()->assertJsonValidationErrors(['software_product_id']);

        $intune = SoftwareInstallation::factory()->create(['source' => 'intune', 'software_product_id' => $product->id]);
        $this->patchJson('/api/v1/software-installations/'.$intune->id, ['version' => 'x'])->assertForbidden();
        $this->deleteJson('/api/v1/software-installations/'.$intune->id)->assertForbidden();
        $this->deleteJson('/api/v1/software-installations/'.$id)->assertNoContent();
    }

    public function test_tickets_can_be_created_with_devices_and_software_and_commented(): void
    {
        $this->seed(SupportPermissionsSeeder::class);
        $admin = $this->administrator();
        $asset = Asset::factory()->create();
        $software = SoftwareProduct::factory()->create();
        Notification::fake();

        $id = $this->postJson('/api/v1/support-tickets', ['subject' => 'Drucker defekt', 'description' => '<p>Kein Papiereinzug.</p>', 'category' => 'technical', 'priority' => 'high',
            'asset_ids' => [$asset->id], 'software_ids' => [$software->id]])
            ->assertCreated()->assertJsonPath('data.status', 'new')->assertJsonPath('data.requester_id', $admin->id)
            ->assertJsonPath('data.asset_ids', [$asset->id])->assertJsonPath('data.software_ids', [$software->id])->assertJsonPath('data.number', fn (string $number): bool => str_starts_with($number, 'SUP-'))
            ->json('data.id');

        $this->patchJson('/api/v1/support-tickets/'.$id, ['status' => 'in_progress', 'software_ids' => []])->assertOk()
            ->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.software_ids', []);
        $this->patchJson('/api/v1/support-tickets/'.$id, ['subject' => 'Anderer Betreff'])->assertUnprocessable()->assertJsonValidationErrors(['subject']);
        $this->patchJson('/api/v1/support-tickets/'.$id, ['approval_status' => 'approved'])->assertUnprocessable();

        $this->postJson('/api/v1/support-ticket-comments', ['support_ticket_id' => $id, 'body' => '<p>Wir kümmern uns.</p>'])
            ->assertCreated()->assertJsonPath('data.is_agent', true)->assertJsonPath('data.author_id', $admin->id);
        $this->getJson('/api/v1/support-ticket-comments?filter[support_ticket_id]='.$id)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/support-ticket-comments', ['support_ticket_id' => $id, 'body' => ''])->assertUnprocessable()->assertJsonValidationErrors(['body']);
        $this->patchJson('/api/v1/support-ticket-comments/1', ['body' => 'x'])->assertStatus(405);
        $this->deleteJson('/api/v1/support-ticket-comments/1')->assertStatus(405);
    }

    public function test_tickets_of_other_requesters_stay_hidden_from_users_without_the_read_all_right(): void
    {
        $this->seed(SupportPermissionsSeeder::class);
        $this->enableApi();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'), Role::findOrCreate('support_user', 'web'));
        Sanctum::actingAs($user, ['read']);
        $own = SupportTicket::factory()->create(['requester_id' => $user->id]);
        $foreign = SupportTicket::factory()->create();

        $ids = collect($this->getJson('/api/v1/support-tickets')->json('data'))->pluck('id')->all();
        $this->assertContains($own->id, $ids);
        $this->assertNotContains($foreign->id, $ids);
        $this->getJson('/api/v1/support-tickets/'.$foreign->id)->assertNotFound();
    }

    public function test_row_level_scopes_of_documents_and_procurement_apply(): void
    {
        $this->limitedUser(['ViewAny:ProcurementRequest', 'View:ProcurementRequest', 'ViewAny:DocumentApproval', 'View:DocumentApproval'], ['read']);
        ProcurementRequest::factory()->create();
        DocumentApproval::factory()->create();

        foreach (['procurement-requests', 'document-approvals'] as $slug) {
            $response = $this->getJson('/api/v1/'.$slug);
            $this->assertContains($response->status(), [200, 403]);
            if ($response->status() === 200) {
                $this->assertSame(0, $response->json('meta.total'), $slug.' shows other users\' records without permission to read all.');
            }
        }
    }
}
