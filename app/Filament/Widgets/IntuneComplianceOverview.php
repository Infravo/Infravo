<?php

namespace App\Filament\Widgets;

use App\DomainAccess;
use App\Filament\Resources\Assets\AssetResource;
use App\IntuneCompliance;
use App\Models\Asset;
use Filament\Actions\Action;
use LaBoiteACode\FilamentDashboardWidgets\Data\RecentItem;
use LaBoiteACode\FilamentDashboardWidgets\Widgets\RecentItemsWidget;

class IntuneComplianceOverview extends RecentItemsWidget
{
    protected static bool $isLazy = false;

    protected static ?int $sort = 11;

    protected string $view = 'filament.widgets.intune-compliance';

    public function getHeading(): ?string
    {
        return __('Device compliance');
    }

    public function getHeadingDescription(): ?string
    {
        return __('Issues from Microsoft Intune · click to open the filtered device list.');
    }

    public function getEmptyStateHeading(): string
    {
        return __('No Intune devices');
    }

    public function getEmptyStateDescription(): ?string
    {
        return __('Issues appear here as soon as devices have been synchronised from Intune.');
    }

    protected ?string $emptyStateIcon = 'heroicon-o-shield-check';

    public function getColumnSpan(): int|string|array
    {
        return ['default' => 12, 'xl' => SoftwareVulnerabilities::canView() ? 6 : 12];
    }

    public static function canView(): bool
    {
        return DomainAccess::canRead(Asset::class) && IntuneCompliance::enabled();
    }

    protected function getLimit(): int
    {
        return 6;
    }

    protected function getItems(): array
    {
        abort_unless(static::canView(), 403);
        $summary = IntuneCompliance::summary();
        if ($summary['devices'] === 0) {
            return [];
        }
        $items = [];
        foreach (IntuneCompliance::CHECKS as $check => $label) {
            $count = $summary['counts'][$check];
            $items[] = RecentItem::make(__($label), $count === 0 ? __('No issues') : __(':count of :devices devices', ['count' => $count, 'devices' => $summary['devices']]))
                ->badge($count === 0 ? __('OK') : (string) $count)->badgeColor($count === 0 ? 'success' : 'danger')
                ->url(AssetResource::getUrl('index', ['filters' => ['intune_state' => ['value' => $check]]]));
        }
        $unlinked = $summary['unlinked'];
        $items[] = RecentItem::make(__('Without inventory assignment'), $unlinked === 0 ? __('All Intune devices are assigned') : __(':count Intune devices without an inventory entry', ['count' => $unlinked]))
            ->badge($unlinked === 0 ? __('OK') : (string) $unlinked)->badgeColor($unlinked === 0 ? 'success' : 'warning')->url(AssetResource::getUrl('index'));
        $withoutIntune = count(IntuneCompliance::assetIds('no_intune'));
        $items[] = RecentItem::make(__('Clients without Intune'), $withoutIntune === 0 ? __('All clients in use are in Intune') : __(':count clients in use not in Intune', ['count' => $withoutIntune]))
            ->badge($withoutIntune === 0 ? __('OK') : (string) $withoutIntune)->badgeColor($withoutIntune === 0 ? 'success' : 'warning')
            ->url(AssetResource::getUrl('index', ['filters' => ['intune_state' => ['value' => 'no_intune']]]));

        return $items;
    }

    protected function getViewAllUrl(): string
    {
        abort_unless(static::canView(), 403);

        return AssetResource::getUrl();
    }

    public function viewAllAction(): Action
    {
        return parent::viewAllAction()->label(__('All devices'));
    }
}
