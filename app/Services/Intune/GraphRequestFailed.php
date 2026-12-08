<?php

namespace App\Services\Intune;

use Illuminate\Validation\ValidationException;

/** A Microsoft Graph request that came back with an error status; the status tells a missing permission from other failures. */
class GraphRequestFailed extends ValidationException
{
    public ?int $httpStatus = null;

    public static function forStatus(int $status): self
    {
        $exception = static::withMessages(['intune' => __('Intune request failed (HTTP :status). Check the credentials, admin consent and permissions.', ['status' => $status])]);
        $exception->httpStatus = $status;

        return $exception;
    }
}
