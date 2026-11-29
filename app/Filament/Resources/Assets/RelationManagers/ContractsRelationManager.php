<?php

namespace App\Filament\Resources\Assets\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\Contracts\ContractResource;
use Illuminate\Database\Eloquent\Model;

class ContractsRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'contracts';

    protected static ?string $targetResource = ContractResource::class;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Contracts');
    }
}
