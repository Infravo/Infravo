<?php

namespace App\Jobs;

use App\ApplicationSettings;
use App\Services\Directory\DirectorySync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncDirectory implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 1800;

    public static function isDueForScheduledSync(): bool
    {
        if (! DirectorySync::enabled()) {
            return false;
        }
        $last = Cache::get('directory:sync-job');

        return $last === null || Carbon::parse($last['at'])->lte(now()->subMinutes((int) app(ApplicationSettings::class)->values()['directory_sync_interval_minutes']));
    }

    public function handle(DirectorySync $sync): void
    {
        $this->status('running');
        try {
            $sync->run();
            $this->status('completed');
        } catch (Throwable $exception) {
            $this->status('failed', $exception->getMessage());
            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $this->status('failed', $exception?->getMessage());
    }

    private function status(string $status, ?string $message = null): void
    {
        Cache::put('directory:sync-job', ['status' => $status, 'message' => $message === null ? null : mb_substr($message, 0, 300), 'at' => now()->toIso8601String()], now()->addDay());
    }
}
