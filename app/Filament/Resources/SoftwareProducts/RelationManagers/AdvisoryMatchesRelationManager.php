<?php

namespace App\Filament\Resources\SoftwareProducts\RelationManagers;

use App\Filament\Resources\SoftwareAdvisoryMatches\SoftwareAdvisoryMatchResource;
use App\Models\SoftwareProduct;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** The BSI advisories and CVEs matched against this software, with the same columns and review as the vulnerability list. */
class AdvisoryMatchesRelationManager extends RelationManager
{
    protected static string $relationship = 'advisoryMatches';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Vulnerability matches');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return SoftwareAdvisoryMatchResource::canViewAny() && parent::canViewForRecord($ownerRecord, $pageClass);
    }

    /** Number of open matches, i.e. those still waiting for a review. */
    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        /** @var SoftwareProduct $ownerRecord */
        $open = $ownerRecord->advisoryMatches()->where('status', 'open')->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        return 'danger';
    }

    public function table(Table $table): Table
    {
        return SoftwareAdvisoryMatchResource::matchTable($table, forProduct: true)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['product', 'advisory', 'vulnerability', 'reviewedBy', 'task']));
    }
}
