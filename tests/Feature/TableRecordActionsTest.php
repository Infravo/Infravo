<?php

namespace Tests\Feature;

use App\Filament\Pages\WorkflowRuns;
use App\Filament\Resources\Assets\Pages\ListAssets;
use App\Filament\Resources\BudgetExpenses\Pages\ListBudgetExpenses;
use App\Filament\Resources\BudgetLines\Pages\ListBudgetLines;
use App\Filament\Resources\Budgets\Pages\ListBudgets;
use App\Filament\Resources\Contracts\Pages\ListContracts;
use App\Filament\Resources\CustomFields\Pages\ListCustomFields;
use App\Filament\Resources\IpAddresses\Pages\ListIpAddresses;
use App\Filament\Resources\Roles\Pages\ListRoles;
use App\Filament\Resources\Roles\RoleResource;
use App\Filament\Resources\Secrets\Pages\ManageSecrets;
use App\Filament\Resources\Subnets\Pages\ListSubnets;
use App\Filament\Resources\Workflows\Pages\EditWorkflow;
use App\Filament\Resources\Workflows\Pages\ListWorkflows;
use App\Filament\Resources\Workflows\RelationManagers\RunsRelationManager;
use App\Filament\Resources\Workflows\RelationManagers\VersionsRelationManager;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\Contract;
use App\Models\IpAddress;
use App\Models\Role;
use App\Models\Subnet;
use App\Models\User;
use Database\Factories\SecretFactory;
use Database\Factories\WorkflowFactory;
use Database\Factories\WorkflowRunFactory;
use DOMDocument;
use DOMXPath;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Rmsramos\Activitylog\Resources\Activitylog\Pages\ListActivitylog;
use Spatie\Permission\Models\Permission;
use Spiggle\DynamicFields\Models\CustomField;
use Tests\TestCase;

class TableRecordActionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
    }

    #[DataProvider('domainTables')]
    public function test_domain_rows_offer_one_dropdown_with_the_original_action_targets(string $model, string $list): void
    {
        $record = $model::factory()->create();
        $this->signIn('super_admin');

        $page = Livewire::test($list)->assertOk()->assertCanSeeTableRecords([$record]);

        $this->assertGrouped($page, ['view', 'edit', 'delete']);
        $this->assertSame(1, $this->rowMenuCount($page));
        $this->assertContextActions($page, $record, ['view', 'edit', 'delete']);
        $this->assertIconOnlyRowMenus($page);
        $resource = $list::getResource();
        $page->assertActionHasUrl(TestAction::make('view')->table($record), $resource::getUrl('view', ['record' => $record]))
            ->assertActionHasUrl(TestAction::make('edit')->table($record), $resource::getUrl('edit', ['record' => $record]))
            ->assertActionVisible(TestAction::make('delete')->table($record));
    }

    public function test_read_only_rows_hide_mutations_and_keep_the_view_action_in_the_dropdown(): void
    {
        $ip = IpAddress::factory()->create();
        $this->signIn('panel_user', ['ViewAny:IpAddress', 'View:IpAddress']);

        $page = Livewire::test(ListIpAddresses::class)->assertOk()->assertCanSeeTableRecords([$ip]);

        $this->assertSame(1, $this->rowMenuCount($page));
        $this->assertContextActions($page, $ip, ['view']);
        $page->assertActionVisible(TestAction::make('view')->table($ip))
            ->assertActionHidden(TestAction::make('edit')->table($ip))
            ->assertActionHidden(TestAction::make('delete')->table($ip));
    }

    public function test_rows_without_any_permitted_actions_render_no_empty_menu(): void
    {
        $ip = IpAddress::factory()->create();
        $this->signIn('panel_user', ['ViewAny:IpAddress']);

        $page = Livewire::test(ListIpAddresses::class)->assertOk()->assertCanSeeTableRecords([$ip]);

        $this->assertSame(0, $this->rowMenuCount($page));
        $this->assertContextActions($page, $ip, []);
        foreach (['view', 'edit', 'delete'] as $name) {
            $page->assertActionHidden(TestAction::make($name)->table($ip));
        }
    }

    public function test_revoking_action_permissions_removes_the_menu_and_refuses_a_direct_delete(): void
    {
        $ip = IpAddress::factory()->create();
        $user = $this->signIn('panel_user', ['ViewAny:IpAddress', 'Update:IpAddress', 'Delete:IpAddress']);
        $page = Livewire::test(ListIpAddresses::class)->assertOk();
        $this->assertSame(1, $this->rowMenuCount($page));
        $this->assertContextActions($page, $ip, ['edit', 'delete']);
        $user->revokePermissionTo(['Update:IpAddress', 'Delete:IpAddress']);

        $page->mountAction(TestAction::make('delete')->table($ip))->assertActionNotMounted();

        $this->assertSame(0, $this->rowMenuCount($page));
        $this->assertContextActions($page, $ip, []);
        $this->assertModelExists($ip);
    }

    public function test_grouped_delete_still_waits_for_confirmation(): void
    {
        $ip = IpAddress::factory()->create();
        $this->signIn('super_admin');

        $page = Livewire::test(ListIpAddresses::class)
            ->mountAction(TestAction::make('delete')->table($ip))
            ->assertActionMounted(TestAction::make('delete')->table($ip));

        $this->assertModelExists($ip);
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertModelMissing($ip);
    }

    public function test_context_menus_exclude_disabled_actions_and_keep_each_rows_native_target(): void
    {
        $disabledIp = IpAddress::factory()->create();
        $editableIp = IpAddress::factory()->create();
        $this->signIn('super_admin');

        $page = EditAction::configureUsing(
            fn (EditAction $action): EditAction => $action->disabled(fn (Model $record): bool => $record->is($disabledIp)),
            during: fn (): Testable => Livewire::test(ListIpAddresses::class)->assertOk()
                ->assertCanSeeTableRecords([$disabledIp, $editableIp]),
        );

        $this->assertContextActions($page, $disabledIp, ['view', 'delete']);
        $this->assertContextActions($page, $editableIp, ['view', 'edit', 'delete']);
        $items = $this->htmlXPath($page)->query('//*[@data-infravo-context-key]');
        $keys = [];
        foreach ($items as $item) {
            $keys[] = $item->getAttribute('data-infravo-context-key');
        }
        $this->assertCount(5, array_unique($keys));
    }

    public function test_tables_without_record_actions_do_not_offer_an_empty_context_menu(): void
    {
        Asset::factory()->create();
        $this->signIn('super_admin');

        Livewire::test(ListActivitylog::class)->assertOk()
            ->assertDontSee('data-infravo-context-menu', false)
            ->assertDontSee('data-infravo-context-key', false);
    }

    public function test_administration_tables_keep_plugin_actions_inside_one_group(): void
    {
        $this->freezeTime();
        $role = Role::factory()->create();
        $field = CustomField::factory()->create(['type' => 'text', 'validation_rules' => []]);
        $secret = SecretFactory::new()->create();
        $workflow = WorkflowFactory::new()->create();
        $run = WorkflowRunFactory::new()->for($workflow)->create();
        $this->signIn('super_admin');

        $roles = Livewire::test(ListRoles::class)->assertOk()->assertCanSeeTableRecords([$role]);
        $fields = Livewire::test(ListCustomFields::class)->assertOk()->assertCanSeeTableRecords([$field]);
        $workflows = Livewire::test(ListWorkflows::class)->assertOk()->assertCanSeeTableRecords([$workflow]);
        $secrets = Livewire::test(ManageSecrets::class)->assertOk()->assertCanSeeTableRecords([$secret]);
        $runs = Livewire::test(WorkflowRuns::class)->assertOk()->assertCanSeeTableRecords([$run]);

        $this->assertGrouped($roles, ['edit', 'delete']);
        $this->assertGrouped($fields, ['edit', 'clone', 'delete']);
        $this->assertGrouped($workflows, ['run', 'edit', 'replicate', 'delete']);
        $this->assertGrouped($secrets, ['edit', 'delete']);
        $this->assertGrouped($runs, ['view', 'canvas', 'rerun']);
        $this->assertSame(1, $this->rowMenuCount($fields));
        $this->assertSame(1, $this->rowMenuCount($workflows));
        $this->assertSame(1, $this->rowMenuCount($secrets));
        $this->assertSame(1, $this->rowMenuCount($runs));
        $this->assertContextActions($roles, $role, ['edit', 'delete']);
        $this->assertContextActions($fields, $field, ['edit', 'clone', 'delete']);
        $this->assertContextActions($workflows, $workflow, ['edit', 'replicate', 'delete']);
        $this->assertContextActions($secrets, $secret, ['edit', 'delete']);
        $this->assertContextActions($runs, $run, ['view', 'canvas']);
        $fields->assertActionHasUrl(TestAction::make('edit')->table($field), url('/infravo/custom-fields/'.$field->id.'/edit'));
        $secrets->mountAction(TestAction::make('edit')->table($secret))
            ->assertActionMounted(TestAction::make('edit')->table($secret));
        $runs->mountAction(TestAction::make('view')->table($run))->assertActionMounted(TestAction::make('view')->table($run))
            ->assertMountedActionModalSee($run->error);
    }

    public function test_panel_registers_only_the_grouped_role_resource_on_the_existing_route(): void
    {
        $this->signIn('super_admin');

        $this->get('/infravo/shield/roles')->assertOk();

        $roleResources = array_values(array_filter(Filament::getCurrentPanel()->getResources(),
            fn (string $resource): bool => is_a($resource, \BezhanSalleh\FilamentShield\Resources\Roles\RoleResource::class, true)));
        $this->assertSame([RoleResource::class], $roleResources);
        $this->assertSame(ListRoles::class, Route::getRoutes()->getByName('filament.infravo.resources.shield.roles.index')->getActionName());
    }

    public function test_workflow_history_uses_grouped_actions_on_the_registered_edit_page(): void
    {
        $this->freezeTime();
        $workflow = WorkflowFactory::new()->create();
        $run = WorkflowRunFactory::new()->for($workflow)->create();
        $this->signIn('super_admin');
        $this->assertSame([RunsRelationManager::class, VersionsRelationManager::class], EditWorkflow::getResource()::getRelations());

        $runs = Livewire::test(RunsRelationManager::class, ['ownerRecord' => $workflow, 'pageClass' => EditWorkflow::class])
            ->assertOk()->assertCanSeeTableRecords([$run]);
        $versions = Livewire::test(VersionsRelationManager::class, ['ownerRecord' => $workflow, 'pageClass' => EditWorkflow::class])
            ->assertOk()->assertCanSeeTableRecords([$workflow->latestVersion]);

        $this->assertGrouped($runs, ['view', 'rerun']);
        $this->assertGrouped($versions, ['compare', 'restore']);
        $this->assertSame(1, $this->rowMenuCount($runs));
        $this->assertSame(1, $this->rowMenuCount($versions));
        $this->assertContextActions($runs, $run, ['view']);
        $this->assertContextActions($versions, $workflow->latestVersion, ['compare']);
        $versions->mountAction(TestAction::make('compare')->table($workflow->latestVersion))
            ->assertActionMounted(TestAction::make('compare')->table($workflow->latestVersion));
        $this->assertDatabaseCount('flow_workflow_runs', 1);
        $this->assertDatabaseCount('flow_workflow_versions', 1);
        $this->assertFalse($workflow->fresh()->is_active);
    }

    private function assertGrouped(Testable $page, array $names): void
    {
        $actions = $page->instance()->getTable()->getRecordActions();
        $this->assertCount(1, $actions);
        $this->assertInstanceOf(ActionGroup::class, $actions[0]);
        $this->assertSame('Actions', $actions[0]->getLabel());
        $this->assertSame($names, array_keys($actions[0]->getFlatActions()));
    }

    private function rowMenuCount(Testable $page): int
    {
        return $this->htmlXPath($page)->query('//tbody//td//*[contains(concat(" ", normalize-space(@class), " "), " fi-dropdown-trigger ")]')->length;
    }

    private function assertIconOnlyRowMenus(Testable $page): void
    {
        $buttons = $this->htmlXPath($page)->query('//tbody//td//*[contains(concat(" ", normalize-space(@class), " "), " fi-dropdown-trigger ")]//button');
        $this->assertCount(1, $buttons);
        $button = $buttons->item(0);
        $this->assertSame('Actions', $button->getAttribute('aria-label'));
        $this->assertSame('', trim($button->textContent));
        $this->assertStringContainsString('fi-icon-btn', $button->getAttribute('class'));
        $this->assertNotContains('fi-btn', explode(' ', $button->getAttribute('class')));
        $this->assertCount(1, $button->getElementsByTagName('svg'));
    }

    private function assertContextActions(Testable $page, Model $record, array $names): void
    {
        $page->assertSee('data-infravo-context-menu', false);
        $owner = $page->instance()->getId().'|'.$record->getKey();
        $actual = [];
        foreach ($this->htmlXPath($page)->query('//*[@data-infravo-context-item]') as $item) {
            if ($item->getAttribute('data-infravo-context-owner') !== $owner) {
                continue;
            }
            $payload = json_decode(base64_decode($item->getAttribute('data-infravo-context-item')), true, flags: JSON_THROW_ON_ERROR);
            $actual[] = $payload['items'][0]['action'];
            $this->assertNotSame('', $item->getAttribute('data-infravo-context-key'));
        }
        $this->assertSame($names, $actual);
    }

    private function htmlXPath(Testable $page): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<?xml encoding="UTF-8">'.$page->html());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }

    private function signIn(string $role, array $permissions = []): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));
        foreach ($permissions as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }
        $this->actingAs($user);

        return $user;
    }

    public static function domainTables(): array
    {
        return [
            'inventory' => [Asset::class, ListAssets::class],
            'contracts' => [Contract::class, ListContracts::class],
            'budgets' => [Budget::class, ListBudgets::class],
            'budget lines' => [BudgetLine::class, ListBudgetLines::class],
            'expenses' => [BudgetExpense::class, ListBudgetExpenses::class],
            'subnets' => [Subnet::class, ListSubnets::class],
            'IP addresses' => [IpAddress::class, ListIpAddresses::class],
        ];
    }
}
