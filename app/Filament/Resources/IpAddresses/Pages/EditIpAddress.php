<?php

namespace App\Filament\Resources\IpAddresses\Pages;

use App\Filament\NetworkValidation;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class EditIpAddress extends EditRecord
{
    use HasPageHeader;
    use NetworkValidation;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->saveNetworkRecord(fn (): Model => IpAddressResource::updateRecord($record, $data));
    }

    protected static string $resource = IpAddressResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
