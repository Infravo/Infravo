<?php

use App\Api\ResourceRegistry;
use App\Http\Controllers\Api\ApiMetaController;
use App\Http\Controllers\Api\ApiResourceController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware(['api.enabled', 'auth:sanctum', 'api.infravo', 'locale', 'throttle:infravo-api'])->group(function (): void {
    Route::get('me', [ApiMetaController::class, 'me']);
    Route::get('resources', [ApiMetaController::class, 'resources']);
    Route::get('openapi.json', [ApiMetaController::class, 'openApi']);

    $resources = app(ResourceRegistry::class)->slugs();
    Route::prefix('{resource}')->whereIn('resource', $resources)->group(function (): void {
        Route::get('/', [ApiResourceController::class, 'index']);
        Route::post('/', [ApiResourceController::class, 'store']);
        Route::get('{id}', [ApiResourceController::class, 'show'])->whereNumber('id');
        Route::patch('{id}', [ApiResourceController::class, 'update'])->whereNumber('id');
        Route::delete('{id}', [ApiResourceController::class, 'destroy'])->whereNumber('id');
    });
});
