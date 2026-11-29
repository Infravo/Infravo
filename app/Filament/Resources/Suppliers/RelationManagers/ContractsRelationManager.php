<?php

namespace App\Filament\Resources\Suppliers\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\Contracts\ContractResource;
use Illuminate\Database\Eloquent\Model;

class ContractsRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'contracts';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Contracts');
    }

    protected static ?string $targetResource = ContractResource::class;
}
