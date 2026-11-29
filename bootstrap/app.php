<?php

use App\Http\Middleware\AddSecurityHeaders;
use App\Http\Middleware\ApplyApplicationSettings;
use App\Http\Middleware\EnsureApiEnabled;
use App\Http\Middleware\EnsureInfravoUser;
use App\Http\Middleware\EnsureSsoConfigured;
use App\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') === '*' ? '*' : (filled(env('TRUSTED_PROXIES')) ? array_map('trim', explode(',', (string) env('TRUSTED_PROXIES'))) : null));
        $middleware->alias(['api.enabled' => EnsureApiEnabled::class, 'api.infravo' => EnsureInfravoUser::class, 'locale' => SetLocale::class]);
        $middleware->append(AddSecurityHeaders::class);
        $middleware->append(ApplyApplicationSettings::class);
        $middleware->append(EnsureSsoConfigured::class);
        $middleware->web(append: [SetLocale::class]);
        $middleware->redirectGuestsTo(fn (): string => route('filament.infravo.auth.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
