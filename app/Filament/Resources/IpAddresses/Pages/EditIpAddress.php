<?php

namespace App\Filament\Resources\IpAddresses\Pages;

use App\Filament\NetworkValidation;
use App\Filament\Resources\IpAddresses\IpAddressResource;
use App\Models\Subnet;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use MortalKiller\FilamentPageHeader\Concerns\HasPageHeader;

class EditIpAddress extends EditRecord
{
    use HasPageHeader;
    use NetworkValidation;

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (isset($data['subnet_id']) && (string) $record->subnet_id !== (string) $data['subnet_id']) {
            Gate::authorize('viewAny', Subnet::class);
            Gate::authorize('view', Subnet::query()->findOrFail($data['subnet_id']));
        }

        $assetId = Arr::pull($data, 'asset_id');

        return $this->saveNetworkRecord(fn (): Model => DB::transaction(function () use ($record, $data, $assetId): Model {
            $record = parent::handleRecordUpdate($record, $data);
            if (filled($assetId)) {
                $record->linkAsset($assetId);
            }

            return $record;
        }));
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
