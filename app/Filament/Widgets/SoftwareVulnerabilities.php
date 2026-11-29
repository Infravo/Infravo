<?php

namespace App\Filament\Widgets;

use App\DomainAccess;
use App\Filament\Resources\SoftwareAdvisoryMatches\SoftwareAdvisoryMatchResource;
use App\Locales;
use App\Models\SecurityAdvisory;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareProduct;
use App\Services\Advisories\AdvisoryFeed;
use App\Services\Vulnerabilities\VulnerabilityImporter;
use Filament\Actions\Action;
use LaBoiteACode\FilamentDashboardWidgets\Data\RecentItem;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\RecentItemsWidget;

class SoftwareVulnerabilities extends RecentItemsWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 10;

    protected string $view = 'filament.widgets.software-vulnerabilities';

    public function getHeading(): ?string
    {
        return __('Software vulnerabilities');
    }

    public function getHeadingDescription(): ?string
    {
        return __('Open matches from BSI advisories and CVEs · the five most critical.');
    }

    public function getEmptyStateHeading(): string
    {
        return __('No open matches');
    }

    public function getEmptyStateDescription(): ?string
    {
        return __('There is currently no unreviewed security advisory for the recorded software.');
    }

    protected ?string $emptyStateIcon = 'heroicon-o-shield-check';

    public function getColumnSpan(): int|string|array
    {
        return ['default' => 12, 'xl' => IntuneComplianceOverview::canView() ? 6 : 12];
    }

    public static function canView(): bool
    {
        return DomainAccess::canRead(SoftwareProduct::class) && (AdvisoryFeed::isEnabled() || VulnerabilityImporter::isEnabled());
    }

    protected function getLimit(): int
    {
        return 5;
    }

    protected function getItems(): array
    {
        abort_unless(static::canView(), 403);

        $source = fn (string $advisoryColumn, string $vulnerabilityColumn): string => "coalesce((select {$advisoryColumn} from security_advisories where security_advisories.id = software_advisory_matches.security_advisory_id),"
            ." (select {$vulnerabilityColumn} from vulnerabilities where vulnerabilities.id = software_advisory_matches.vulnerability_id))";
        $classification = "coalesce((select case classification when 'kritisch' then 0 when 'hoch' then 1 when 'mittel' then 2 else 3 end from security_advisories where security_advisories.id = software_advisory_matches.security_advisory_id),"
            .' (select case when cvss_score >= 9 then 0 when cvss_score >= 7 then 1 when cvss_score >= 4 then 2 else 3 end from vulnerabilities where vulnerabilities.id = software_advisory_matches.vulnerability_id))';

        return SoftwareAdvisoryMatch::query()->with(['product', 'advisory', 'vulnerability'])
            ->where('status', 'open')
            ->orderByRaw($source('kev', 'kev').' desc')->orderByRaw($classification)->orderByRaw($source('published_at', 'published_at').' desc')
            ->limit($this->getLimit())->get()
            ->map(fn (SoftwareAdvisoryMatch $match): RecentItem => RecentItem::make($match->product->name, $match->title())
                ->meta($match->reference().($match->publishedAt() !== null ? ' · '.$match->publishedAt()->format(Locales::dateFormat()) : ''))
                ->badge($match->isExploited() ? __('Exploited') : __(SecurityAdvisory::CLASSIFICATIONS[$match->classification()] ?? 'Unknown'))
                ->badgeColor($match->isExploited() || in_array($match->classification(), ['kritisch', 'hoch'], true) ? 'danger' : 'warning')
                ->url(SoftwareAdvisoryMatchResource::getUrl()))->all();
    }

    protected function getViewAllUrl(): string
    {
        abort_unless(static::canView(), 403);

        return SoftwareAdvisoryMatchResource::getUrl();
    }

    public function viewAllAction(): Action
    {
        return parent::viewAllAction()->label(__('All matches'));
    }
}
