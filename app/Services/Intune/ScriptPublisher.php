<?php

namespace App\Services\Intune;

use App\Models\IntuneScript;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ScriptPublisher
{
    public const string DETECTION = "exit 1\r\n";

    public function __construct(private GraphClient $graph) {}

    /** @param array<string, mixed> $snapshot */
    public function publish(IntuneScript $script, array $snapshot, User $actor): string
    {
        abort_unless($actor->fresh()?->hasRole('super_admin'), 403);
        IntuneScript::validateSnapshot($snapshot);
        $tenant = $this->graph->tenantId();
        $hash = IntuneScript::snapshotHash($snapshot);

        try {
            return Cache::lock('intune:publication:'.$script->id, 180)->block(1, function () use ($script, $snapshot, $tenant, $hash, $actor): string {
                $script->refresh();
                if (! $script->enabled) {
                    throw ValidationException::withMessages(['intune' => __('The local PowerShell script is disabled.')]);
                }
                $key = $tenant.':'.$hash;
                $state = ($script->publications ?? [])[$key] ?? null;
                $marker = 'Infravo-script:'.$script->id.':'.$hash;
                if (($state['status'] ?? null) === 'published' && Str::isUuid($state['policy_id'] ?? '')) {
                    $this->verify($state['policy_id'], $snapshot);

                    return $state['policy_id'];
                }
                if (in_array($state['status'] ?? null, ['publishing', 'unknown'], true)) {
                    $matches = collect($this->graph->scripts())->filter(fn (array $row): bool => str_starts_with((string) ($row['description'] ?? ''), $marker."\n"));
                    if ($matches->count() !== 1) {
                        throw ValidationException::withMessages(['intune' => __('The previous publication is unclear. The package cannot yet be found unambiguously in Intune. Please check again later; no second package is created automatically.')]);
                    }
                    $id = strtolower($matches->first()['id']);
                    $this->verify($id, $snapshot);
                    $this->remember($script, $key, ['status' => 'published', 'policy_id' => $id]);

                    return $id;
                }
                $this->remember($script, $key, ['status' => 'publishing']);
                try {
                    $response = $this->graph->createScript([
                        '@odata.type' => '#microsoft.graph.deviceHealthScript',
                        'displayName' => mb_substr('Infravo · '.$snapshot['name'].' · '.substr($hash, 0, 12), 0, 200),
                        'description' => $marker."\n".mb_substr($script->description ?? '', 0, 700),
                        'publisher' => 'Infravo', 'version' => '1.0', 'deviceHealthScriptType' => 'deviceHealthScript',
                        'detectionScriptContent' => base64_encode(self::DETECTION), 'remediationScriptContent' => base64_encode($snapshot['script_content']),
                        'runAsAccount' => $snapshot['run_as_account'], 'runAs32Bit' => $snapshot['run_as_32_bit'],
                        'enforceSignatureCheck' => false, 'isGlobalScript' => false,
                    ]);
                } catch (ConnectionException) {
                    $this->remember($script, $key, ['status' => 'unknown']);
                    throw ValidationException::withMessages(['intune' => __('The publication was not clearly confirmed. The run on the device was not requested. The next attempt first searches Intune for the package.')]);
                } catch (ValidationException $exception) {
                    $this->remember($script, $key, ['status' => 'failed']);
                    throw $exception;
                }
                if ($response->status() !== 201 || ! Str::isUuid($response->json('id') ?? '')) {
                    $knownRejection = $response->status() >= 400 && $response->status() < 500;
                    $this->remember($script, $key, ['status' => $knownRejection ? 'failed' : 'unknown']);
                    throw ValidationException::withMessages(['intune' => __('Script publication not confirmed (HTTP :status). Check DeviceManagementScripts.ReadWrite.All and admin consent. The run on the device was not requested.', ['status' => $response->status()])]);
                }
                $id = strtolower($response->json('id'));
                $this->remember($script, $key, ['status' => 'published', 'policy_id' => $id]);
                activity('intune-scripts')->performedOn($script)->causedBy($actor)->event('published')
                    ->withProperties(['version' => $hash, 'tenant_id' => $tenant, 'policy_id' => $id])->log('PowerShell script published in Intune');

                return $id;
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['intune' => __('This script is being published. Please start the job again once publishing has finished.')]);
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function verify(string $id, array $snapshot): void
    {
        $remote = $this->graph->script($id);
        if (base64_decode($remote['remediationScriptContent'] ?? '', true) !== $snapshot['script_content']
            || base64_decode($remote['detectionScriptContent'] ?? '', true) !== self::DETECTION
            || ($remote['runAsAccount'] ?? null) !== $snapshot['run_as_account']
            || ($remote['runAs32Bit'] ?? null) !== $snapshot['run_as_32_bit']
            || ($remote['enforceSignatureCheck'] ?? null) !== false) {
            throw ValidationException::withMessages(['intune' => __('The published Intune version was changed. Execution aborted; check the script and package.')]);
        }
    }

    /** @param array<string, mixed> $state */
    private function remember(IntuneScript $script, string $key, array $state): void
    {
        $publications = $script->publications ?? [];
        $publications[$key] = [...$state, 'at' => now()->toIso8601String()];
        DB::table('intune_scripts')->where('id', $script->id)->update(['publications' => json_encode($publications, JSON_THROW_ON_ERROR)]);
        $script->refresh();
    }
}
