<?php

namespace Tests\Feature;

use App\Filament\Resources\Workflows\Pages\EditWorkflow;
use App\Filament\Resources\Workflows\Pages\ListWorkflows;
use App\Filament\Resources\Workflows\RelationManagers\RunsRelationManager;
use App\Filament\Resources\Workflows\RelationManagers\VersionsRelationManager;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\BudgetExpense;
use App\Models\BudgetLine;
use App\Models\CalendarEvent;
use App\Models\Contract;
use App\Models\ContractCharge;
use App\Models\ContractRate;
use App\Models\Department;
use App\Models\DeviceHandover;
use App\Models\DeviceType;
use App\Models\DocumentApproval;
use App\Models\ExternalServiceContact;
use App\Models\ExternalServiceProvider;
use App\Models\InvoiceRoutingRule;
use App\Models\IpAddress;
use App\Models\ProcurementRequest;
use App\Models\Role;
use App\Models\SoftwareLicense;
use App\Models\SoftwareProduct;
use App\Models\Subnet;
use App\Models\Supplier;
use App\Models\Task;
use App\Models\TaskTemplate;
use App\Models\User;
use Database\Factories\WorkflowFactory;
use Database\Factories\WorkflowRunFactory;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Packstub\Flow\Facades\Flow;
use Packstub\Flow\Filament\Livewire\ManageNode;
use Packstub\Flow\Models\Secret;
use Packstub\Flow\Models\Workflow;
use Packstub\Flow\Models\WorkflowRun;
use Packstub\Flow\Models\WorkflowVersion;
use Packstub\Flow\Nodes\Triggers\RecordCreated;
use Packstub\Flow\Nodes\Triggers\RecordDeleted;
use Packstub\Flow\Nodes\Triggers\RecordUpdated;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

use function Filament\get_authorization_response;

class FlowIntegrationTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('administrationPages')]
    public function test_guest_cannot_access_flow_administration(string $path): void
    {
        $this->get($path)->assertRedirect('/infravo/login');
    }

    #[DataProvider('administrationPages')]
    public function test_panel_user_cannot_access_flow_administration_even_with_resource_permissions(string $path): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));
        foreach (['ViewAny:Workflow', 'Create:Workflow', 'ViewAny:Secret', 'Create:Secret'] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        $this->actingAs($user)->get($path)->assertForbidden();
        $this->assertDatabaseCount('flow_workflows', 0);
        $this->assertDatabaseCount('flow_secrets', 0);
    }

    #[DataProvider('administrationPages')]
    public function test_administrator_can_open_native_flow_pages_without_creating_records(string $path): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($user)->get($path)->assertOk()
            ->assertSee('/css/packstub/filament-flow/packstub-flow.css', false)
            ->assertSee('/js/packstub/filament-flow/packstub-flow.js', false);

        $this->assertDatabaseCount('flow_workflows', 0);
        $this->assertDatabaseCount('flow_workflow_runs', 0);
        $this->assertDatabaseCount('flow_secrets', 0);
        $this->assertDatabaseCount('subnets', 0);
        $this->assertDatabaseCount('ip_addresses', 0);
    }

    public function test_panel_user_cannot_mutate_flow_records_through_model_policies(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        foreach ([new Workflow, new Secret] as $record) {
            foreach (['view', 'update', 'delete'] as $ability) {
                $this->assertFalse(Gate::forUser($user)->allows($ability, $record));
            }
            foreach (['create', 'deleteAny'] as $ability) {
                $this->assertFalse(Gate::forUser($user)->allows($ability, $record::class));
            }
        }
    }

    public function test_installed_builder_offers_operations_models_and_has_no_approval_page(): void
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));

        $this->actingAs($user)->get('/infravo/workflows')->assertOk();
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        Livewire::test(ManageNode::class)
            ->call('open', 'record-created', RecordCreated::class)
            ->assertOk()->assertActionMounted('manageNode')
            ->assertFormFieldExists('config.model_class', function (Select $field): bool {
                $this->assertSame([
                    Asset::class => 'Asset',
                    Budget::class => 'Budget',
                    BudgetExpense::class => 'BudgetExpense',
                    BudgetLine::class => 'BudgetLine',
                    CalendarEvent::class => 'CalendarEvent',
                    Contract::class => 'Contract',
                    ContractCharge::class => 'ContractCharge',
                    ContractRate::class => 'ContractRate',
                    Department::class => 'Department',
                    DeviceHandover::class => 'DeviceHandover',
                    DeviceType::class => 'DeviceType',
                    DocumentApproval::class => 'DocumentApproval',
                    ExternalServiceContact::class => 'ExternalServiceContact',
                    ExternalServiceProvider::class => 'ExternalServiceProvider',
                    InvoiceRoutingRule::class => 'InvoiceRoutingRule',
                    IpAddress::class => 'IpAddress',
                    ProcurementRequest::class => 'ProcurementRequest',
                    SoftwareLicense::class => 'SoftwareLicense',
                    SoftwareProduct::class => 'SoftwareProduct',
                    Subnet::class => 'Subnet',
                    Supplier::class => 'Supplier',
                    Task::class => 'Task',
                    TaskTemplate::class => 'TaskTemplate',
                ], $field->getOptions());

                return true;
            });
        $this->get('/infravo/approvals')->assertNotFound();
    }

    #[DataProvider('operationsRecordTypes')]
    public function test_operations_records_dispatch_their_lifecycle_to_flow(string $model, string $field): void
    {
        $this->freezeTime();
        Flow::partialMock()->shouldReceive('dispatch')->andReturn([]);

        $record = $model::factory()->create();
        $record->update([$field => 'Updated record']);
        $record->delete();

        foreach ([RecordCreated::class, RecordUpdated::class, RecordDeleted::class] as $trigger) {
            Flow::shouldHaveReceived('dispatch')->withArgs(fn (string $type, array $payload): bool => $type === $trigger
                && ($payload['model'] ?? null) instanceof Model && $payload['model']->is($record))->once();
        }
        $this->assertModelMissing($record);
        $this->assertDatabaseCount('flow_workflow_runs', 0);
    }

    public function test_administrator_can_open_an_existing_workflow_and_its_history_with_strict_authorization(): void
    {
        $this->freezeTime();
        $workflow = WorkflowFactory::new()->create();
        $run = WorkflowRunFactory::new()->for($workflow)->create();
        $this->signIn('super_admin');

        $this->assertTrue(Filament::isAuthorizationStrict());
        $this->get('/infravo/workflows/'.$workflow->getRouteKey().'/edit')->assertOk()
            ->assertSee($workflow->name)->assertSee(__('packstub-flow::flow.runs.title'))
            ->assertSee(__('packstub-flow::flow.versions.title'));
        Livewire::test(ListWorkflows::class)->assertOk()->assertCanSeeTableRecords([$workflow])
            ->assertActionVisible(TestAction::make('replicate')->table($workflow))
            ->assertActionVisible(TestAction::make('delete')->table($workflow));
        Livewire::test(RunsRelationManager::class, ['ownerRecord' => $workflow, 'pageClass' => EditWorkflow::class])
            ->assertOk()->assertCanSeeTableRecords([$run])
            ->mountAction(TestAction::make('view')->table($run))->assertActionMounted(TestAction::make('view')->table($run))
            ->assertMountedActionModalSee($run->error);
        Livewire::test(VersionsRelationManager::class, ['ownerRecord' => $workflow, 'pageClass' => EditWorkflow::class])
            ->assertOk()->assertCanSeeTableRecords([$workflow->latestVersion])
            ->mountAction(TestAction::make('compare')->table($workflow->latestVersion))->assertActionMounted(TestAction::make('compare')->table($workflow->latestVersion));

        $this->assertDatabaseCount('flow_workflow_runs', 1);
        $this->assertDatabaseCount('flow_workflow_versions', 1);
        $this->assertFalse($workflow->fresh()->is_active);
    }

    public function test_workflow_changes_reach_the_activity_and_audit_log_despite_uuid_keys(): void
    {
        $this->signIn('super_admin');
        $workflow = WorkflowFactory::new()->create(['name' => 'Neuer Mitarbeiter']);
        $workflow->update(['name' => 'Neue Mitarbeiterin']);
        $workflow->delete();

        $entries = Activity::withoutGlobalScopes()->where('log_name', 'packstub-flow')->where('subject_type', Workflow::class)->orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'deleted'], $entries->pluck('event')->all());
        $this->assertTrue($entries->every(fn (Activity $activity): bool => $activity->subject_id === null && $activity->properties['subject_key'] === $workflow->getKey()));
        $this->assertSame(3, DB::table('audit_logs')->where('subject_type', 'Workflow')->where('subject_id', $workflow->getKey())->count());
    }

    #[DataProvider('flowModelAccess')]
    public function test_flow_policies_explicitly_allow_only_super_admin_for_model_operations(string $model, string $role, bool $allowed): void
    {
        $this->signIn($role);

        foreach (['viewAny', 'create', 'deleteAny'] as $ability) {
            $this->assertSame($allowed, get_authorization_response($ability, $model)->allowed());
        }
        foreach (['view', 'update', 'delete', 'replicate'] as $ability) {
            $this->assertSame($allowed, get_authorization_response($ability, new $model)->allowed());
        }
    }

    public function test_panel_user_cannot_open_existing_workflow_editor_directly(): void
    {
        $workflow = WorkflowFactory::new()->create();
        $this->signIn('panel_user');

        $this->get('/infravo/workflows/'.$workflow->getRouteKey().'/edit')->assertForbidden();
        Livewire::test(EditWorkflow::class, ['record' => $workflow->getRouteKey()])->assertForbidden();
        $this->assertModelExists($workflow);
    }

    #[DataProvider('historyManagers')]
    public function test_panel_user_cannot_mount_workflow_history_directly(string $manager): void
    {
        $workflow = WorkflowFactory::new()->create();
        $this->signIn('panel_user');

        Livewire::test($manager, ['ownerRecord' => $workflow, 'pageClass' => EditWorkflow::class])->assertForbidden();
        $this->assertModelExists($workflow);
        $this->assertDatabaseCount('flow_workflow_versions', 1);
    }

    #[DataProvider('historyManagers')]
    public function test_workflow_history_rechecks_admin_access_before_a_direct_action(string $manager): void
    {
        $this->freezeTime();
        $workflow = WorkflowFactory::new()->create();
        $run = WorkflowRunFactory::new()->for($workflow)->create();
        $user = $this->signIn('super_admin');
        $component = Livewire::test($manager, ['ownerRecord' => $workflow, 'pageClass' => EditWorkflow::class])->assertOk();
        $user->removeRole('super_admin');
        $user->assignRole(Role::findOrCreate('panel_user', 'web'));

        $component->mountAction($manager === RunsRelationManager::class
            ? TestAction::make('view')->table($run)
            : TestAction::make('compare')->table($workflow->latestVersion))->assertForbidden();
        $this->assertModelExists($workflow);
        $this->assertModelExists($run);
        $this->assertDatabaseCount('flow_workflow_versions', 1);
    }

    private function signIn(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate($role, 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));

        return $user;
    }

    public static function historyManagers(): array
    {
        return ['runs' => [RunsRelationManager::class], 'versions' => [VersionsRelationManager::class]];
    }

    public static function operationsRecordTypes(): array
    {
        return [
            'asset' => [Asset::class, 'name'],
            'contract' => [Contract::class, 'name'],
            'budget' => [Budget::class, 'name'],
            'budget line' => [BudgetLine::class, 'name'],
            'expense' => [BudgetExpense::class, 'name'],
            'subnet' => [Subnet::class, 'name'],
            'IP address' => [IpAddress::class, 'note'],
        ];
    }

    public static function flowModelAccess(): array
    {
        $cases = [];
        foreach ([Workflow::class, Secret::class, WorkflowRun::class, WorkflowVersion::class] as $model) {
            foreach (['super_admin' => true, 'panel_user' => false] as $role => $allowed) {
                $cases[class_basename($model).' '.$role] = [$model, $role, $allowed];
            }
        }

        return $cases;
    }

    public static function administrationPages(): array
    {
        return [
            'workflows' => ['/infravo/workflows'],
            'workflow creation' => ['/infravo/workflows/create'],
            'secrets' => ['/infravo/workflow-secrets'],
            'run history' => ['/infravo/workflow-runs'],
        ];
    }
}
