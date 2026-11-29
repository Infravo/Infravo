<?php

namespace App\Http\Middleware;

use App\ApplicationSettings;
use App\Locales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApplyApplicationSettings
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        app(ApplicationSettings::class)->apply();
        Locales::use(Locales::default());

        return $next($request);
    }
}
