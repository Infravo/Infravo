<?php

namespace App\Filament\Resources\Workflows\RelationManagers;

use Filament\Actions\ActionGroup;
use Filament\Tables\Table;
use Packstub\Flow\Filament\Resources\WorkflowResource\RelationManagers\VersionsRelationManager as BaseVersionsRelationManager;

class VersionsRelationManager extends BaseVersionsRelationManager
{
    public function table(Table $table): Table
    {
        $table = parent::table($table);

        return $table->recordActions([
            ActionGroup::make($table->getRecordActions())
                ->label(__('Actions'))->button()->color('gray'),
        ]);
    }
}
