<?php

namespace App\Filament\Resources\Subnets\Pages;

use App\Filament\NetworkValidation;
use App\Filament\Resources\Subnets\SubnetResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class EditSubnet extends EditRecord
{
    use HasPageHeader;
    use NetworkValidation;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->saveNetworkRecord(fn (): Model => parent::handleRecordUpdate($record, $data));
    }

    protected static string $resource = SubnetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
