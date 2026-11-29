<?php

namespace App\Http\Middleware;

use App\Api\ApiAccess;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Tokens only work for users with access to the Infravo panel; access is checked again on every request. */
class EnsureInfravoUser
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(ApiAccess::userMayUse($request->user()), 403, 'This user may not use the API.');
        Filament::setCurrentPanel(Filament::getPanel('infravo'));
        $request->attributes->set('infravo.via', $request->is('mcp*') ? 'mcp' : 'api');

        return $next($request);
    }
}
