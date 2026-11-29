<?php

namespace App\Workflows\Actions;

use App\ApplicationSettings;
use App\Jobs\SubmitIntuneScript;
use App\Models\Asset;
use App\Models\IntuneScript;
use App\Models\IntuneScriptExecution;
use App\Services\Intune\GraphClient;
use App\Services\Intune\ScriptRequests;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Packstub\Flow\Contracts\Waitable;
use Packstub\Flow\Engine\Runner;
use Packstub\Flow\Models\WorkflowWait;
use Packstub\Flow\Nodes\Action;
use Packstub\Flow\Support\WaitRequest;

class RunIntunePowerShell extends Action implements Waitable
{
    public function getName(): string
    {
        return 'PowerShell via Intune';
    }

    public function getDescription(): string
    {
        return __('Request a PowerShell script from Infravo or an existing Intune remediation on a Windows asset. “Accepted” confirms the request, not the success of the script.');
    }

    public function getIcon(): ?string
    {
        return 'heroicon-o-command-line';
    }

    public function getOutputs(): array
    {
        return ['accepted' => __('Accepted by Intune'), 'failed' => __('Request rejected'), 'unknown' => __('Submission unclear'), 'timed_out' => __('Timed out')];
    }

    public function getFormSchema(): array
    {
        return [
            Select::make('target')->label(__('Target device'))->options(['selected' => __('Fixed asset'), 'workflow_asset' => __('Asset from the workflow')])->default('selected')->required()->live(),
            Select::make('asset_id')->label(__('Asset'))->searchable()->preload()
                ->options(fn (): array => Asset::where('status', '!=', 'retired')->whereHas('intuneDevice', fn ($query) => $query
                    ->where('tenant_id', strtolower(app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? ''))->where('is_present', true)->where('data->operatingSystem', 'Windows'))
                    ->get()->mapWithKeys(fn (Asset $asset): array => [$asset->id => $asset->asset_tag.' · '.$asset->name])->all())
                ->visible(fn (Get $get): bool => $get('target') !== 'workflow_asset')->required(fn (Get $get): bool => $get('target') !== 'workflow_asset'),
            Select::make('script_source')->label(__('Script source'))->options(['local' => __('PowerShell script maintained in Infravo'), 'intune' => __('Existing Intune remediation')])->default('local')->required()->live()
                ->afterStateHydrated(function ($component, Get $get): void {
                    if (blank($get('local_script_id')) && filled($get('script_policy_id'))) {
                        $component->state('intune');
                    }
                })->afterStateUpdated(function (Set $set): void {
                    $set('local_script_id', null);
                    $set('script_policy_id', null);
                }),
            Select::make('local_script_id')->label(__('PowerShell script'))->searchable()->preload()
                ->options(fn (): array => IntuneScript::where('enabled', true)->orderBy('name')->get()->mapWithKeys(fn (IntuneScript $script): array => [$script->id => $script->name.' · '.substr($script->fingerprint(), 0, 8)])->all())
                ->visible(fn (Get $get): bool => $get('script_source') === 'local')->required(fn (Get $get): bool => $get('script_source') === 'local')
                ->helperText(__('Maintain scripts under Automation → PowerShell scripts. The request records the code version at the time it starts.')),
            Select::make('script_policy_id')->label(__('Intune remediation'))->searchable()->preload()
                ->visible(fn (Get $get): bool => $get('script_source') === 'intune')->required(fn (Get $get): bool => $get('script_source') === 'intune')
                ->options(fn (): array => Cache::get('intune:scripts:'.strtolower(app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? ''), []))
                ->helperText(__('Enable script execution under Settings → Integrations → Microsoft Intune and test the saved connection to load the catalog. The Intune Management Extension and matching remediation licenses are required.')),
        ];
    }

    public function createWait(array $config, array $payload): WaitRequest
    {
        $asset = ($config['target'] ?? 'selected') === 'workflow_asset' ? ($payload['model'] ?? null) : Asset::find($config['asset_id'] ?? null);
        $source = $config['script_source'] ?? (filled($config['local_script_id'] ?? null) ? 'local' : 'intune');
        $script = $source === 'local' ? IntuneScript::find($config['local_script_id'] ?? null) : null;
        if (! $asset instanceof Asset || ! in_array($source, ['local', 'intune'], true)
            || ($source === 'local' ? $script === null || ! $script->enabled : ! Str::isUuid($config['script_policy_id'] ?? ''))) {
            throw ValidationException::withMessages(['intune' => __('Select an existing asset and an available script.')]);
        }
        if (! Runner::currentRun()?->is_test) {
            $run = Runner::currentRun();
            if ($run === null) {
                throw ValidationException::withMessages(['intune' => __('This action may only run inside a workflow.')]);
            }
            ScriptRequests::administrator($run->workflow);
            ScriptRequests::device($asset->fresh(), app(GraphClient::class)->tenantId());
        }

        return new WaitRequest(type: 'intune', outcomes: ['accepted', 'failed', 'unknown'], timeoutSeconds: 900,
            meta: ['title' => __('Intune script request'), 'asset_id' => $asset->id, 'script_source' => $source,
                'script_policy_id' => $source === 'intune' ? strtolower($config['script_policy_id']) : null,
                'local_script_id' => $script?->id, 'script_hash' => $script?->fingerprint()]);
    }

    public function afterWaitCreated(WorkflowWait $wait, array $config, array $payload): void
    {
        $actor = ScriptRequests::administrator($wait->workflow);
        $asset = Asset::findOrFail($wait->meta['asset_id']);
        $tenant = app(GraphClient::class)->tenantId();
        $device = ScriptRequests::device($asset, $tenant);
        $scriptId = $wait->meta['script_policy_id'];
        $script = filled($wait->meta['local_script_id'] ?? null) ? IntuneScript::findOrFail($wait->meta['local_script_id']) : null;
        if ($script !== null && (! $script->enabled || $script->fingerprint() !== $wait->meta['script_hash'])) {
            throw ValidationException::withMessages(['intune' => __('The script version has changed in the meantime. Start the workflow again.')]);
        }
        $execution = DB::transaction(function () use ($wait, $asset, $actor, $tenant, $device, $scriptId, $script): IntuneScriptExecution {
            WorkflowWait::whereKey($wait->id)->lockForUpdate()->firstOrFail();
            $execution = IntuneScriptExecution::where('workflow_wait_id', $wait->id)->first() ?? new IntuneScriptExecution;
            if (! $execution->exists) {
                $execution->forceFill(['workflow_wait_id' => $wait->id,
                    'asset_id' => $asset->id, 'requested_by_id' => $actor->id, 'tenant_id' => $tenant, 'managed_device_id' => $device->managed_device_id,
                    'script_policy_id' => $scriptId, 'script_name' => $script?->name ?? (Cache::get('intune:scripts:'.$tenant, [])[$scriptId] ?? $scriptId),
                    'local_script_id' => $script?->id, 'script_hash' => $script?->fingerprint(), 'script_snapshot' => $script?->snapshot()])->save();
            }

            return $execution;
        });
        SubmitIntuneScript::dispatch($execution->id)->afterCommit();
    }

    public function handle(array $config, array $payload): void {}
}
