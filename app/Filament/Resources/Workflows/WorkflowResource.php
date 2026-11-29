<?php

namespace App\Filament\Resources\Workflows;

use App\Filament\Resources\Workflows\Pages\EditWorkflow;
use App\Filament\Resources\Workflows\Pages\ListWorkflows;
use App\Filament\Resources\Workflows\RelationManagers\RunsRelationManager;
use App\Filament\Resources\Workflows\RelationManagers\VersionsRelationManager;
use Filament\Actions\ActionGroup;
use Filament\Tables\Table;
use Packstub\Flow\Filament\Resources\WorkflowResource as BaseWorkflowResource;

class WorkflowResource extends BaseWorkflowResource
{
    public static function table(Table $table): Table
    {
        $table = parent::table($table);

        return $table->recordActions([
            ActionGroup::make($table->getRecordActions())
                ->label(__('Actions'))->button()->color('gray'),
        ]);
    }

    public static function getPages(): array
    {
        return [
            ...parent::getPages(),
            'index' => ListWorkflows::route('/'),
            'edit' => EditWorkflow::route('/{record}/edit'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            RunsRelationManager::class,
            VersionsRelationManager::class,
        ];
    }
}
