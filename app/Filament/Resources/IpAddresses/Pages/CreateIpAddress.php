<?php

namespace App\Filament\Resources\IpAddresses\Pages;

use App\Filament\NetworkValidation;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class CreateIpAddress extends CreateRecord
{
    use HasPageHeader;
    use NetworkValidation;

    protected function handleRecordCreation(array $data): Model
    {
        return $this->saveNetworkRecord(fn (): Model => IpAddressResource::createRecord($data));
    }

    protected static string $resource = IpAddressResource::class;
}
