<?php

namespace App\Filament\Resources\ExternalServiceProviders\RelationManagers;

use App\DomainAccess;
use App\Filament\Resources\SoftwareProducts\SoftwareProductResource;
use App\Models\ExternalServiceProvider;
use App\Models\SoftwareProduct;
use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class SoftwareProductsRelationManager extends RelationManager
{
    protected static string $relationship = 'softwareProducts';

    protected static ?string $inverseRelationship = 'serviceProviders';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Software');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof ExternalServiceProvider && Gate::allows('view', $ownerRecord)
            && DomainAccess::canRead(SoftwareProduct::class);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('name')->modelLabel(__('Software'))->pluralModelLabel(__('Software'))->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('Software'))->searchable()->sortable(),
                TextColumn::make('vendor')->label(__('Manufacturer'))->searchable()->sortable()->placeholder('—'),
            ])->headerActions([
                AttachAction::make()->label(__('Link software'))->modalHeading(__('Link software'))->attachAnother(false)
                    ->preloadRecordSelect()->recordSelectSearchColumns(['name', 'vendor'])
                    ->recordSelectOptionsQuery(fn (Builder $query): Builder => $query->whereIn($query->qualifyColumn('id'), SoftwareProductResource::getEloquentQuery()->select('id')))
                    ->authorize(fn (): bool => Gate::allows('update', new SoftwareProduct) && SoftwareProductResource::canViewAny())
                    ->after(function (array $data): void {
                        activity('external_service_providers')->performedOn($this->getOwnerRecord())->causedBy(auth()->user())->event('software_attached')
                            ->withProperties(['software_product_id' => (int) ($data['recordId'] ?? 0)])->log('Software linked');
                    }),
            ])->recordActions([
                DetachAction::make()->label(__('Remove link'))->modalHeading(__('Remove link'))
                    ->authorize(fn (): bool => Gate::allows('update', new SoftwareProduct))
                    ->after(function (Model $record): void {
                        activity('external_service_providers')->performedOn($this->getOwnerRecord())->causedBy(auth()->user())->event('software_detached')
                            ->withProperties(['software_product_id' => $record->getKey()])->log('Software link removed');
                    }),
            ])->emptyStateHeading(__('No software linked'))->emptyStateDescription(__('Link the software this service provider is responsible for.'));
    }
}
