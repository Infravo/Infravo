<?php

namespace App\Console\Commands;

use App\Services\Entra\ProfilePhotos;
use Illuminate\Console\Command;
use Throwable;

class SyncEntraPhotosCommand extends Command
{
    protected $signature = 'entra:sync-photos';

    protected $description = 'Fetches user profile photos from Microsoft Entra ID';

    public function handle(ProfilePhotos $photos): int
    {
        if (! ProfilePhotos::enabled()) {
            $this->info('The Entra integration is not enabled in the settings.');

            return self::SUCCESS;
        }
        try {
            $result = $photos->syncAll();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info($result['checked'].' users checked, '.$result['updated'].' photos imported, '.$result['removed'].' removed.');

        return self::SUCCESS;
    }
}
