<?php

namespace App\Models;

use App\Services\Vulnerabilities\VersionRange;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/** A match between software in use and a BSI advisory or a single CVE. */
class SoftwareAdvisoryMatch extends Model
{
    use HasFactory;

    public const array STATUSES = ['open' => 'Open', 'affected' => 'Affected', 'not_affected' => 'Not affected', 'resolved' => 'Fixed'];

    public const array SOURCES = ['bsi' => 'BSI', 'cve' => 'CVE'];

    public const array VERSION_STATUSES = ['affected' => 'Version affected', 'unknown' => 'Version unclear'];

    /** Result of checking one installed version against the matched CVE product, see installedVersionStatus(). */
    public const array INSTALLED_VERSION_STATUSES = ['affected' => 'Affected', 'unknown' => 'Unclear', 'not_affected' => 'Not affected'];

    /** @var list<array<string, string>>|null Version ranges of the matched CVE product, loaded on first use. */
    private ?array $matchedRanges = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['reviewed_at' => 'datetime', 'notified_at' => 'datetime'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(SoftwareProduct::class, 'software_product_id');
    }

    public function advisory(): BelongsTo
    {
        return $this->belongsTo(SecurityAdvisory::class, 'security_advisory_id');
    }

    public function vulnerability(): BelongsTo
    {
        return $this->belongsTo(Vulnerability::class);
    }

    /** Every installation of the matched software, on any device. */
    public function installations(): HasMany
    {
        return $this->hasMany(SoftwareInstallation::class, 'software_product_id', 'software_product_id');
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    /** Urgent matches for advisories or CVEs published in the last days or newly known to be exploited. */
    public function scopeUrgentSince(Builder $query, Carbon $since): Builder
    {
        return $query->where(fn (Builder $urgent) => $urgent
            ->whereHas('advisory', fn (Builder $advisory) => $advisory->urgent()->where('published_at', '>=', $since))
            ->orWhereHas('vulnerability', fn (Builder $vulnerability) => $vulnerability->urgent()
                ->where(fn (Builder $recent) => $recent->where('published_at', '>=', $since)->orWhere('kev_added_on', '>=', $since->toDateString()))));
    }

    public function source(): string
    {
        return $this->vulnerability_id !== null ? 'cve' : 'bsi';
    }

    /** WID of the BSI advisory or the CVE ID. */
    public function reference(): string
    {
        return $this->vulnerability?->cve_id ?? (string) $this->advisory?->wid;
    }

    public function title(): string
    {
        return $this->vulnerability?->summary() ?? (string) $this->advisory?->title;
    }

    public function classification(): ?string
    {
        return $this->vulnerability !== null ? $this->vulnerability->classification() : $this->advisory?->classification;
    }

    public function isExploited(): bool
    {
        return (bool) ($this->vulnerability?->kev ?? $this->advisory?->kev);
    }

    public function epss(): ?float
    {
        return $this->vulnerability !== null ? $this->vulnerability->epss : $this->advisory?->epss;
    }

    public function publishedAt(): ?Carbon
    {
        return $this->vulnerability !== null ? $this->vulnerability->published_at : $this->advisory?->published_at;
    }

    public function url(): string
    {
        return $this->vulnerability?->nvdUrl() ?? (string) $this->advisory?->url;
    }

    /** @return list<string> */
    public function cves(): array
    {
        return $this->vulnerability !== null ? [$this->vulnerability->cve_id] : ($this->advisory->cves ?? []);
    }

    /**
     * Whether one installed version is in the affected ranges of the matched CVE product: affected, unknown or not_affected.
     * Null for BSI advisories, which name no version ranges.
     */
    public function installedVersionStatus(string $version): ?string
    {
        if ($this->vulnerability === null) {
            return null;
        }
        $this->matchedRanges ??= collect($this->vulnerability->affected ?? [])
            ->filter(fn (array $item): bool => trim(($item['vendor'] ?? '').' '.($item['product'] ?? '')) === $this->matched_product_name)
            ->flatMap(fn (array $item): array => $item['ranges'] ?? [])->values()->all();

        return VersionRange::status($this->matchedRanges, [$version]) ?? 'not_affected';
    }

    /** For sorting: exploited vulnerabilities first, then by severity (0 to 100). */
    public function priority(): int
    {
        $severity = $this->vulnerability !== null ? (int) round(($this->vulnerability->cvss_score ?? 0) * 10) : (int) $this->advisory?->base_score;

        return ($this->isExploited() ? 1000 : 0) + $severity;
    }
}
