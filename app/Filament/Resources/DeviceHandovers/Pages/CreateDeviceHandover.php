<?php

namespace App\Filament\Resources\DeviceHandovers\Pages;

use App\Filament\Resources\DeviceHandovers\DeviceHandoverResource;
use App\Models\DeviceHandover;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CreateDeviceHandover extends CreateRecord
{
    protected static string $resource = DeviceHandoverResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        return DB::transaction(function () use ($data): DeviceHandover {
            $handover = new DeviceHandover(Arr::only($data, ['kind', 'user_id', 'recipient_name', 'handed_over_on', 'note']));
            $handover->forceFill(['created_by_id' => auth()->id()])->save();
            $handover->syncAuthorizedAssets($data['asset_ids'] ?? []);

            return $handover;
        });
    }
}
