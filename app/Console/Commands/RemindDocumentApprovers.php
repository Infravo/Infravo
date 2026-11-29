<?php

namespace App\Console\Commands;

use App\ApplicationSettings;
use App\DocumentWorkflow;
use Illuminate\Console\Command;

class RemindDocumentApprovers extends Command
{
    protected $signature = 'documents:remind';

    protected $description = 'Checks quote deadlines and reminds authorized people of open document approvals';

    public function handle(): int
    {
        app(ApplicationSettings::class)->apply();
        DocumentWorkflow::remind();

        return self::SUCCESS;
    }
}
