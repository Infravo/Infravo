<?php

namespace App\Filament\Resources\Assets\RelationManagers;

use App\Filament\RelatedRecordsManager;
use App\Filament\Resources\DeviceHandovers\DeviceHandoverResource;
use Illuminate\Database\Eloquent\Model;

class HandoversRelationManager extends RelatedRecordsManager
{
    protected static string $relationship = 'handovers';

    protected static ?string $targetResource = DeviceHandoverResource::class;

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Handovers');
    }
}
