<?php

namespace App\Console\Commands;

use App\DeadlineReminders;
use Illuminate\Console\Command;

class RemindDeadlines extends Command
{
    protected $signature = 'deadlines:remind';

    protected $description = 'Reminds the IT role of expiring warranties, support periods and notice periods';

    public function handle(): int
    {
        $this->info(DeadlineReminders::run().' deadlines reported.');

        return self::SUCCESS;
    }
}
