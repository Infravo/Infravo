<?php

namespace App\Services\Advisories;

use App\Models\SecurityAdvisory;
use App\Services\Vulnerabilities\EpssClient;
use App\Services\Vulnerabilities\KevCatalog;

/** Adds public exploit data to advisories with matches: CISA KEV (actively exploited) and FIRST EPSS (probability). */
class AdvisoryEnrichment
{
    public const string KEV_URL = KevCatalog::URL;

    public const string EPSS_URL = EpssClient::URL;

    public function __construct(private KevCatalog $kevCatalog, private EpssClient $epssClient) {}

    /** @return int Number of updated advisories */
    public function sync(): int
    {
        $advisories = SecurityAdvisory::whereHas('matches')->where(fn ($query) => $query->whereNull('enriched_at')->orWhere('enriched_at', '<', now()->subDay()))->get();
        if ($advisories->isEmpty()) {
            return 0;
        }
        $kev = $this->kevCatalog->cveIds();
        $epss = $this->epssClient->scores($advisories->pluck('cves')->flatten()->unique()->values()->all());
        foreach ($advisories as $advisory) {
            $scores = array_filter(array_map(fn (string $cve): ?float => $epss[$cve]['epss'] ?? null, $advisory->cves), fn (?float $score): bool => $score !== null);
            $advisory->forceFill([
                'kev' => array_intersect($advisory->cves, $kev) !== [],
                'epss' => $scores === [] ? null : max($scores),
                'enriched_at' => now(),
            ])->save();
        }

        return $advisories->count();
    }
}
