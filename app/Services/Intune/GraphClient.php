<?php

namespace App\Services\Intune;

use App\ApplicationSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class GraphClient
{
    private ?string $accessToken = null;

    public function __construct(private ApplicationSettings $settings) {}

    public function tenantId(): string
    {
        $values = $this->settings->values();
        if (! $values['intune_enabled'] || ! Str::isUuid($values['intune_tenant_id'] ?? '') || ! Str::isUuid($values['intune_client_id'] ?? '') || blank($this->settings->secret('intune_client_secret'))) {
            throw ValidationException::withMessages(['intune' => __('Microsoft Intune is disabled or not yet fully configured.')]);
        }

        return strtolower($values['intune_tenant_id']);
    }

    /** @return list<array<string, mixed>> */
    public function devices(): array
    {
        return $this->all('/v1.0/deviceManagement/managedDevices', ['$select' => 'id,azureADDeviceId,deviceName,serialNumber,manufacturer,model,operatingSystem,osVersion,complianceState,managementAgent,lastSyncDateTime,userId,userPrincipalName,userDisplayName,wiFiMacAddress,isEncrypted,totalStorageSpaceInBytes,freeStorageSpaceInBytes']);
    }

    /** @return list<array<string, mixed>> */
    public function detectedApps(string $deviceId): array
    {
        if (! Str::isUuid($deviceId)) {
            throw ValidationException::withMessages(['intune' => __('Invalid Intune device ID.')]);
        }

        return $this->all('/v1.0/deviceManagement/managedDevices/'.strtolower($deviceId).'/detectedApps', [], requireUuidIds: false);
    }

    /** @return list<array<string, mixed>> */
    public function scripts(): array
    {
        if (! $this->settings->values()['intune_scripts_enabled']) {
            throw ValidationException::withMessages(['intune' => __('Script execution via Intune is not enabled.')]);
        }

        $scripts = $this->all('/beta/deviceManagement/deviceHealthScripts', ['$select' => 'id,displayName,description,version,runAsAccount']);
        Cache::put('intune:scripts:'.$this->tenantId(), collect($scripts)->mapWithKeys(fn (array $script): array => [strtolower($script['id']) => mb_substr((string) ($script['displayName'] ?? $script['id']), 0, 255)])->all(), now()->addDay());

        return $scripts;
    }

    public function submit(string $deviceId, string $scriptId): Response
    {
        if (! Str::isUuid($deviceId) || ! Str::isUuid($scriptId) || ! $this->settings->values()['intune_scripts_enabled']) {
            throw ValidationException::withMessages(['intune' => __('Invalid script target or script execution disabled.')]);
        }

        return $this->authenticated()->post('https://graph.microsoft.com/beta/deviceManagement/managedDevices/'.$deviceId.'/initiateOnDemandProactiveRemediation', ['scriptPolicyId' => $scriptId]);
    }

    /** @param array<string, mixed> $payload */
    public function createScript(array $payload): Response
    {
        if (! $this->settings->values()['intune_scripts_enabled']) {
            throw ValidationException::withMessages(['intune' => __('Script execution via Intune is not enabled.')]);
        }

        return $this->authenticated()->post('https://graph.microsoft.com/beta/deviceManagement/deviceHealthScripts', $payload);
    }

    /** @return array<string, mixed> */
    public function script(string $id): array
    {
        if (! Str::isUuid($id)) {
            throw ValidationException::withMessages(['intune' => __('Invalid remediation ID.')]);
        }

        return $this->get('/beta/deviceManagement/deviceHealthScripts/'.$id, ['$select' => 'id,detectionScriptContent,remediationScriptContent,runAsAccount,runAs32Bit,enforceSignatureCheck']);
    }

    public function test(): string
    {
        $this->get('/v1.0/deviceManagement/managedDevices', ['$select' => 'id', '$top' => 1]);
        if ($this->settings->values()['intune_scripts_enabled']) {
            $this->scripts();
        }

        return $this->settings->values()['intune_scripts_enabled']
            ? __('Access to the device inventory confirmed. Remediation catalog readable. The execution permission is only checked when a job actually runs.')
            : __('Access to the device inventory confirmed. Script execution is turned off.');
    }

    /** @return list<array<string, mixed>> */
    private function all(string $path, array $query, bool $requireUuidIds = true): array
    {
        $rows = [];
        $next = null;
        $seen = [];
        for ($page = 0; $page < 500; $page++) {
            $result = $this->get($path, $next === null ? $query : [], $next);
            if (! isset($result['value']) || ! is_array($result['value']) || ! array_is_list($result['value'])) {
                throw ValidationException::withMessages(['intune' => __('Intune returned an invalid device list.')]);
            }
            foreach ($result['value'] as $row) {
                if (! is_array($row) || ($requireUuidIds && ! Str::isUuid($row['id'] ?? ''))) {
                    throw ValidationException::withMessages(['intune' => __('Intune returned an invalid record.')]);
                }
                $rows[] = $row;
            }
            $next = $result['@odata.nextLink'] ?? null;
            if ($next === null) {
                return $rows;
            }
            if (! is_string($next) || isset($seen[$next])) {
                break;
            }
            $seen[$next] = true;
        }
        throw ValidationException::withMessages(['intune' => __('The Intune paging could not be read completely.')]);
    }

    private function get(string $path, array $query = [], ?string $next = null): array
    {
        $url = $next ?? 'https://graph.microsoft.com'.$path;
        $parts = parse_url($url);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== 'graph.microsoft.com' || ($parts['path'] ?? '') !== $path || isset($parts['pass']) || isset($parts['user']) || isset($parts['port']) || isset($parts['fragment'])) {
            throw ValidationException::withMessages(['intune' => __('Unsafe Intune next link was rejected.')]);
        }
        try {
            $response = $this->authenticated()->get($url, $query);
        } catch (ConnectionException) {
            throw ValidationException::withMessages(['intune' => __('Microsoft Intune is currently unreachable.')]);
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw ValidationException::withMessages(['intune' => __('Intune request failed (HTTP :status). Check the credentials, admin consent and permissions.', ['status' => $response->status()])]);
        }

        return $response->json();
    }

    private function authenticated(): PendingRequest
    {
        $tenant = $this->tenantId();
        if ($this->accessToken === null) {
            try {
                $response = $this->http()->asForm()->post('https://login.microsoftonline.com/'.$tenant.'/oauth2/v2.0/token', [
                    'client_id' => $this->settings->values()['intune_client_id'], 'client_secret' => $this->settings->secret('intune_client_secret'),
                    'scope' => 'https://graph.microsoft.com/.default', 'grant_type' => 'client_credentials',
                ]);
            } catch (ConnectionException) {
                throw ValidationException::withMessages(['intune' => __('Microsoft sign-in is currently unreachable.')]);
            }
            if (! $response->successful() || ! is_string($response->json('access_token')) || blank($response->json('access_token'))) {
                throw ValidationException::withMessages(['intune' => __('Microsoft sign-in failed. Check the tenant, app ID and secret.')]);
            }
            $this->accessToken = $response->json('access_token');
        }

        return $this->http()->withToken($this->accessToken);
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(10)->timeout(40)->withOptions(['allow_redirects' => false]);
    }
}
