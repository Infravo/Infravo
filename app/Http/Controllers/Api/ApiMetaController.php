<?php

namespace App\Http\Controllers\Api;

use App\Api\OpenApiBuilder;
use App\Api\RecordService;
use App\Http\Controllers\Controller;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class ApiMetaController extends Controller
{
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();

        return response()->json(['data' => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'token' => $token instanceof PersonalAccessToken
                ? ['name' => is_string($token->name) ? $token->name : null, 'abilities' => $token->abilities,
                    'expires_at' => $token->expires_at instanceof CarbonInterface ? $token->expires_at->toIso8601String() : null]
                : ['name' => null, 'abilities' => ['*'], 'expires_at' => null],
        ]]);
    }

    public function openApi(OpenApiBuilder $builder): JsonResponse
    {
        return response()->json($builder->build(url('/api/v1')));
    }

    public function resources(Request $request, RecordService $records): JsonResponse
    {
        return response()->json(['data' => $records->describeFor($request->user())]);
    }
}
