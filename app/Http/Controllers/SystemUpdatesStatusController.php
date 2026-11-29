<?php

namespace App\Http\Controllers;

use App\Services\System\SystemUpdates;
use Illuminate\Http\JsonResponse;

class SystemUpdatesStatusController extends Controller
{
    public function __invoke(): JsonResponse
    {
        abort_unless(auth()->user()?->can('View:SystemUpdates'), 403);
        $updates = SystemUpdates::make();
        $job = $updates->job();

        return response()->json([
            'version' => $updates->installedVersion(), 'updater' => $updates->updaterAvailable(), 'busy' => $updates->isBusy(),
            'job' => $job === null ? null : [
                'id' => $job['id'], 'action' => $job['action'], 'version' => $job['version'], 'state' => $job['state'], 'step' => $job['step'],
                'started_at' => $job['started_at']?->toIso8601String(), 'finished_at' => $job['finished_at']?->toIso8601String(),
            ],
            'log' => $updates->jobLog(),
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
