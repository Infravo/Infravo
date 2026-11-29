<?php

namespace App\Filament\Resources\SupportTickets\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\Tasks\TaskResource;
use Illuminate\Database\Eloquent\Model;

class TasksRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'tasks';

    protected static ?string $targetResource = TaskResource::class;

    protected static ?string $contextField = 'ticket_ids';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Tasks');
    }
}
