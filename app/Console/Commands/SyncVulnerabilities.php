<?php

namespace App\Console\Commands;

use App\Services\Advisories\AdvisoryMatcher;
use App\Services\Advisories\AdvisoryTasks;
use App\Services\Vulnerabilities\VulnerabilityImporter;
use App\Services\Vulnerabilities\VulnerabilityMatcher;
use Illuminate\Console\Command;
use RuntimeException;

class SyncVulnerabilities extends Command
{
    protected $signature = 'vulnerabilities:sync';

    protected $description = 'Loads new CVEs from NVD and CIRCL, flags them using the KEV catalog and matches them against the software in use';

    public function handle(VulnerabilityImporter $importer, VulnerabilityMatcher $matcher, AdvisoryTasks $tasks, AdvisoryMatcher $advisories): int
    {
        if (! VulnerabilityImporter::isEnabled()) {
            $this->info('The CVE import is disabled in the settings.');

            return self::SUCCESS;
        }
        try {
            $result = $importer->sync();
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        $matches = $matcher->match();
        $tasks->create();
        $advisories->notify();
        $this->info($result['nvd'].' CVEs saved from the NVD, '.$result['kev'].' KEV changes, '.$result['circl'].' added from CIRCL, '
            .$result['epss'].' EPSS values, '.$result['pruned'].' old CVEs deleted, '.$matches.' new matches.');

        return self::SUCCESS;
    }
}
