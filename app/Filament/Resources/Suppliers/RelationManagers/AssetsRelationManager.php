<?php

namespace App\Filament\Resources\Suppliers\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\Assets\AssetResource;
use Illuminate\Database\Eloquent\Model;

class AssetsRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'assets';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Devices');
    }

    protected static ?string $targetResource = AssetResource::class;
}
