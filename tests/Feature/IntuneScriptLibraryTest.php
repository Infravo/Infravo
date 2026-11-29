<?php

namespace Tests\Feature;

use App\ApplicationSettings;
use App\Filament\Resources\IntuneScripts\Pages\ManageIntuneScripts;
use App\Jobs\SubmitIntuneScript;
use App\Models\Asset;
use App\Models\IntuneDevice;
use App\Models\IntuneScript;
use App\Models\IntuneScriptExecution;
use App\Models\Role;
use App\Models\User;
use App\Services\Intune\GraphClient;
use App\Services\Intune\ScriptPublisher;
use App\Workflows\Actions\RunIntunePowerShell;
use Database\Factories\WorkflowFactory;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Packstub\Flow\Engine\Runner;
use Packstub\Flow\Facades\Flow;
use Packstub\Flow\Filament\Livewire\ManageNode;
use Packstub\Flow\Models\Workflow;
use Packstub\Flow\Nodes\Triggers\Manual;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IntuneScriptLibraryTest extends TestCase
{
    use RefreshDatabase;

    private array $policies = [];

    private int $published = 0;

    private int $started = 0;

    private bool $disconnect = false;

    private function configure(): User
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('super_admin', 'web'));
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        app(ApplicationSettings::class)->save($admin, ['intune_enabled' => true, 'intune_scripts_enabled' => true,
            'intune_tenant_id' => '11111111-1111-4111-8111-111111111111', 'intune_client_id' => '22222222-2222-4222-8222-222222222222', 'intune_client_secret' => 'synthetic-secret'], 0);
        Queue::fake();
        Http::preventStrayRequests();

        return $admin;
    }

    private function fakeProvider(): void
    {
        Http::fake(function ($request) {
            if (str_starts_with($request->url(), 'https://login.microsoftonline.com/')) {
                return Http::response(['access_token' => 'synthetic-token']);
            }
            $path = parse_url($request->url(), PHP_URL_PATH);
            if ($path === '/beta/deviceManagement/deviceHealthScripts') {
                if ($request->method() === 'POST') {
                    $this->published++;
                    $id = sprintf('33333333-3333-4333-8333-%012d', $this->published);
                    $this->policies[$id] = ['id' => $id, ...$request->data()];
                    if ($this->disconnect) {
                        $this->disconnect = false;
                        throw new ConnectionException('Synthetic disconnect after package creation');
                    }

                    return Http::response(['id' => $id], 201);
                }

                return Http::response(['value' => array_values($this->policies)]);
            }
            if ($request->method() === 'GET' && str_starts_with($path, '/beta/deviceManagement/deviceHealthScripts/')) {
                $id = basename($path);

                return Http::response($this->policies[$id] ?? [], isset($this->policies[$id]) ? 200 : 404);
            }
            if ($request->method() === 'POST' && str_ends_with($path, '/initiateOnDemandProactiveRemediation')) {
                $this->started++;

                return Http::response(null, 204);
            }
            throw new \RuntimeException('Unexpected fake endpoint');
        });
    }

    private function workflow(IntuneScript $script): Workflow
    {
        $asset = Asset::factory()->create();
        IntuneDevice::factory()->create(['asset_id' => $asset->id]);

        return WorkflowFactory::new()->create(['definition' => ['nodes' => [
            ['id' => 'start', 'type' => 'trigger', 'data' => ['identifier' => Manual::class, 'config' => []]],
            ['id' => 'script', 'type' => 'action', 'data' => ['identifier' => RunIntunePowerShell::class,
                'config' => ['target' => 'selected', 'asset_id' => $asset->id, 'script_source' => 'local', 'local_script_id' => $script->id]]],
        ], 'edges' => [['id' => 'edge', 'source' => 'start', 'target' => 'script']]]]);
    }

    private function requestScript(Workflow $workflow): IntuneScriptExecution
    {
        $run = (new Runner($workflow))->start('start');

        return IntuneScriptExecution::where('workflow_wait_id', $run->waits()->sole()->id)->sole();
    }

    public function test_only_administrators_can_open_and_modify_the_script_library(): void
    {
        $this->get('/infravo/intune-scripts')->assertRedirect('/infravo/login');
        $admin = $this->configure();
        $this->get('/infravo/intune-scripts')->assertOk()->assertSee('PowerShell scripts');
        $admin->removeRole('super_admin');
        $admin->assignRole(Role::findOrCreate('panel_user', 'web'));

        $this->get('/infravo/intune-scripts')->assertForbidden();
        Livewire::test(ManageIntuneScripts::class)->assertForbidden();
    }

    public function test_native_create_and_edit_forms_preserve_encrypted_code_without_logging_it(): void
    {
        $this->configure();
        $code = 'Write-Output "synthetic-private-code"';

        Livewire::test(ManageIntuneScripts::class)->mountAction('create')->fillForm(['name' => 'Testskript', 'script_content' => $code])
            ->callMountedAction()->assertHasNoFormErrors();

        $script = IntuneScript::sole();
        $this->assertSame($code, $script->script_content);
        $this->assertStringNotContainsString($code, DB::table('intune_scripts')->value('script_content'));
        $this->assertArrayNotHasKey('script_content', $script->toArray());
        Livewire::test(ManageIntuneScripts::class)->mountAction(TestAction::make('edit')->table($script))
            ->assertSchemaStateSet(['script_content' => $code])->fillForm(['name' => 'Changed'])->callMountedAction()->assertHasNoFormErrors();
        $this->assertSame($code, $script->fresh()->script_content);
        $this->assertStringNotContainsString('synthetic-private-code', DB::table('activity_log')->pluck('properties')->implode(''));
    }

    #[DataProvider('invalidCode')]
    public function test_invalid_code_is_rejected_before_it_is_saved(string $code): void
    {
        $this->configure();
        $this->expectException(ValidationException::class);

        try {
            IntuneScript::factory()->create(['script_content' => $code]);
        } finally {
            $this->assertDatabaseCount('intune_scripts', 0);
        }
    }

    public static function invalidCode(): array
    {
        return ['empty' => [''], 'null-byte' => ["Write-Output\0"], 'bom' => ["\xEF\xBB\xBFWrite-Output 1"], 'too-large' => [str_repeat('x', 65537)]];
    }

    public function test_workflow_publishes_local_code_and_runs_only_the_target_device(): void
    {
        $this->configure();
        $this->fakeProvider();
        $script = IntuneScript::factory()->create();
        $execution = $this->requestScript($this->workflow($script));

        (new SubmitIntuneScript($execution->id))->handle(app(GraphClient::class));

        $this->assertSame('accepted', $execution->fresh()->status);
        $this->assertSame(1, $this->published);
        $this->assertSame(1, $this->started);
        $policy = array_values($this->policies)[0];
        $this->assertSame($script->script_content, base64_decode($policy['remediationScriptContent']));
        $this->assertSame(ScriptPublisher::DETECTION, base64_decode($policy['detectionScriptContent']));
        $this->assertSame('system', $policy['runAsAccount']);
        $this->assertFalse($policy['runAs32Bit']);
        $this->assertArrayNotHasKey('assignments', $policy);
        $this->assertArrayNotHasKey('script_snapshot', $execution->fresh()->toArray());
        $this->assertStringNotContainsString($script->script_content, DB::table('intune_script_executions')->value('script_snapshot'));
        $this->assertStringNotContainsString($script->script_content, DB::table('flow_workflow_steps')->pluck('output')->implode(''));
    }

    public function test_queued_execution_keeps_its_original_code_and_new_code_creates_a_separate_package(): void
    {
        $this->configure();
        $this->fakeProvider();
        $script = IntuneScript::factory()->create(['script_content' => 'Write-Output "old"']);
        $workflow = $this->workflow($script);
        $first = $this->requestScript($workflow);
        $script->update(['script_content' => 'Write-Output "new"']);

        (new SubmitIntuneScript($first->id))->handle(app(GraphClient::class));
        $second = $this->requestScript($workflow);
        (new SubmitIntuneScript($second->id))->handle(app(GraphClient::class));

        $this->assertSame('accepted', $first->fresh()->status);
        $this->assertSame('accepted', $second->fresh()->status);
        $this->assertSame(2, $this->published);
        $this->assertSame('Write-Output "old"', base64_decode(array_values($this->policies)[0]['remediationScriptContent']));
        $this->assertSame('Write-Output "new"', base64_decode(array_values($this->policies)[1]['remediationScriptContent']));
        $this->assertNotSame($first->fresh()->script_policy_id, $second->fresh()->script_policy_id);
    }

    public function test_unchanged_code_reuses_its_verified_publication(): void
    {
        $this->configure();
        $this->fakeProvider();
        $script = IntuneScript::factory()->create();
        $workflow = $this->workflow($script);
        $first = $this->requestScript($workflow);
        (new SubmitIntuneScript($first->id))->handle(app(GraphClient::class));
        $second = $this->requestScript($workflow);

        (new SubmitIntuneScript($second->id))->handle(app(GraphClient::class));

        $this->assertSame(1, $this->published);
        $this->assertSame(2, $this->started);
        $this->assertSame('accepted', $second->fresh()->status);
    }

    public function test_remote_code_changes_are_rejected_before_another_device_start(): void
    {
        $this->configure();
        $this->fakeProvider();
        $script = IntuneScript::factory()->create();
        $workflow = $this->workflow($script);
        $first = $this->requestScript($workflow);
        (new SubmitIntuneScript($first->id))->handle(app(GraphClient::class));
        $this->policies[$first->fresh()->script_policy_id]['remediationScriptContent'] = base64_encode('Write-Output "changed-in-Intune"');
        $second = $this->requestScript($workflow);

        (new SubmitIntuneScript($second->id))->handle(app(GraphClient::class));

        $this->assertSame('failed', $second->fresh()->status);
        $this->assertSame(1, $this->started);
    }

    public function test_disabled_local_script_does_not_publish_or_run(): void
    {
        $this->configure();
        $this->fakeProvider();
        $script = IntuneScript::factory()->create();
        $execution = $this->requestScript($this->workflow($script));
        $script->update(['enabled' => false]);

        (new SubmitIntuneScript($execution->id))->handle(app(GraphClient::class));

        $this->assertSame('failed', $execution->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_uncertain_publication_is_recovered_without_uploading_a_duplicate_package(): void
    {
        $this->configure();
        $this->fakeProvider();
        $this->disconnect = true;
        $script = IntuneScript::factory()->create();
        $workflow = $this->workflow($script);
        $first = $this->requestScript($workflow);
        (new SubmitIntuneScript($first->id))->handle(app(GraphClient::class));
        $this->assertSame('failed', $first->fresh()->status);
        $this->assertSame(0, $this->started);
        $second = $this->requestScript($workflow);

        (new SubmitIntuneScript($second->id))->handle(app(GraphClient::class));

        $this->assertSame('accepted', $second->fresh()->status);
        $this->assertSame(1, $this->published);
        $this->assertSame(1, $this->started);
    }

    public function test_local_script_dry_run_never_uploads_or_executes_code(): void
    {
        $this->configure();
        $script = IntuneScript::factory()->create();

        $run = Flow::test($this->workflow($script));

        $this->assertTrue($run->is_test);
        $this->assertDatabaseCount('intune_script_executions', 0);
        Queue::assertNotPushed(SubmitIntuneScript::class);
        Http::assertNothingSent();
    }

    public function test_manual_publication_does_not_start_a_device(): void
    {
        $this->configure();
        $this->fakeProvider();
        $script = IntuneScript::factory()->create();

        Livewire::test(ManageIntuneScripts::class)->mountAction(TestAction::make('publish')->table($script))
            ->callMountedAction()->assertNotified('Script version ready in Intune');

        $this->assertSame(1, $this->published);
        $this->assertSame(0, $this->started);
        $this->assertDatabaseCount('intune_script_executions', 0);
    }

    public function test_builder_selects_local_scripts_and_preserves_existing_intune_node_configuration(): void
    {
        $this->configure();
        $script = IntuneScript::factory()->create();
        $this->get('/infravo/workflows')->assertOk();

        Livewire::test(ManageNode::class)->call('open', 'local', RunIntunePowerShell::class, ['script_source' => 'local', 'local_script_id' => $script->id])
            ->assertSchemaStateSet(['config.script_source' => 'local', 'config.local_script_id' => $script->id])
            ->assertFormFieldExists('config.local_script_id', fn ($field): bool => array_key_exists($script->id, $field->getOptions()));
        Livewire::test(ManageNode::class)->call('open', 'existing', RunIntunePowerShell::class, ['script_policy_id' => '55555555-5555-4555-8555-555555555555'])
            ->assertSchemaStateSet(['config.script_source' => 'intune', 'config.script_policy_id' => '55555555-5555-4555-8555-555555555555']);

        Http::assertNothingSent();
    }

    public function test_unknown_publication_without_a_remote_match_is_not_created_again(): void
    {
        $this->configure();
        $this->fakeProvider();
        $this->disconnect = true;
        $script = IntuneScript::factory()->create();
        $workflow = $this->workflow($script);
        $first = $this->requestScript($workflow);
        (new SubmitIntuneScript($first->id))->handle(app(GraphClient::class));
        $this->policies = [];
        $second = $this->requestScript($workflow);

        (new SubmitIntuneScript($second->id))->handle(app(GraphClient::class));

        $this->assertSame('failed', $second->fresh()->status);
        $this->assertSame(1, $this->published);
        $this->assertSame(0, $this->started);
    }
}
