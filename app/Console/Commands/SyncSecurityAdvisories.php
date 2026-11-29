<?php

namespace App\Console\Commands;

use App\Services\Advisories\AdvisoryFeed;
use App\Services\Advisories\AdvisoryMatcher;
use Illuminate\Console\Command;
use RuntimeException;

class SyncSecurityAdvisories extends Command
{
    protected $signature = 'advisories:sync';

    protected $description = 'Loads new BSI security advisories and matches them against the software in use';

    public function handle(AdvisoryFeed $feed, AdvisoryMatcher $matcher): int
    {
        if (! AdvisoryFeed::isEnabled()) {
            $this->info('The vulnerability check is disabled in the settings.');

            return self::SUCCESS;
        }
        try {
            $advisories = $feed->sync();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $matches = $matcher->run();
        $this->info($advisories.' advisories updated, '.$matches.' new matches.');

        return self::SUCCESS;
    }
}
