<?php

namespace App\Filament\Resources\Subnets\Pages;

use App\Filament\NetworkValidation;
use App\Filament\Resources\Subnets\SubnetResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class CreateSubnet extends CreateRecord
{
    use HasPageHeader;
    use NetworkValidation;

    protected function handleRecordCreation(array $data): Model
    {
        return $this->saveNetworkRecord(fn (): Model => parent::handleRecordCreation($data));
    }

    protected static string $resource = SubnetResource::class;
}
