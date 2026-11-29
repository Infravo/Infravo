<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SecurityAdvisory extends Model
{
    use HasFactory;

    public const array CLASSIFICATIONS = ['niedrig' => 'Low', 'mittel' => 'Medium', 'hoch' => 'High', 'kritisch' => 'Critical'];

    public const array ALERT_CLASSIFICATIONS = ['hoch', 'kritisch'];

    /** From this exploit probability (EPSS, 0 to 1) on, an advisory counts as urgent. */
    public const float EPSS_ALERT = 0.5;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['cves' => 'array', 'product_names' => 'array', 'no_patch' => 'boolean', 'kev' => 'boolean', 'epss' => 'float', 'published_at' => 'datetime', 'enriched_at' => 'datetime'];
    }

    /** Advisories that should be handled quickly: high severity, actively exploited (CISA KEV) or high exploit probability. */
    public function scopeUrgent(Builder $query): Builder
    {
        return $query->where(fn (Builder $urgent) => $urgent->whereIn('classification', self::ALERT_CLASSIFICATIONS)->orWhere('kev', true)->orWhere('epss', '>=', self::EPSS_ALERT));
    }

    public function isExploited(): bool
    {
        return $this->kev;
    }

    public function matches(): HasMany
    {
        return $this->hasMany(SoftwareAdvisoryMatch::class);
    }
}
