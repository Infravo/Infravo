<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Jobs\SubmitIntuneScript;
use App\Models\Asset;
use App\Models\IntuneDevice;
use App\Models\IntuneScriptExecution;
use App\Models\Role;
use App\Models\User;
use App\Services\Intune\GraphClient;
use App\Workflows\Actions\RunIntunePowerShell;
use Database\Factories\WorkflowFactory;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Packstub\Flow\Engine\Runner;
use Packstub\Flow\Enums\RunStatus;
use Packstub\Flow\Facades\Flow;
use Packstub\Flow\Filament\Livewire\ManageNode;
use Packstub\Flow\Models\Workflow;
use Packstub\Flow\Models\WorkflowRun;
use Packstub\Flow\Nodes\Triggers\Manual;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IntuneWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private const string SCRIPT = '55555555-5555-4555-8555-555555555555';

    private int $submittedRequests = 0;

    private function configure(): User
    {
        $user = User::factory()->create();
        $user->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        app(ApplicationSettings::class)->save($user, ['intune_enabled' => true, 'intune_scripts_enabled' => true,
            'intune_tenant_id' => '11111111-1111-4111-8111-111111111111', 'intune_client_id' => '22222222-2222-4222-8222-222222222222', 'intune_client_secret' => 'synthetic-secret'], 0);
        Queue::fake();
        Http::preventStrayRequests();

        return $user;
    }

    private function asset(array $changes = []): Asset
    {
        $asset = Asset::factory()->create();
        IntuneDevice::factory()->create(['asset_id' => $asset->id, ...$changes]);

        return $asset;
    }

    private function workflow(?Asset $asset = null): Workflow
    {
        return WorkflowFactory::new()->create(['definition' => ['nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'data' => ['identifier' => Manual::class, 'config' => []]],
            ['id' => 'intune', 'type' => 'action', 'data' => ['identifier' => RunIntunePowerShell::class,
                'config' => ['target' => $asset === null ? 'workflow_asset' : 'selected', 'asset_id' => $asset?->id, 'script_policy_id' => self::SCRIPT]]],
        ], 'edges' => [['id' => 'edge', 'source' => 'start', 'target' => 'intune']]]]);
    }

    private function fakeGraph(int $status = 204, bool $disconnect = false, bool $scriptExists = true): void
    {
        Http::fake(function ($request) use ($status, $disconnect, $scriptExists) {
            if (str_contains($request->url(), 'login.microsoftonline.com')) {
                return Http::response(['access_token' => 'synthetic-token']);
            }
            if ($request->method() === 'GET' && str_contains($request->url(), 'deviceHealthScripts')) {
                return Http::response(['value' => $scriptExists ? [['id' => self::SCRIPT, 'displayName' => 'Inventar aktualisieren']] : []]);
            }
            $this->submittedRequests++;
            if ($disconnect) {
                throw new ConnectionException('Synthetic disconnect');
            }

            return Http::response(null, $status);
        });
    }

    private function runWorkflow(Workflow $workflow, array $payload = []): WorkflowRun
    {
        return (new Runner($workflow, $payload))->start('start');
    }

    public function test_native_builder_opens_the_intune_action_and_lists_linked_windows_assets(): void
    {
        $this->configure();
        $asset = $this->asset();
        $this->get('/infravo/workflows')->assertOk();

        Livewire::test(ManageNode::class)->call('open', 'intune', RunIntunePowerShell::class)
            ->assertActionMounted('manageNode')->assertFormFieldExists('config.target')
            ->assertFormFieldExists('config.asset_id', fn ($field): bool => array_key_exists($asset->id, $field->getOptions()))
            ->assertFormFieldExists('config.script_source')->assertFormFieldExists('config.local_script_id');

        Http::assertNothingSent();
    }

    public function test_workflow_submits_exactly_one_device_request_and_reports_acceptance_without_claiming_script_success(): void
    {
        $this->configure();
        $asset = $this->asset();
        $this->fakeGraph();
        $run = $this->runWorkflow($this->workflow($asset));
        $execution = IntuneScriptExecution::sole();
        Queue::assertPushed(SubmitIntuneScript::class);

        $job = new SubmitIntuneScript($execution->id);
        $job->handle(app(GraphClient::class));
        $job->handle(app(GraphClient::class));

        $this->assertSame('accepted', $execution->fresh()->status);
        $this->assertStringContainsString('does not prove success yet', $execution->fresh()->message);
        $this->assertSame('accepted', $run->waits()->sole()->outcome);
        Http::assertSent(fn ($request): bool => $request->method() === 'POST'
            && str_contains($request->url(), '/managedDevices/'.$asset->intuneDevice->managed_device_id.'/initiateOnDemandProactiveRemediation')
            && $request->data() === ['scriptPolicyId' => self::SCRIPT]);
        $this->assertCount(1, Http::recorded(fn ($request): bool => str_contains($request->url(), 'initiateOnDemand')));
        $this->get('/infravo/assets/'.$asset->id)->assertOk()->assertSee('Intune script jobs')
            ->assertSee('Inventar aktualisieren')->assertSee('Accepted');
    }

    public function test_target_can_be_taken_from_the_workflow_asset(): void
    {
        $this->configure();
        $asset = $this->asset();

        $this->runWorkflow($this->workflow(), ['model' => $asset]);

        $this->assertSame($asset->id, IntuneScriptExecution::sole()->asset_id);
        Http::assertNothingSent();
    }

    #[DataProvider('invalidDevices')]
    public function test_non_windows_missing_and_foreign_tenant_devices_are_rejected_before_dispatch(array $changes): void
    {
        $this->configure();
        $asset = $this->asset($changes);

        $run = $this->runWorkflow($this->workflow($asset));

        $this->assertSame(RunStatus::Failed, $run->fresh()->status);
        $this->assertDatabaseCount('intune_script_executions', 0);
        Queue::assertNotPushed(SubmitIntuneScript::class);
        Http::assertNothingSent();
    }

    public static function invalidDevices(): array
    {
        return [[['data' => ['operatingSystem' => 'Android']]], [['is_present' => false]], [['tenant_id' => '99999999-9999-4999-8999-999999999999']]];
    }

    public function test_removed_admin_privileges_prevent_queued_execution(): void
    {
        $admin = $this->configure();
        $run = $this->runWorkflow($this->workflow($this->asset()));
        $admin->removeRole('super_admin');

        (new SubmitIntuneScript(IntuneScriptExecution::sole()->id))->handle(app(GraphClient::class));

        $this->assertSame('failed', IntuneScriptExecution::sole()->status);
        $this->assertSame('failed', $run->waits()->sole()->outcome);
        Http::assertNothingSent();
    }

    public function test_changed_device_binding_prevents_execution(): void
    {
        $this->configure();
        $asset = $this->asset();
        $this->runWorkflow($this->workflow($asset));
        $asset->intuneDevice->forceFill(['managed_device_id' => '88888888-8888-4888-8888-888888888888'])->save();

        (new SubmitIntuneScript(IntuneScriptExecution::sole()->id))->handle(app(GraphClient::class));

        $this->assertSame('failed', IntuneScriptExecution::sole()->status);
        Http::assertNothingSent();
    }

    public function test_network_disconnect_is_unknown_and_is_never_automatically_retried(): void
    {
        $this->configure();
        $this->fakeGraph(disconnect: true);
        $this->runWorkflow($this->workflow($this->asset()));
        $execution = IntuneScriptExecution::sole();
        $job = new SubmitIntuneScript($execution->id);

        $job->handle(app(GraphClient::class));
        $job->handle(app(GraphClient::class));

        $this->assertSame('unknown', $execution->fresh()->status);
        $this->assertSame(1, $job->tries);
        $this->assertSame(1, $this->submittedRequests);
        Http::assertSentCount(2);
    }

    #[DataProvider('submissionErrors')]
    public function test_graph_rejection_and_ambiguous_responses_do_not_report_success(int $status, string $outcome): void
    {
        $this->configure();
        $this->fakeGraph($status);
        $this->runWorkflow($this->workflow($this->asset()));

        (new SubmitIntuneScript(IntuneScriptExecution::sole()->id))->handle(app(GraphClient::class));

        $this->assertSame($outcome, IntuneScriptExecution::sole()->status);
        $this->assertSame(1, $this->submittedRequests);
    }

    public static function submissionErrors(): array
    {
        return [[403, 'failed'], [500, 'unknown'], [200, 'unknown']];
    }

    public function test_missing_script_is_not_submitted(): void
    {
        $this->configure();
        $this->fakeGraph(scriptExists: false);
        $this->runWorkflow($this->workflow($this->asset()));

        (new SubmitIntuneScript(IntuneScriptExecution::sole()->id))->handle(app(GraphClient::class));

        $this->assertSame('failed', IntuneScriptExecution::sole()->status);
        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'initiateOnDemand'));
    }

    public function test_workflow_dry_run_never_dispatches_remote_scripts(): void
    {
        $this->configure();
        $workflow = $this->workflow($this->asset());

        $run = Flow::test($workflow);

        $this->assertTrue($run->is_test);
        $this->assertDatabaseCount('intune_script_executions', 0);
        Queue::assertNotPushed(SubmitIntuneScript::class);
        Http::assertNothingSent();
    }
}
