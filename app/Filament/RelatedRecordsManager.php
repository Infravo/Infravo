<?php

namespace App\Filament;

use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Task;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\ViewAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

abstract class RelatedRecordsManager extends RelationManager
{
    protected static ?string $targetResource;

    protected static ?string $contextField = null;

    public function mount(): void
    {
        $this->authorizeRecords();
        parent::mount();
    }

    private function authorizeRecords(): void
    {
        Gate::authorize('view', $this->getOwnerRecord());
        abort_unless(static::$targetResource::canViewAny(), 403);
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return Gate::allows('view', $ownerRecord) && static::$targetResource::canViewAny();
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    /** The table queries the target resource; the relationship only supplies the IDs. This keeps pivot columns like `updated_at` out of sorting and search. */
    public function table(Table $table): Table
    {
        $resource = static::$targetResource;
        $model = $resource::getModel();
        $key = (new $model)->qualifyColumn('id');
        $resource::configureTable($table);
        foreach ($table->getFlatActions() as $action) {
            $action->authorize(false)->hidden();
        }
        foreach ($table->getFlatBulkActions() as $action) {
            $action->authorize(false)->hidden();
        }

        return $table->query(fn (): Builder => $resource::getEloquentQuery()->whereIn($key, $this->getRelationship()->getQuery()->select($key)))
            ->modifyQueryUsing(function (Builder $query): Builder {
                $this->authorizeRecords();

                return $query;
            })
            ->recordUrl(fn (Model $record): ?string => Gate::allows('view', $record) ? $resource::getUrl('view', ['record' => $record]) : null)
            ->recordAction(null)->toolbarActions([])->bulkActions([])
            ->headerActions(static::$contextField === null ? [] : [Action::make('createRelatedTask')->label(__('Create task'))->icon('heroicon-o-plus')
                ->visible(fn (): bool => Gate::allows('create', Task::class))
                ->url(fn (): string => TaskResource::getUrl('create', ['context' => static::$contextField, 'context_id' => $this->getOwnerRecord()->id]))])
            ->recordActions([ActionGroup::make([ViewAction::make()->authorize('view')->url(fn (Model $record): string => $resource::getUrl('view', ['record' => $record]))])
                ->iconButton()->hiddenLabel()->color('gray')]);
    }
}
