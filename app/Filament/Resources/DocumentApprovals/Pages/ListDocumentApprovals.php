<?php

namespace App\Filament\Resources\DocumentApprovals\Pages;

use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListDocumentApprovals extends ListRecords
{
    protected static string $resource = DocumentApprovalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
