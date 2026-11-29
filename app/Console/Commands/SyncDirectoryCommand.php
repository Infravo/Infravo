<?php

namespace App\Console\Commands;

use App\Services\Directory\DirectorySync;
use Illuminate\Console\Command;
use Throwable;

class SyncDirectoryCommand extends Command
{
    protected $signature = 'directory:sync';

    protected $description = 'Synchronizes user accounts with the on-premises Active Directory';

    public function handle(DirectorySync $sync): int
    {
        if (! DirectorySync::enabled()) {
            $this->info('Synchronization with the Active Directory is not enabled in the settings.');

            return self::SUCCESS;
        }
        try {
            $result = $sync->run();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $this->info($result['users'].' accounts, '.$result['created'].' new, '.$result['disabled'].' disabled, '.$result['removed'].' removed, '.$result['tasks'].' tasks'.($result['baseline'] ? ' (baseline recorded, no tasks)' : '').'.');

        return self::SUCCESS;
    }
}
