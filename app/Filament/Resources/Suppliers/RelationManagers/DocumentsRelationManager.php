<?php

namespace App\Filament\Resources\Suppliers\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\DocumentApprovals\DocumentApprovalResource;
use Illuminate\Database\Eloquent\Model;

class DocumentsRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'documents';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Document approvals');
    }

    protected static ?string $targetResource = DocumentApprovalResource::class;
}
