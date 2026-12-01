<?php

namespace App\Filament\Resources\IpAddresses\Pages;

use App\Filament\NetworkValidation;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Models\Subnet;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class CreateIpAddress extends CreateRecord
{
    use HasPageHeader;
    use NetworkValidation;

    protected function handleRecordCreation(array $data): Model
    {
        Gate::authorize('viewAny', Subnet::class);
        Gate::authorize('view', Subnet::query()->findOrFail($data['subnet_id']));

        $assetId = Arr::pull($data, 'asset_id');

        return $this->saveNetworkRecord(fn (): Model => DB::transaction(function () use ($data, $assetId): Model {
            $record = parent::handleRecordCreation($data);
            if (filled($assetId)) {
                $record->linkAsset($assetId);
            }

            return $record;
        }));
    }

    protected static string $resource = IpAddressResource::class;
}
