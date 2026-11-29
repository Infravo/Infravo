<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\Assets\AssetResource;
use Illuminate\Database\Eloquent\Model;

class AssetsRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'assets';

    protected static ?string $targetResource = AssetResource::class;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Assigned devices');
    }
}
