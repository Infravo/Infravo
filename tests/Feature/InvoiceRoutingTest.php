<?php

namespace Tests\Feature;

use App\InvoiceExtractor;
use App\InvoiceReview;
use App\InvoiceRouting;
use App\Jobs\AnalyzeInvoice;
use App\Models\Department;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\InvoiceRoutingRule;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvoiceRoutingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('invoice-inbox');
        Storage::fake('domain-attachments');
        Notification::fake();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);

        return $user;
    }

    private function approver(User $administrator): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $title = JobTitle::factory()->withApprovalLimit()->create();
        $user->forceFill(['job_title_id' => $title->id])->saveForAdministration($administrator);

        return $user->fresh();
    }

    private function invoice(string $reference = 'HOST-10', array $overrides = []): InvoiceInboxItem
    {
        return InvoiceInboxItem::factory()->create([...['status' => 'review', 'extracted_text' => 'Webhosting Monatsrechnung', 'suggested_data' => [
            'supplier_name' => 'Hosting Beispiel GmbH', 'reference' => $reference, 'net_eur' => '100.00', 'gross_eur' => '119.00',
            'source_currency' => 'EUR', 'issued_on' => '2026-10-01', 'payment_due_on' => '2026-10-15',
        ]], ...$overrides]);
    }

    private function confirm(User $actor, User $approver, InvoiceInboxItem $item, ?Department $department = null): DocumentApproval
    {
        return app(InvoiceReview::class)->request($actor, $item, [
            ...$item->suggested_data, 'type' => 'invoice', 'cost_center' => 'IT-100', 'remember_assignment' => true,
            'approval_target' => $department === null ? 'person' : 'department', 'department_id' => $department?->id, 'approver_id' => $approver->id,
        ], $item->sha256, $item->primary_file_id);
    }

    public function test_confirmed_hosting_assignment_is_reused_after_analysis_without_automatically_creating_an_approval(): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $department = Department::factory()->for($approver, 'approver')->create(['name' => 'IT', 'cost_center' => 'IT-100']);
        $this->confirm($actor, $approver, $this->invoice(), $department);
        $next = $this->invoice('HOST-11', ['status' => 'received']);
        $data = [...$next->suggested_data, 'net_eur' => '120.00', 'gross_eur' => '142.80'];
        $this->mock(InvoiceExtractor::class)->shouldReceive('extract')->once()->andReturn([
            'method' => 'PDF-Text', 'text' => 'Webhosting Monatsrechnung November 2026', 'data' => $data,
        ]);

        (new AnalyzeInvoice($next->id))->handle(app(InvoiceExtractor::class));

        $next->refresh();
        $this->assertSame('review', $next->status);
        $this->assertSame($department->id, $next->department_id);
        $this->assertSame($approver->id, $next->suggested_approver_id);
        $this->assertNotNull($next->routing_rule_id);
        $this->assertNull($next->document_approval_id);
        $this->assertDatabaseCount('document_approvals', 1);
        $defaults = app(InvoiceReview::class)->defaults($actor, $next);
        $this->assertSame('department', $defaults['approval_target']);
        $this->assertSame($department->id, $defaults['department_id']);
        $this->assertSame('IT-100', $defaults['cost_center']);
        $this->assertSame('120.00', $defaults['net_eur']);
    }

    #[DataProvider('mismatches')]
    public function test_supplier_service_and_currency_must_match_a_confirmed_assignment(string $mismatch): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $this->confirm($actor, $approver, $this->invoice());
        $next = $this->invoice('HOST-11');
        if ($mismatch === 'supplier') {
            $next->update(['suggested_data' => [...$next->suggested_data, 'supplier_name' => 'Andere Firma GmbH']]);
        } elseif ($mismatch === 'service') {
            $next->update(['extracted_text' => 'Lieferung Notebook und Dockingstation']);
        } else {
            $next->update(['suggested_data' => [...$next->suggested_data, 'source_currency' => 'USD']]);
        }

        app(InvoiceRouting::class)->apply($next);

        $this->assertNull($next->fresh()->routing_rule_id);
        $this->assertNull($next->fresh()->suggested_approver_id);
        $this->assertNull($next->fresh()->department_id);
    }

    public static function mismatches(): array
    {
        return ['different supplier' => ['supplier'], 'different service' => ['service'], 'different currency' => ['currency']];
    }

    #[DataProvider('invalidatedAssignments')]
    public function test_stale_authority_or_an_inactive_assignment_is_not_reused(string $change): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $department = Department::factory()->for($approver, 'approver')->create();
        $this->confirm($actor, $approver, $this->invoice(), $department);
        $next = $this->invoice('HOST-11');
        if ($change === 'department') {
            $department->update(['active' => false]);
        } elseif ($change === 'role') {
            $approver->syncRoles([]);
        } elseif ($change === 'limit') {
            $approver->jobTitle->saveForAdministration($actor, ['approval_limit_eur' => '99.99']);
        } else {
            InvoiceRoutingRule::sole()->update(['active' => false]);
        }

        app(InvoiceRouting::class)->apply($next);

        $this->assertNull($next->fresh()->routing_rule_id);
        $this->assertNull($next->fresh()->department_id);
        $this->assertSame('person', app(InvoiceReview::class)->defaults($actor, $next)['approval_target']);
    }

    public static function invalidatedAssignments(): array
    {
        return ['department disabled' => ['department'], 'permission revoked' => ['role'], 'limit reduced' => ['limit'], 'rule disabled' => ['rule']];
    }

    public function test_a_department_uses_its_current_lead_and_learning_cannot_suggest_self_approval(): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $replacement = $this->approver($actor);
        $department = Department::factory()->for($approver, 'approver')->create();
        $this->confirm($actor, $approver, $this->invoice(), $department);
        $department->update(['approver_id' => $replacement->id]);
        $next = $this->invoice('HOST-11');

        $suggestion = app(InvoiceRouting::class)->suggest($next, $actor);

        $this->assertSame($replacement->id, $suggestion['approver_id']);
        $this->assertNull(app(InvoiceRouting::class)->suggest($next, $replacement));
    }

    public function test_a_confirmed_correction_updates_the_existing_rule_instead_of_adding_conflicting_rules(): void
    {
        $actor = $this->administrator();
        $first = $this->approver($actor);
        $second = $this->approver($actor);
        $this->confirm($actor, $first, $this->invoice());

        $this->confirm($actor, $second, $this->invoice('HOST-11'));

        $this->assertDatabaseCount('invoice_routing_rules', 1);
        $rule = InvoiceRoutingRule::sole();
        $this->assertSame($second->id, $rule->approver_id);
        $this->assertSame(2, $rule->confirmation_count);
        $this->assertSame($actor->id, $rule->confirmed_by_id);
    }

    public function test_departments_and_learned_rules_are_administered_only_by_administrators(): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $department = Department::factory()->for($approver, 'approver')->create();
        $this->confirm($actor, $approver, $this->invoice(), $department);
        $this->get('/infravo/departments')->assertOk()->assertSee('Departments');
        $this->get('/infravo/invoice-routing-rules')->assertOk()->assertSee('Invoice routing rules');
        $employee = User::factory()->create();
        $employee->assignRole(Role::findOrCreate('panel_user', 'web'));
        $this->actingAs($employee);

        $this->get('/infravo/departments')->assertForbidden();
        $this->get('/infravo/invoice-routing-rules')->assertForbidden();
        $this->assertFalse(Gate::forUser($employee)->allows('update', $department));
        $this->assertFalse(Gate::forUser($employee)->allows('update', InvoiceRoutingRule::sole()));
    }

    public function test_a_used_department_cannot_be_deleted_but_can_be_deactivated(): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $department = Department::factory()->for($approver, 'approver')->create();
        $this->confirm($actor, $approver, $this->invoice(), $department);

        try {
            $department->delete();
            $this->fail('Used department deleted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('name', $exception->errors());
        }
        $department->update(['active' => false]);

        $this->assertModelExists($department);
        $this->assertFalse($department->fresh()->active);
    }

    public function test_an_administrator_disabled_rule_stays_disabled_after_a_further_confirmation(): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $this->confirm($actor, $approver, $this->invoice());
        InvoiceRoutingRule::sole()->update(['active' => false]);

        $this->confirm($actor, $approver, $this->invoice('HOST-11'));

        $this->assertFalse(InvoiceRoutingRule::sole()->active);
        $this->assertNull(app(InvoiceRouting::class)->suggest($this->invoice('HOST-12'), $actor));
    }

    public function test_reprocessing_the_same_confirmed_document_does_not_count_as_another_confirmation(): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $item = $this->invoice();
        $document = $this->confirm($actor, $approver, $item);

        app(InvoiceRouting::class)->remember($actor, $item->fresh(), $document);

        $this->assertDatabaseCount('invoice_routing_rules', 1);
        $this->assertSame(1, InvoiceRoutingRule::sole()->confirmation_count);
    }
}
