<?php

namespace App\Filament\Resources\Suppliers\RelationManagers;

use App\Filament\Resources\ProcurementRequests\ProcurementRequestResource;
use App\Models\ProcurementRequestItem;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class ProcurementItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'procurementItems';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Procurement items');
    }

    public function mount(): void
    {
        $this->authorizeRecords();
        parent::mount();
    }

    private function authorizeRecords(): void
    {
        Gate::authorize('view', $this->getOwnerRecord());
        abort_unless(ProcurementRequestResource::canViewAny(), 403);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord) && ProcurementRequestResource::canViewAny();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table->modifyQueryUsing(function (Builder $query): Builder {
            $this->authorizeRecords();

            return $query->with('request')->whereHas('request', fn (Builder $requests): Builder => $requests->whereIn('procurement_requests.id', ProcurementRequestResource::getEloquentQuery()->select('procurement_requests.id')));
        })
            ->columns([
                TextColumn::make('request.number')->label(__('Procurement')),
                TextColumn::make('description')->label(__('Item'))->searchable(),
                TextColumn::make('quantity')->label(__('Quantity')),
            ])->recordActions([
                ActionGroup::make([Action::make('open')->label(__('Open procurement'))->icon('heroicon-o-arrow-top-right-on-square')
                    ->authorize(fn (ProcurementRequestItem $record): bool => Gate::allows('view', $record->request))
                    ->url(fn (ProcurementRequestItem $record): string => ProcurementRequestResource::getUrl('view', ['record' => $record->request]))])
                    ->iconButton()->hiddenLabel()->color('gray'),
            ]);
    }
}
