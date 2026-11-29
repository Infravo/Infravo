<?php

namespace App\Filament\Imports;

use App\Eur;
use App\Models\Asset;
use App\Models\DeviceType;
use Filament\Actions\Imports\ImportColumn;
use Illuminate\Support\Facades\Gate;

class AssetImporter extends OperationsImporter
{
    protected static ?string $model = Asset::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('asset_tag')->label(__('Asset tag'))->guess(['Inventarkennzeichen'])->requiredMapping()->rules(['required', 'string', 'max:80'])->castStateUsing(fn ($state) => trim((string) $state)),
            ImportColumn::make('name')->label(__('Device name'))->guess(['Gerätename'])->requiredMapping()->rules(['required', 'string', 'max:255']),
            ImportColumn::make('category')->label(__('Device type'))->guess(['Type', 'Typ', 'Gerätetyp'])->ignoreBlankState()->castStateUsing(fn ($state) => self::option($state, DeviceType::options())),
            ImportColumn::make('status')->label(__('Status'))->ignoreBlankState()->castStateUsing(fn ($state) => self::option($state, Asset::STATUSES)),
            ImportColumn::make('manufacturer')->label(__('Manufacturer'))->guess(['Hersteller']), ImportColumn::make('model')->label(__('Model'))->guess(['Modell']), ImportColumn::make('serial_number')->label(__('Serial number'))->guess(['Seriennummer']),
            ImportColumn::make('location')->label(__('Location'))->guess(['Standort']), ImportColumn::make('assigned_to')->label(__('Responsible person'))->guess(['Mitarbeiter', 'Zuständige Person']), ImportColumn::make('department')->label(__('Department'))->guess(['Abteilung']),
            ImportColumn::make('network_name')->label(__('Network name'))->guess(['Netzwerkname'])->rules(['nullable', 'string', 'max:255']),
            ImportColumn::make('mac_address_lan')->label(__('MAC address LAN'))->guess(['MAC Adresse LAN', 'MAC-Adresse LAN'])->rules(['nullable', 'mac_address']),
            ImportColumn::make('mac_address_wlan')->label(__('MAC address WLAN'))->guess(['MAC Adresse WLAN', 'MAC-Adresse WLAN'])->rules(['nullable', 'mac_address']),
            ImportColumn::make('mac_address_dock')->label(__('MAC address dock'))->guess(['MAC Adresse Dock', 'MAC-Adresse Dock'])->rules(['nullable', 'mac_address']),
            ImportColumn::make('included_accessories')->label(__('Included accessories'))->guess(['Ausgeliefert mit', 'Mitgeliefertes Zubehör'])->rules(['nullable', 'string', 'max:10000']),
            ImportColumn::make('windows_product_key')->label(__('Windows product key'))->guess(['Windows Product Key', 'Windows-Produktschlüssel'])->sensitive()->ignoreBlankState()
                ->castStateUsing(fn (mixed $state): string => trim((string) $state))->rules(['nullable', 'string', 'regex:'.Asset::PRODUCT_KEY_PATTERN]),
            ImportColumn::make('purchased_on')->label(__('Purchase date'))->guess(['Anschaffungsdatum'])->rules(['nullable', 'date_format:Y-m-d'])->example('2026-01-01'),
            ImportColumn::make('purchase_cost_eur')->label(__('Purchase cost EUR'))->guess(['Anschaffungskosten EUR'])->ignoreBlankState()->rules(['nullable', 'regex:'.Eur::INPUT_PATTERN])->example('1299.99'),
            ImportColumn::make('warranty_until')->label(__('Warranty until'))->guess(['Garantie bis'])->rules(['nullable', 'date_format:Y-m-d'])->example('2028-01-01'),
            ImportColumn::make('support_until')->label(__('Support until'))->guess(['Support bis'])->rules(['nullable', 'date_format:Y-m-d']), ImportColumn::make('note')->label(__('Note'))->guess(['Notiz']),
        ];
    }

    public function resolveRecord(): Asset
    {
        Gate::forUser($this->import->user)->authorize('import', Asset::class);

        return Asset::query()->where('asset_tag', $this->data['asset_tag'])->first() ?? (new Asset)->forceFill(['creation_source' => 'import']);
    }

    protected static function option(mixed $value, array $options): string
    {
        $value = mb_strtolower(trim((string) $value));
        foreach ($options as $key => $label) {
            if ($value === mb_strtolower($label) || $value === mb_strtolower(__($label, [], 'de')) || $value === $key) {
                return $key;
            }
        }

        return $value;
    }
}
