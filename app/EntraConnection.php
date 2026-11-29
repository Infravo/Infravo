<?php

namespace App;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class EntraConnection
{
    public function test(?string $tenant): string
    {
        Validator::make(['entra_tenant_id' => $tenant], ['entra_tenant_id' => ['required', 'uuid']])->validate();
        $issuer = 'https://login.microsoftonline.com/'.strtolower($tenant).'/v2.0';
        try {
            $response = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->acceptJson()->get($issuer.'/.well-known/openid-configuration');
            if (! $response->successful() || $response->json('issuer') !== $issuer) {
                throw new \RuntimeException;
            }
        } catch (\Throwable) {
            throw ValidationException::withMessages(['entra' => __('The Entra tenant is not reachable or returns no matching OpenID configuration.')]);
        }

        return __('Entra tenant reachable. Client ID, secret and user mapping are checked at SSO sign-in.');
    }
}
