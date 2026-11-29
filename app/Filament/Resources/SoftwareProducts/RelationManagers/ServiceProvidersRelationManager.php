<?php

namespace App\Filament\Resources\SoftwareProducts\RelationManagers;

use App\DomainAccess;
use App\Filament\Resources\ExternalServiceProviders\ExternalServiceProviderResource;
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

class ServiceProvidersRelationManager extends RelationManager
{
    protected static string $relationship = 'serviceProviders';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Service providers');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof SoftwareProduct && Gate::allows('view', $ownerRecord)
            && DomainAccess::canRead(ExternalServiceProvider::class);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table->recordTitleAttribute('name')->modelLabel(__('Service provider'))->pluralModelLabel(__('Service providers'))->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label(__('Name'))->searchable()->sortable(),
                TextColumn::make('specialty')->label(__('Specialty'))->searchable()->placeholder('—'),
                TextColumn::make('email')->label(__('E-mail'))->placeholder('—'),
                TextColumn::make('phone')->label(__('Phone'))->placeholder('—'),
            ])->headerActions([
                AttachAction::make()->label(__('Link service provider'))->modalHeading(__('Link service provider'))->attachAnother(false)
                    ->preloadRecordSelect()->recordSelectSearchColumns(['name', 'specialty'])
                    ->recordSelectOptionsQuery(fn (Builder $query): Builder => $query->whereIn($query->qualifyColumn('id'), ExternalServiceProviderResource::getEloquentQuery()->select('id')))
                    ->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
                    ->after(function (array $data): void {
                        activity('software_products')->performedOn($this->getOwnerRecord())->causedBy(auth()->user())->event('service_provider_attached')
                            ->withProperties(['external_service_provider_id' => (int) ($data['recordId'] ?? 0)])->log('Service provider linked');
                    }),
            ])->recordActions([
                DetachAction::make()->label(__('Unlink'))->modalHeading(__('Unlink'))
                    ->authorize(fn (): bool => Gate::allows('update', $this->getOwnerRecord()))
                    ->after(function (Model $record): void {
                        activity('software_products')->performedOn($this->getOwnerRecord())->causedBy(auth()->user())->event('service_provider_detached')
                            ->withProperties(['external_service_provider_id' => $record->getKey()])->log('Service provider unlinked');
                    }),
            ])->emptyStateHeading(__('No service providers linked'))->emptyStateDescription(__('Link service providers who maintain or support this software.'));
    }
}
