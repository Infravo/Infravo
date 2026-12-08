<?php

namespace App\Services\Intune;

use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;

/**
 * A Microsoft Graph request that came back with an error status. The status tells a missing permission from other failures;
 * Graph's own error code and message explain the rest.
 */
class GraphRequestFailed extends ValidationException
{
    public ?int $httpStatus = null;

    public ?string $graphError = null;

    public static function forStatus(int $status, ?string $graphError = null): self
    {
        $exception = static::withMessages(['intune' => __('Intune request failed (HTTP :status). Check the credentials, admin consent and permissions.', ['status' => $status])]);
        $exception->httpStatus = $status;
        $exception->graphError = $graphError;

        return $exception;
    }

    public static function forResponse(Response $response): self
    {
        $code = $response->json('error.code');
        $message = $response->json('error.message');
        $parts = array_filter([is_string($code) ? $code : null, is_string($message) ? $message : null], fn (?string $part): bool => filled($part));
        $error = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', implode(': ', $parts)));

        return static::forStatus($response->status(), $error === '' ? null : mb_substr($error, 0, 300));
    }
}
