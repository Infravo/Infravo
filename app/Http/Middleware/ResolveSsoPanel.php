<?php

namespace App\Http\Middleware;

use Closure;
use DutchCodingCompany\FilamentSocialite\Http\Middleware\PanelFromUrlQuery;
use Filament\Http\Middleware\SetUpPanel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveSsoPanel
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('infravo/oauth/callback/*', 'support/oauth/callback/*')) {
            $state = $request->input('state');
            $expected = $request->session()->get('state');
            if (is_string($state) && is_string($expected) && hash_equals($expected, $state)) {
                $panel = PanelFromUrlQuery::decrypt($request);
                abort_unless(in_array($panel, ['infravo', 'support'], true), 404);

                return (new SetUpPanel)->handle($request, $next, $panel);
            }
        }

        return $next($request);
    }
}
