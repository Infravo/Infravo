<?php

namespace Tests\Feature;

use App\Filament\Resources\ProcurementRequests\Pages\CreateProcurementRequest;
use App\Filament\Resources\ProcurementRequests\Pages\EditProcurementRequest;
use App\Filament\Resources\ProcurementRequests\Pages\ViewProcurementRequest;
use App\Filament\Support\Resources\ProcurementRequests\Pages\EditProcurementRequest as SupportEditProcurementRequest;
use App\Filament\Support\Resources\ProcurementRequests\Pages\ViewProcurementRequest as SupportViewProcurementRequest;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\JobTitle;
use App\Models\ProcurementRequest;
use App\Models\ProcurementRequestItem;
use App\Models\Role;
use App\Models\User;
use App\Notifications\ProcurementNotification;
use Database\Seeders\ProcurementPermissionsSeeder;
use Database\Seeders\SupportPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProcurementBudgetReferenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    public function test_positions_can_reference_different_annual_budget_lines_or_remain_unassigned(): void
    {
        $actor = $this->administrator();
        $first = BudgetLine::factory()->for(Budget::factory()->create(['year' => 2026]))->create();
        $second = BudgetLine::factory()->for(Budget::factory()->create(['year' => 2027]))->create();

        $request = ProcurementRequest::open($actor, ['title' => 'Jahresplanung'], [
            $this->item(['budget_line_id' => $first->id]), $this->item(['budget_line_id' => $second->id]), $this->item(),
        ]);

        $this->assertSame([$first->id, $second->id, null], $request->items()->pluck('budget_line_id')->all());
        $this->assertSame(30000, $request->total_cents);
        $this->assertSame(0, $first->fresh()->actualCents());
        $this->assertDatabaseCount('budget_expenses', 0);
    }

    public function test_infravo_form_preloads_budget_labels_and_saves_optional_references_on_create_and_edit(): void
    {
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $line = BudgetLine::factory()->for(Budget::factory()->create(['year' => 2026]))->create(['code' => 'IT-NETZ', 'name' => 'Netzwerkmodernisierung']);
        $this->actingAs($actor);
        $page = Livewire::test(CreateProcurementRequest::class);
        $key = array_key_first($page->get('data.items'));
        $page->assertFormFieldExists('items.'.$key.'.budget_line_id', function (Select $field) use ($line): bool {
            $this->assertTrue($field->isPreloaded());
            $this->assertFalse($field->isRequired());
            $this->assertSame('2026 · IT-NETZ · Netzwerkmodernisierung', $field->getOptions()[$line->id]);

            return true;
        })->fillForm(['title' => 'WLAN erneuern', 'approver_id' => $approver->id, 'items' => [$this->item(['budget_line_id' => $line->id])]])
            ->call('create')->assertHasNoFormErrors();
        $request = ProcurementRequest::sole();
        $this->assertSame($line->id, $request->items()->sole()->budget_line_id);
        Livewire::test(ViewProcurementRequest::class, ['record' => $request->id])->assertSee('Budget 2026 · IT-NETZ · Netzwerkmodernisierung');
        $edit = Livewire::test(EditProcurementRequest::class, ['record' => $request->id]);
        $key = array_key_first($edit->get('data.items'));

        $edit->set('data.items.'.$key.'.budget_line_id', null)->call('save')->assertHasNoFormErrors();

        $this->assertNull($request->items()->sole()->budget_line_id);
    }

    public function test_unknown_budget_references_abort_the_entire_request(): void
    {
        $actor = $this->administrator();
        $line = BudgetLine::factory()->create();

        try {
            ProcurementRequest::open($actor, ['title' => 'Ungültige Planung'], [$this->item(['budget_line_id' => $line->id]), $this->item(['budget_line_id' => 999999])]);
            $this->fail('Unknown budget position was accepted');
        } catch (ValidationException $exception) {
            $this->assertSame('Please select an existing budget line.', $exception->errors()['items.1.budget_line_id'][0]);
        }

        $this->assertDatabaseCount('procurement_requests', 0);
        $this->assertDatabaseCount('procurement_request_items', 0);
    }

    public function test_non_integer_budget_references_are_rejected_before_conversion(): void
    {
        $actor = $this->administrator();
        $line = BudgetLine::factory()->create();

        try {
            ProcurementRequest::open($actor, ['title' => 'Ungültige Referenz'], [$this->item(['budget_line_id' => $line->id.' OR 1=1'])]);
            $this->fail('Invalid budget identifier was accepted');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items.0.budget_line_id', $exception->errors());
        }

        $this->assertDatabaseCount('procurement_requests', 0);
    }

    public function test_users_without_budget_access_cannot_assign_a_forged_reference(): void
    {
        $line = BudgetLine::factory()->create();
        $actor = $this->requester();

        try {
            ProcurementRequest::open($actor, ['title' => 'Unzulässige Zuordnung'], [$this->item(['budget_line_id' => $line->id])]);
            $this->fail('Unauthorized budget reference was accepted');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseCount('procurement_requests', 0);
        $this->assertDatabaseCount('procurement_request_items', 0);
    }

    public function test_hidden_references_are_preserved_when_budget_access_is_revoked_and_positions_are_reordered(): void
    {
        $admin = $this->administrator();
        $approver = $this->approver($admin);
        $first = BudgetLine::factory()->create(['name' => 'Vertrauliche Planung A']);
        $second = BudgetLine::factory()->create(['name' => 'Vertrauliche Planung B']);
        $actor = $this->requester(withBudgetAccess: true);
        $request = ProcurementRequest::open($actor, ['title' => 'Budgetplanung', 'approver_id' => $approver->id], [
            $this->item(['description' => 'Erste Position', 'budget_line_id' => $first->id]),
            $this->item(['description' => 'Zweite Position', 'budget_line_id' => $second->id]),
        ]);
        $actor->revokePermissionTo('View:BudgetLine');
        $this->actingAs($actor);
        Filament::setCurrentPanel(Filament::getPanel('support'));
        $page = Livewire::test(SupportEditProcurementRequest::class, ['record' => $request->id])->assertDontSee('Vertrauliche Planung A');
        $items = array_values(array_reverse($page->get('data.items')));
        $page->fillForm(['items' => $items, 'title' => 'Überarbeiteter Bedarf'])->call('save')->assertHasNoFormErrors();

        $this->assertSame([$second->id, $first->id], $request->items()->pluck('budget_line_id')->all());
        $this->assertSame('Überarbeiteter Bedarf', $request->fresh()->title);
        Livewire::test(SupportViewProcurementRequest::class, ['record' => $request->id])
            ->assertDontSee('Vertrauliche Planung A')->assertDontSee('Vertrauliche Planung B');
    }

    public function test_revoked_budget_access_cannot_be_used_to_clear_an_existing_reference(): void
    {
        $line = BudgetLine::factory()->create();
        $actor = $this->requester(withBudgetAccess: true);
        $request = ProcurementRequest::open($actor, ['title' => 'Budgetplanung'], [$this->item(['budget_line_id' => $line->id])]);
        $item = $request->items()->sole();
        $actor->revokePermissionTo('View:BudgetLine');

        try {
            $request->revise($actor, [], [$this->item(['id' => $item->id, 'budget_line_id' => null])], $request->revision);
            $this->fail('Unauthorized removal was accepted');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertSame($line->id, $request->items()->sole()->budget_line_id);
        $this->assertSame(1, $request->fresh()->revision);
    }

    public function test_foreign_or_duplicated_item_identifiers_cannot_copy_budget_references(): void
    {
        $actor = $this->administrator();
        $line = BudgetLine::factory()->create();
        $own = ProcurementRequest::open($actor, ['title' => 'Erster Antrag'], [$this->item()]);
        $other = ProcurementRequest::open($actor, ['title' => 'Zweiter Antrag'], [$this->item(['budget_line_id' => $line->id])]);
        foreach ([[$other->items()->sole()->id], [$own->items()->sole()->id, $own->items()->sole()->id]] as $ids) {
            try {
                $own->revise($actor, [], array_map(fn (int $id): array => $this->item(['id' => $id]), $ids), $own->revision);
                $this->fail('Invalid position identifier was accepted');
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('existing items of this request, each only once', $exception->errors()['items'][0]);
            }
        }

        $this->assertNull($own->items()->sole()->budget_line_id);
        $this->assertSame($line->id, $other->items()->sole()->budget_line_id);
    }

    public function test_budget_reference_is_part_of_the_approval_record_and_changes_require_a_new_approval(): void
    {
        Notification::fake();
        $actor = $this->administrator();
        $approver = $this->approver($actor);
        $line = BudgetLine::factory()->create();
        $replacement = BudgetLine::factory()->create();
        $request = ProcurementRequest::open($actor, ['title' => 'Geplanter Bedarf', 'approver_id' => $approver->id], [$this->item(['budget_line_id' => $line->id])]);
        $request->decideOrderApproval($approver, true, null, $request->revision);
        $decision = $request->statusLogs()->where('comment', 'Order approval granted')->sole();
        $this->assertSame($line->id, $decision->meta['items'][0]['budget_line_id']);

        $request->revise($actor, [], [$this->item(['budget_line_id' => $replacement->id])], $request->revision);

        $this->assertSame('pending', $request->approval_status);
        $this->assertNull($request->approval_fingerprint);
        $this->assertSame($replacement->id, $request->items()->sole()->budget_line_id);
        $this->assertSame($replacement->id, $request->statusLogs()->where('comment', 'Requirement changed – new approval required')->sole()->meta['items'][0]['budget_line_id']);
        Notification::assertSentTo($approver, ProcurementNotification::class);
    }

    public function test_referenced_budget_lines_cannot_be_deleted_or_moved_to_another_year(): void
    {
        $actor = $this->administrator();
        $line = BudgetLine::factory()->create();
        $otherYear = Budget::factory()->create();
        ProcurementRequest::open($actor, ['title' => 'Budgetplanung'], [$this->item(['budget_line_id' => $line->id])]);

        try {
            $line->delete();
            $this->fail('Referenced budget position was deleted');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('used by procurement items', $exception->errors()['name'][0]);
        }
        try {
            $line->update(['budget_id' => $otherYear->id]);
            $this->fail('Referenced budget position was moved');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('another annual budget', $exception->errors()['budget_id'][0]);
        }

        $this->assertModelExists($line);
        $this->assertNotSame($otherYear->id, $line->fresh()->budget_id);
    }

    public function test_budget_labels_are_escaped_in_the_request_details(): void
    {
        $actor = $this->administrator();
        $line = BudgetLine::factory()->create(['name' => '<script>alert(1)</script>']);
        $request = ProcurementRequest::open($actor, ['title' => 'Budgetplanung'], [$this->item(['budget_line_id' => $line->id])]);
        $this->actingAs($actor);

        Livewire::test(ViewProcurementRequest::class, ['record' => $request->id])
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', escape: false)->assertDontSee('<script>alert(1)</script>', escape: false);
    }

    private function item(array $overrides = []): array
    {
        return ProcurementRequestItem::factory()->raw($overrides);
    }

    private function administrator(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        return $user;
    }

    private function requester(bool $withBudgetAccess = false): User
    {
        $this->seed(ProcurementPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole([Role::findOrCreate('procurement_requester', 'web'), Role::findOrCreate('panel_user', 'web')]);
        if ($withBudgetAccess) {
            foreach (['ViewAny:Budget', 'View:Budget', 'ViewAny:BudgetLine', 'View:BudgetLine'] as $permission) {
                $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
            }
        }

        return $user;
    }

    private function approver(User $admin): User
    {
        $this->seed(SupportPermissionsSeeder::class);
        $title = JobTitle::factory()->withApprovalLimit('10000')->create();
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('support_approver', 'web'));
        $user->forceFill(['job_title_id' => $title->id])->saveForAdministration($admin);

        return $user->fresh();
    }
}
