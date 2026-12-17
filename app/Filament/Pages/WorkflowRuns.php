<?php

namespace App\Filament\Pages;

use App\Modules;
use Filament\Actions\ActionGroup;
use Filament\Tables\Table;
use Packstub\Flow\Filament\Pages\WorkflowRuns as BaseWorkflowRuns;

class WorkflowRuns extends BaseWorkflowRuns
{
    public static function canAccess(): bool
    {
        return Modules::enabled('automation') && parent::canAccess();
    }

    public function table(Table $table): Table
    {
        $table = parent::table($table);

        return $table
            ->pluralModelLabel(__('packstub-flow::flow.runs.title'))
            ->recordActions([
                ActionGroup::make($table->getRecordActions())
                    ->label(__('Actions'))->button()->color('gray'),
            ]);
    }
}
