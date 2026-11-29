<?php

namespace App\Http\Middleware;

use App\Auth\ResolveSsoUser;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSsoConfigured
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('infravo/oauth/*', 'support/oauth/*', 'oauth/callback/*')) {
            $provider = $request->route('provider') ?? basename($request->path());
            abort_unless(ResolveSsoUser::isConfigured((string) $provider), 404);
        }

        return $next($request);
    }
}
