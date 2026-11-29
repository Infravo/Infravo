<?php

namespace App\Services\Intune;

use App\ApplicationSettings;
use App\Models\Asset;
use App\Models\IntuneDevice;
use App\Models\User;
use Illuminate\Validation\ValidationException;
use Packstub\Flow\Models\Workflow;

class ScriptRequests
{
    public static function administrator(Workflow $workflow): User
    {
        $identifier = $workflow->updated_by ?: $workflow->created_by;
        $user = is_string($identifier) && str_contains($identifier, '@') ? User::where('email', $identifier)->first() : User::find($identifier);
        if ($user === null || ! $user->hasRole('super_admin')) {
            throw ValidationException::withMessages(['intune' => __('The responsible workflow administrator is no longer authorised. Save the workflow again as an administrator.')]);
        }

        return $user;
    }

    public static function device(Asset $asset, string $tenant): IntuneDevice
    {
        $device = $asset->intuneDevice()->first();
        if ($asset->status === 'retired' || $device === null || ! $device->is_present || $device->tenant_id !== $tenant || strcasecmp($device->data['operatingSystem'] ?? '', 'Windows') !== 0) {
            throw ValidationException::withMessages(['intune' => __('The asset must be an active, linked Windows device in the configured Intune tenant.')]);
        }
        if (! app(ApplicationSettings::class)->values()['intune_scripts_enabled']) {
            throw ValidationException::withMessages(['intune' => __('Intune script execution is disabled.')]);
        }

        return $device;
    }
}
