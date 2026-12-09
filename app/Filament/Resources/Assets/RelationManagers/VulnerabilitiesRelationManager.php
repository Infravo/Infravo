<?php

namespace App\Filament\Resources\Assets\RelationManagers;

use App\Filament\Resources\SoftwareAdvisoryMatches\SoftwareAdvisoryMatchResource;
use App\Models\Asset;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareInstallation;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** The vulnerability matches of the software installed on the device, with its installed versions. */
class VulnerabilitiesRelationManager extends RelationManager
{
    protected static string $relationship = 'softwareInstallations';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Vulnerability matches');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord) && SoftwareAdvisoryMatchResource::canViewAny();
    }

    /** Number of open matches, i.e. those still waiting for a review. */
    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        /** @var Asset $ownerRecord */
        $open = self::matches($ownerRecord)->where('status', 'open')->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        return 'danger';
    }

    /** @return Builder<SoftwareAdvisoryMatch> */
    public static function matches(Asset $asset): Builder
    {
        return SoftwareAdvisoryMatch::query()->whereIn('software_product_id', SoftwareInstallation::query()->onAsset($asset->id)->select('software_product_id'));
    }

    public function table(Table $table): Table
    {
        /** @var Asset $asset */
        $asset = $this->getOwnerRecord();

        return SoftwareAdvisoryMatchResource::matchTable($table->query(fn (): Builder => self::matches($asset)->with(['product', 'advisory', 'vulnerability', 'reviewedBy', 'task'])), asset: $asset);
    }
}
