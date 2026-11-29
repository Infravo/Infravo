<?php

namespace Database\Factories;

use App\Models\SecurityAdvisory;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SecurityAdvisory> */
class SecurityAdvisoryFactory extends Factory
{
    public function definition(): array
    {
        $wid = 'WID-SEC-2026-'.fake()->unique()->numerify('####');

        return ['wid' => $wid, 'title' => 'Example: multiple vulnerabilities', 'classification' => 'hoch', 'base_score' => 80, 'status' => 'NEU',
            'no_patch' => false, 'cves' => ['CVE-2026-'.fake()->numerify('#####')], 'product_names' => ['Example product'],
            'published_at' => now(), 'url' => 'https://wid.cert-bund.de/portal/wid/securityadvisory?name='.$wid];
    }
}
