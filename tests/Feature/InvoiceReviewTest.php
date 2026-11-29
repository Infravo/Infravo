<?php

namespace Tests\Feature;

use App\Filament\Resources\InvoiceInboxItems\Pages\ViewInvoiceInboxItem;
use App\InvoiceReview;
use App\Models\Department;
use App\Models\DocumentApproval;
use App\Models\InvoiceInboxItem;
use App\Models\InvoiceRoutingRule;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use App\Notifications\DocumentApprovalNotification;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class InvoiceReviewTest extends TestCase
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

    private function reviewer(): User
    {
        $user = User::factory()->create();
        $role = Role::findOrCreate('document_reviewer', 'web');
        $role->givePermissionTo(Permission::findOrCreate('Review:DocumentApproval', 'web'));
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    private function approver(string $limit = '2500.00'): User
    {
        $title = JobTitle::factory()->withApprovalLimit($limit)->create();
        $user = User::factory()->create();
        $role = Role::findOrCreate('document_approver', 'web');
        $role->givePermissionTo(Permission::findOrCreate('Approve:DocumentApproval', 'web'));
        $user->assignRole($role);
        $user->forceFill(['job_title_id' => $title->id])->saveForAdministration(User::role('super_admin')->firstOrFail());

        return $user->fresh();
    }

    private function invoice(): InvoiceInboxItem
    {
        return InvoiceInboxItem::factory()->create(['status' => 'review', 'extracted_text' => 'Monatliches Webhosting', 'suggested_data' => [
            'supplier_name' => 'Test Hosting GmbH', 'reference' => 'HOST-2026-10', 'net_eur' => '100.00', 'gross_eur' => '119.00',
            'source_currency' => 'EUR', 'issued_on' => '2026-10-01', 'payment_due_on' => '2026-10-15',
        ]]);
    }

    private function data(User $approver, array $override = []): array
    {
        return [...['supplier_name' => 'Test Hosting GmbH', 'reference' => 'HOST-2026-10', 'net_eur' => '100.00', 'gross_eur' => '119.00',
            'source_currency' => 'EUR', 'type' => 'invoice', 'issued_on' => '2026-10-01', 'payment_due_on' => '2026-10-15',
            'cost_center' => 'IT-100', 'approval_target' => 'person', 'approver_id' => $approver->id, 'remember_assignment' => true], ...$override];
    }

    public function test_review_opens_a_prefilled_modal_and_requests_approval_without_a_page_change(): void
    {
        $reviewer = $this->reviewer();
        $approver = $this->approver();
        $item = $this->invoice();

        Livewire::test(ViewInvoiceInboxItem::class, ['record' => $item->id])->mountAction('review')
            ->assertActionMounted('review')->assertActionDataSet(['reference' => 'HOST-2026-10', 'net_eur' => '100.00', 'gross_eur' => '119.00'])
            ->fillForm(['approver_id' => $approver->id, 'cost_center' => 'IT-100', 'note' => 'Am Original geprüft'])
            ->set('mountedActions.0.data.status', 'approved')
            ->callMountedAction()->assertHasNoActionErrors()->assertNoRedirect();

        $document = DocumentApproval::sole();
        $this->assertSame('awaiting_approval', $document->status);
        $this->assertSame($reviewer->id, $document->reviewer_id);
        $this->assertSame($approver->id, $document->approver_id);
        $this->assertSame(10000, $document->net_cents);
        $this->assertSame('Am Original geprüft', $document->it_note);
        $this->assertSame($document->id, $item->fresh()->document_approval_id);
        $this->assertSame('converted', $item->fresh()->status);
        $this->assertSame(1, $document->versions()->count());
        $this->assertDatabaseHas('invoice_routing_rules', ['context' => 'hosting', 'approver_id' => $approver->id, 'confirmation_count' => 1]);
        Notification::assertSentTo($approver, DocumentApprovalNotification::class, fn ($notification): bool => $notification->kind === 'requested');
    }

    public function test_department_resolves_its_own_approver_and_records_the_department_in_the_review_snapshot(): void
    {
        $reviewer = $this->reviewer();
        $lead = $this->approver();
        $other = $this->approver();
        $department = Department::factory()->for($lead, 'approver')->create();
        $item = $this->invoice();

        $document = app(InvoiceReview::class)->request($reviewer, $item, $this->data($other, [
            'approval_target' => 'department', 'department_id' => $department->id,
        ]), $item->sha256, $item->primary_file_id);

        $this->assertSame($lead->id, $document->approver_id);
        $this->assertSame($department->id, $document->department_id);
        $this->assertSame($department->id, $document->review_snapshot['department_id']);
        $rule = InvoiceRoutingRule::sole();
        $this->assertSame($department->id, $rule->department_id);
        $this->assertNull($rule->approver_id);
        Notification::assertSentTo($lead, DocumentApprovalNotification::class);
        Notification::assertNotSentTo($other, DocumentApprovalNotification::class);
    }

    public function test_currency_conversion_keeps_minor_units_and_applies_the_eur_approval_limit(): void
    {
        $this->reviewer();
        $approver = $this->approver('100.00');
        $item = $this->invoice();
        $item->update(['suggested_data' => [...$item->suggested_data, 'source_currency' => 'USD', 'net_eur' => '100.01', 'gross_eur' => '119.01']]);

        Livewire::test(ViewInvoiceInboxItem::class, ['record' => $item->id])->mountAction('review')
            ->assertActionDataSet(['source_net_eur' => '100.01', 'source_gross_eur' => '119.01'])
            ->fillForm(['exchange_rate' => '0.9', 'approver_id' => $approver->id, 'cost_center' => 'IT-100'])
            ->callMountedAction()->assertHasNoActionErrors();

        $document = DocumentApproval::sole();
        $this->assertSame(10001, $document->source_net_cents);
        $this->assertSame(9001, $document->net_cents);
        $this->assertSame(10711, $document->gross_cents);
        $this->assertSame('awaiting_approval', $document->status);
    }

    #[DataProvider('invalidRecipients')]
    public function test_invalid_recipients_cannot_create_an_approval_or_a_learned_rule(string $case): void
    {
        $reviewer = $this->reviewer();
        $approver = $this->approver($case === 'limit' ? '99.99' : '2500.00');
        $item = $this->invoice();
        $data = $this->data($approver);
        if ($case === 'self') {
            $data['approver_id'] = $reviewer->id;
        } elseif ($case === 'unprivileged') {
            $data['approver_id'] = User::factory()->create()->id;
        } elseif ($case === 'inactive_department') {
            $data['approval_target'] = 'department';
            $data['department_id'] = Department::factory()->for($approver, 'approver')->create(['active' => false])->id;
        }

        try {
            app(InvoiceReview::class)->request($reviewer, $item, $data, $item->sha256, null);
            $this->fail('Invalid approval recipient accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($case === 'inactive_department' ? 'department_id' : 'approver_id', $exception->errors());
        }

        $this->assertDatabaseCount('document_approvals', 0);
        $this->assertDatabaseCount('invoice_routing_rules', 0);
        $this->assertNull($item->fresh()->document_approval_id);
        Notification::assertNothingSent();
    }

    public static function invalidRecipients(): array
    {
        return ['self' => ['self'], 'insufficient_limit' => ['limit'], 'unprivileged' => ['unprivileged'], 'inactive_department' => ['inactive_department']];
    }

    public function test_a_changed_original_is_rejected_and_does_not_create_a_document(): void
    {
        $reviewer = $this->reviewer();
        $approver = $this->approver();
        $item = $this->invoice();
        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $item->id])->mountAction('review');
        $item->update(['sha256' => str_repeat('f', 64)]);

        $page->fillForm(['approver_id' => $approver->id, 'cost_center' => 'IT-100'])->callMountedAction()->assertHasActionErrors(['reference']);

        $this->assertDatabaseCount('document_approvals', 0);
        $this->assertDatabaseCount('invoice_routing_rules', 0);
        Notification::assertNothingSent();
    }

    public function test_learning_can_be_disabled_for_a_one_off_invoice(): void
    {
        $reviewer = $this->reviewer();
        $approver = $this->approver();
        $item = $this->invoice();

        $document = app(InvoiceReview::class)->request($reviewer, $item, $this->data($approver, ['remember_assignment' => false]), $item->sha256, null);

        $this->assertSame('awaiting_approval', $document->status);
        $this->assertDatabaseCount('invoice_routing_rules', 0);
        Notification::assertSentTo($approver, DocumentApprovalNotification::class);
    }

    public function test_revoked_reviewer_access_cannot_submit_an_open_modal(): void
    {
        $reviewer = $this->reviewer();
        $approver = $this->approver();
        $item = $this->invoice();
        $page = Livewire::test(ViewInvoiceInboxItem::class, ['record' => $item->id])->mountAction('review')
            ->fillForm(['approver_id' => $approver->id, 'cost_center' => 'IT-100']);
        $reviewer->syncRoles([]);

        $page->callMountedAction()->assertForbidden();

        $this->assertDatabaseCount('document_approvals', 0);
        $this->assertDatabaseCount('invoice_routing_rules', 0);
        Notification::assertNothingSent();
    }

    public function test_unrecognized_required_fields_must_be_completed_before_requesting_approval(): void
    {
        $this->reviewer();
        $item = $this->invoice();
        $item->update(['suggested_data' => []]);

        Livewire::test(ViewInvoiceInboxItem::class, ['record' => $item->id])->mountAction('review')->callMountedAction()
            ->assertHasActionErrors(['supplier_name' => 'required', 'reference' => 'required', 'net_eur',
                'gross_eur', 'issued_on' => 'required', 'payment_due_on' => 'required', 'cost_center' => 'required', 'approver_id' => 'required']);

        $this->assertDatabaseCount('document_approvals', 0);
        $this->assertDatabaseCount('invoice_routing_rules', 0);
        Notification::assertNothingSent();
    }

    public function test_a_duplicate_invoice_does_not_leave_a_partial_conversion_or_retrain_the_assignment(): void
    {
        $reviewer = $this->reviewer();
        $approver = $this->approver();
        $first = $this->invoice();
        app(InvoiceReview::class)->request($reviewer, $first, $this->data($approver), $first->sha256, null);
        $duplicate = $this->invoice();

        try {
            app(InvoiceReview::class)->request($reviewer, $duplicate, $this->data($approver), $duplicate->sha256, null);
            $this->fail('Duplicate invoice accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('reference', $exception->errors());
        }

        $this->assertSame('review', $duplicate->fresh()->status);
        $this->assertNull($duplicate->fresh()->document_approval_id);
        $this->assertDatabaseCount('document_approvals', 1);
        $this->assertSame(1, InvoiceRoutingRule::sole()->confirmation_count);
        Notification::assertSentToTimes($approver, DocumentApprovalNotification::class, 1);
    }
}
