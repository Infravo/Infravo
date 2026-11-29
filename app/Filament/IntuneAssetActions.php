<?php

namespace App\Filament;

use App\ApplicationSettings;
use App\Models\Asset;
use App\Models\IntuneDevice;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class IntuneAssetActions
{
    public static function make(): Action
    {
        return Action::make('linkIntuneDevice')->label(__('Link Intune'))->icon('heroicon-o-computer-desktop')->color('gray')->size('sm')
            ->visible(fn (Asset $record): bool => self::allowed($record))
            ->authorize(fn (Asset $record): bool => self::allowed($record))
            ->modalHeading(__('Link Intune device'))->modalDescription(__('Select a device that has already been synchronised. Leave empty to remove the link.'))
            ->schema([Select::make('device_id')->label(__('Intune device'))->searchable()->preload()->options(fn (Asset $record): array => IntuneDevice::where('tenant_id', strtolower(app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? ''))
                ->where('is_present', true)->where(fn ($query) => $query->whereNull('asset_id')->orWhere('asset_id', $record->id))->get()
                ->mapWithKeys(fn (IntuneDevice $device): array => [$device->id => ($device->data['deviceName'] ?? __('Device')).' · '.($device->data['serialNumber'] ?? $device->managed_device_id)])->all())])
            ->fillForm(fn (Asset $record): array => ['device_id' => $record->intuneDevice?->id])
            ->action(function (Asset $record, array $data): void {
                abort_unless(self::allowed($record), 403);
                DB::transaction(function () use ($record, $data): void {
                    Asset::whereKey($record->id)->lockForUpdate()->firstOrFail();
                    $device = filled($data['device_id'] ?? null) ? IntuneDevice::whereKey($data['device_id'])->lockForUpdate()->first() : null;
                    if (filled($data['device_id'] ?? null) && ($device === null || ! $device->is_present || $device->tenant_id !== strtolower(app(ApplicationSettings::class)->values()['intune_tenant_id'] ?? '') || ($device->asset_id !== null && $device->asset_id !== $record->id))) {
                        throw ValidationException::withMessages(['device_id' => __('The device is not available or is already linked elsewhere.')]);
                    }
                    IntuneDevice::where('asset_id', $record->id)->when($device !== null, fn ($query) => $query->whereKeyNot($device->id))
                        ->update(['asset_id' => null, 'managed_asset_values' => json_encode([])]);
                    if ($device !== null && $device->asset_id !== $record->id) {
                        $device->forceFill(['asset_id' => $record->id, 'managed_asset_values' => []])->save();
                    }
                    activity('intune')->performedOn($record)->causedBy(auth()->user())->event('updated')
                        ->withProperties(['managed_device_id' => $device?->managed_device_id])->log('Intune link changed');
                    $record->unsetRelation('intuneDevice');
                });
            });
    }

    private static function allowed(Asset $record): bool
    {
        return ApplicationSettings::canManage(auth()->user()?->fresh()) && Gate::allows('update', $record);
    }
}
