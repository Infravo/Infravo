<?php

namespace App\Http\Middleware;

use App\Api\ApiAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureApiEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(ApiAccess::enabled(), 403, 'The API is not enabled in the settings.');

        return $next($request);
    }
}
