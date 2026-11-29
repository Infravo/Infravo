<?php

namespace App\Filament\Resources\Tasks\Pages;

use App\Filament\OperationsHistoryAction;
use App\Filament\Resources\Tasks\TaskResource;
use App\Models\Task;
use App\TaskEditor;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewTask extends ViewRecord
{
    protected static string $resource = TaskResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->color('primary')->size('sm')
                ->stickyModalHeader()->stickyModalFooter()
                ->mutateRecordDataUsing(fn (Task $record, array $data): array => [...$data, ...TaskEditor::details($record)])
                ->using(fn (Task $record, array $data, ViewTask $livewire): Task => TaskEditor::save(
                    $record, $data, $livewire->getSchema($livewire->getMountedActionSchemaName())->getStatePath(),
                )),
            OperationsHistoryAction::make(),
        ];
    }
}
