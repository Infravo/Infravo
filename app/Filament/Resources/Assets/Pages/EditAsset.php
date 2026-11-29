<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\NetworkValidation;
use App\Filament\Resources\Assets\AssetResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class EditAsset extends EditRecord
{
    use HasPageHeader;
    use NetworkValidation;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return $this->saveNetworkRecord(fn (): Model => parent::handleRecordUpdate($record, $data));
    }

    protected static string $resource = AssetResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
            DeleteAction::make(),
        ];
    }
}
