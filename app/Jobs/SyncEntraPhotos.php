<?php

namespace App\Jobs;

use App\Services\Entra\ProfilePhotos;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncEntraPhotos implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public int $uniqueFor = 900;

    public function handle(ProfilePhotos $photos): void
    {
        $photos->syncAll();
    }

    public function failed(?Throwable $exception): void
    {
        Cache::forever('entra:photos', ['checked' => 0, 'updated' => 0, 'removed' => 0, 'at' => now()->toIso8601String(), 'error' => $exception?->getMessage()]);
    }
}
