<?php

namespace App\Services\Advisories;

use App\ApplicationSettings;
use App\LocalDate;
use App\Locales;
use App\Models\SecurityAdvisory;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareInstallation;
use App\Models\Task;

/** Creates exactly one task with a due date and the affected devices for each urgent open match. */
class AdvisoryTasks
{
    public static function enabled(): bool
    {
        return (bool) app(ApplicationSettings::class)->values()['advisory_tasks_enabled'];
    }

    public function create(): int
    {
        if (! self::enabled()) {
            return 0;
        }
        $created = 0;
        $matches = SoftwareAdvisoryMatch::with(['product', 'advisory', 'vulnerability'])->whereNull('task_id')->where('status', 'open')
            ->urgentSince(now()->subDays(AdvisoryMatcher::ALERT_WINDOW_DAYS))->get();
        foreach ($matches as $match) {
            $task = $this->task($match);
            $match->forceFill(['task_id' => $task->id])->save();
            $created++;
        }

        return $created;
    }

    private function task(SoftwareAdvisoryMatch $match): Task
    {
        $critical = $match->isExploited() || $match->classification() === 'kritisch';
        $task = new Task([
            'title' => mb_substr(__('Check vulnerability: :product (:reference)', ['product' => $match->product->name, 'reference' => $match->reference()]), 0, 255),
            'description' => $this->description($match),
            'priority' => $critical ? 'urgent' : 'high',
            'due_on' => LocalDate::today()->addDays($critical ? 3 : 14)->toDateString(),
        ]);
        $task->save();
        $task->assets()->sync($this->assetIds($match));

        return $task;
    }

    private function description(SoftwareAdvisoryMatch $match): string
    {
        $classification = __(SecurityAdvisory::CLASSIFICATIONS[$match->classification()] ?? '—');
        $vulnerability = $match->vulnerability;
        $lines = $vulnerability !== null ? [
            $vulnerability->kev_name ?? $vulnerability->summary(),
            $vulnerability->cvss_score !== null
                ? __('CVE: :cve · Severity: :severity (CVSS :score)', ['cve' => $vulnerability->cve_id, 'severity' => $classification, 'score' => Locales::number($vulnerability->cvss_score, 1)])
                : __('CVE: :cve · Severity: :severity', ['cve' => $vulnerability->cve_id, 'severity' => $classification]),
        ] : [
            $match->advisory->title,
            __('BSI advisory: :wid · Criticality: :classification', ['wid' => $match->advisory->wid, 'classification' => $classification]),
            'CVEs: '.(implode(', ', array_slice($match->advisory->cves, 0, 10)) ?: '—'),
        ];
        if ($match->isExploited()) {
            $lines[] = __('Warning: according to CISA, at least one vulnerability is already being actively exploited (KEV catalog).');
        }
        if ($vulnerability?->kev_action !== null) {
            $lines[] = __('Recommended action according to CISA: :action', ['action' => $vulnerability->kev_action]);
        }
        if ($match->epss() !== null) {
            $lines[] = __('Exploit probability (EPSS): :percent%', ['percent' => Locales::number($match->epss() * 100, 1)]);
        }
        $lines[] = $match->version_status === 'affected'
            ? __('According to the vendor, an installed version is in the affected range. Please update and assess the match under "Vulnerabilities".')
            : __('The match is based on the product name. Please check whether the installed version is affected and assess the match under "Vulnerabilities".');
        $lines[] = $match->url();

        return implode("\n", $lines);
    }

    /** @return list<int> */
    private function assetIds(SoftwareAdvisoryMatch $match): array
    {
        return SoftwareInstallation::query()->where('software_product_id', $match->software_product_id)->with('intuneDevice')->get()
            ->map(fn (SoftwareInstallation $installation): ?int => $installation->asset_id ?? $installation->intuneDevice?->asset_id)
            ->filter()->unique()->take(50)->values()->all();
    }
}
