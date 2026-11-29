<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\NetworkValidation;
use App\Filament\Resources\Assets\AssetResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class CreateAsset extends CreateRecord
{
    use HasPageHeader;
    use NetworkValidation;

    protected function handleRecordCreation(array $data): Model
    {
        return $this->saveNetworkRecord(fn (): Model => parent::handleRecordCreation($data));
    }

    protected static string $resource = AssetResource::class;
}
