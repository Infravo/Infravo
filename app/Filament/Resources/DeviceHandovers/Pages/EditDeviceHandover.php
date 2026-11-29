<?php

namespace App\Filament\Resources\DeviceHandovers\Pages;

use App\Filament\Resources\DeviceHandovers\DeviceHandoverResource;
use App\Models\DeviceHandover;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class EditDeviceHandover extends EditRecord
{
    protected static string $resource = DeviceHandoverResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return [...$data, 'asset_ids' => $this->getRecord()->assets()->pluck('assets.id')->map(fn ($id): int => (int) $id)->all()];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data): Model {
            /** @var DeviceHandover $record */
            $record->fill(Arr::only($data, ['kind', 'user_id', 'recipient_name', 'handed_over_on', 'note']))->save();
            if (array_key_exists('asset_ids', $data)) {
                $record->syncAuthorizedAssets($data['asset_ids']);
            }

            return $record;
        });
    }
}
