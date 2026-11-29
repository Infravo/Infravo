<?php

namespace App\Jobs;

use App\Models\Asset;
use App\Models\IntuneScript;
use App\Models\IntuneScriptExecution;
use App\Models\User;
use App\Services\Intune\GraphClient;
use App\Services\Intune\ScriptPublisher;
use App\Services\Intune\ScriptRequests;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Packstub\Flow\Facades\Flow;
use Packstub\Flow\Models\WorkflowWait;
use Throwable;

class SubmitIntuneScript implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public int $executionId) {}

    public function handle(GraphClient $graph): void
    {
        $lock = Cache::lock('intune:execution:'.$this->executionId, 180);
        if (! $lock->get()) {
            return;
        }
        try {
            $this->process($graph);
        } finally {
            $lock->release();
        }
    }

    private function process(GraphClient $graph): void
    {
        $execution = IntuneScriptExecution::find($this->executionId);
        if ($execution === null) {
            return;
        }
        if (in_array($execution->status, ['accepted', 'failed', 'unknown'], true)) {
            $this->resolve($execution);

            return;
        }
        if (IntuneScriptExecution::whereKey($execution->id)->where('status', 'queued')->update(['status' => 'dispatching', 'updated_at' => now()]) !== 1) {
            $this->finish($execution, 'unknown', __('The outcome of a previous submission attempt is unclear. No automatic retry.'));

            return;
        }
        $lock = Cache::lock('intune:script:'.hash('sha256', $execution->tenant_id.$execution->managed_device_id.$execution->script_policy_id), 180);
        if (! $lock->get()) {
            $this->finish($execution, 'failed', __('Another request for this device and script is being submitted right now.'));

            return;
        }
        try {
            $wait = WorkflowWait::find($execution->workflow_wait_id);
            $actor = User::find($execution->requested_by_id);
            $asset = Asset::find($execution->asset_id);
            if ($wait === null || ! $wait->isPending() || $wait->expires_at?->isPast() || $wait->workflow === null || $actor === null || ! $actor->hasRole('super_admin') || $asset === null || ScriptRequests::administrator($wait->workflow)->id !== $actor->id) {
                $this->finish($execution, 'failed', __('The workflow request or its authorization is no longer valid.'));

                return;
            }
            $tenant = $graph->tenantId();
            $device = ScriptRequests::device($asset, $tenant);
            if ($tenant !== $execution->tenant_id || $device->managed_device_id !== $execution->managed_device_id) {
                $this->finish($execution, 'failed', __('The Intune assignment has changed since the request was created.'));

                return;
            }
            if ($execution->script_hash !== null) {
                $localScript = IntuneScript::find($execution->local_script_id);
                $snapshot = $execution->script_snapshot;
                if ($localScript === null || ! $localScript->enabled || ! is_array($snapshot) || IntuneScript::snapshotHash($snapshot) !== $execution->script_hash) {
                    $this->finish($execution, 'failed', __('The local script version is no longer available or was disabled.'));

                    return;
                }
                $policyId = (new ScriptPublisher($graph))->publish($localScript, $snapshot, $actor);
                $execution->forceFill(['script_policy_id' => $policyId])->save();
            } else {
                $script = collect($graph->scripts())->first(fn (array $row): bool => strtolower($row['id']) === $execution->script_policy_id);
                if ($script === null) {
                    $this->finish($execution, 'failed', __('The selected remediation is no longer available in Intune.'));

                    return;
                }
                $execution->forceFill(['script_name' => mb_substr((string) $script['displayName'], 0, 255)])->save();
            }
            $wait->refresh();
            $currentDevice = ScriptRequests::device($asset->fresh(), $graph->tenantId());
            if (! $wait->isPending() || $wait->expires_at?->isPast() || ! $actor->fresh()?->hasRole('super_admin')
                || $currentDevice->managed_device_id !== $execution->managed_device_id
                || ($execution->script_hash !== null && ! $localScript->fresh()?->enabled)) {
                $this->finish($execution, 'failed', __('The request was changed, ended or disabled before it started on the device.'));

                return;
            }
            $response = $graph->submit($execution->managed_device_id, $execution->script_policy_id);
            if ($response->status() === 204) {
                $this->finish($execution, 'accepted', __('Intune accepted the request. It runs asynchronously; this does not prove success yet.'));
            } elseif ($response->status() >= 400 && $response->status() < 500) {
                $this->finish($execution, 'failed', __('Intune rejected the request (HTTP :status). Check permissions, license and device requirements.', ['status' => $response->status()]));
            } else {
                $this->finish($execution, 'unknown', __('Intune did not clearly confirm receipt. Check the device status in Intune before starting again.'));
            }
        } catch (ConnectionException) {
            $this->finish($execution, 'unknown', __('The connection was interrupted during submission. The request is not retried automatically.'));
        } catch (ValidationException $exception) {
            $this->finish($execution, 'failed', collect($exception->errors())->flatten()->first() ?? __('The Intune configuration, authorization or device assignment is no longer valid.'));
        } catch (Throwable) {
            $this->finish($execution, 'unknown', __('The submission could not be completed with certainty. No automatic retry.'));
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $execution = IntuneScriptExecution::find($this->executionId);
        if ($execution !== null && ! in_array($execution->status, ['accepted', 'failed', 'unknown'], true)) {
            $this->finish($execution, 'unknown', __('Processing was interrupted. Check the request in Intune before starting again.'));
        }
    }

    private function finish(IntuneScriptExecution $execution, string $status, string $message): void
    {
        $execution->forceFill(['status' => $status, 'message' => $message, 'submitted_at' => now()])->save();
        activity('intune')->performedOn($execution)->causedBy(User::find($execution->requested_by_id))->event($status)
            ->withProperties(['asset_id' => $execution->asset_id, 'script_policy_id' => $execution->script_policy_id])->log('Intune script request: '.$status);
        $this->resolve($execution);
    }

    private function resolve(IntuneScriptExecution $execution): void
    {
        $wait = WorkflowWait::find($execution->workflow_wait_id);
        if ($wait?->isPending()) {
            Flow::resolveWait($wait, $execution->status, ['execution_id' => $execution->id, 'asset_id' => $execution->asset_id,
                'script_policy_id' => $execution->script_policy_id, 'status' => $execution->status, 'message' => $execution->message]);
        }
    }
}
