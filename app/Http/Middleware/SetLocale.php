<?php

namespace App\Http\Middleware;

use App\Locales;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Activates the signed-in user's language, otherwise the default language from the settings. */
class SetLocale
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        Locales::use(Locales::for($user instanceof User ? $user : null));

        return $next($request);
    }
}
