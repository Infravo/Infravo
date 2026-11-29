<?php

namespace App\Filament;

use Filament\Actions\Action;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use LaBoiteACode\FilamentActivityTimeline\Infolists\ActivityTimelineEntry;

class OperationsHistoryAction
{
    public static function make(): Action
    {
        return Action::make('recordHistory')
            ->label(__('Change history'))->icon('heroicon-o-clock')->color('gray')->outlined()->size('sm')
            ->authorize(fn (Model $record): bool => Gate::allows('view', $record))
            ->slideOver()->modalWidth(Width::ThreeExtraLarge)
            ->stickyModalHeader()->stickyModalFooter()
            ->modalHeading(__('Change history'))
            ->modalDescription(fn (Action $action): ?string => $action->getRecordTitle())
            ->modalSubmitAction(false)->modalCancelActionLabel(__('Close'))
            ->extraModalWindowAttributes(['class' => 'infravo-history-drawer'])
            ->schema(function (Model $record): array {
                Gate::authorize('view', $record);

                return [ActivityTimelineEntry::make('history')->heading(__('Changes'))->perPage(10)->loadMore()->filters()];
            });
    }
}
