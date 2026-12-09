<?php

namespace App\Filament\Resources\SoftwareAdvisoryMatches\RelationManagers;

use App\Filament\Resources\Assets\AssetResource;
use App\Filament\Resources\SoftwareAdvisoryMatches\SoftwareAdvisoryMatchResource;
use App\Models\SoftwareAdvisoryMatch;
use App\Models\SoftwareInstallation;
use App\Models\SoftwareProduct;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/** The devices with the matched software, each with its installed version checked against the CVE. */
class InstallationsRelationManager extends RelationManager
{
    protected static string $relationship = 'installations';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Devices');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord);
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        /** @var SoftwareAdvisoryMatch $ownerRecord */
        return (string) $ownerRecord->installations()->count();
    }

    public function table(Table $table): Table
    {
        /** @var SoftwareAdvisoryMatch $match */
        $match = $this->getOwnerRecord();

        return $table->defaultSort('last_seen_at', 'desc')->columns([
            TextColumn::make('device')->label(__('Device'))->placeholder('—')->weight('medium')
                ->state(fn (SoftwareInstallation $record): ?string => $record->deviceName())
                ->url(fn (SoftwareInstallation $record): ?string => $record->device() !== null && Gate::allows('view', $record->device()) ? AssetResource::getUrl('view', ['record' => $record->device()]) : null),
            TextColumn::make('user')->label(__('Responsible'))->placeholder('—')
                ->state(fn (SoftwareInstallation $record): ?string => $record->device()?->assignedUser?->name ?? ($record->intuneDevice?->data['userDisplayName'] ?? null)),
            TextColumn::make('version')->label(__('Installed version'))->badge()->searchable()->sortable()
                ->state(fn (SoftwareInstallation $record): string => $record->version === '' ? '—' : $record->version)
                ->formatStateUsing(fn (string $state): string => SoftwareAdvisoryMatchResource::versionLabel($match, $state))
                ->color(fn (string $state): string => SoftwareAdvisoryMatchResource::versionColor($match->installedVersionStatus($state))),
            TextColumn::make('source')->label(__('Origin'))->formatStateUsing(fn (string $state): string => __(SoftwareProduct::SOURCES[$state] ?? $state))->badge()->color('gray'),
            TextColumn::make('last_seen_at')->label(__('Last seen'))->dateTime()->sortable()->placeholder('—'),
        ])->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['asset.assignedUser', 'intuneDevice.asset.assignedUser']))
            ->emptyStateHeading(__('No installations'))->emptyStateDescription(__('The software is no longer recorded on any device.'));
    }
}
