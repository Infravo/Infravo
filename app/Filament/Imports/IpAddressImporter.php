<?php

namespace App\Filament\Imports;

use App\IpNetwork;
use App\Models\IpAddress;
use App\Models\Subnet;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class IpAddressImporter extends Importer
{
    protected static ?string $model = IpAddress::class;

    public static function getColumns(): array
    {
        return [
            ImportColumn::make('address')->label(__('IP address'))->requiredMapping()->rules(['required', 'string'])
                ->guess(['address', 'ip', 'ip-address', 'ip address', 'ip-adresse'])->exampleHeader(__('IP address'))->example('192.0.2.1')
                ->castStateUsing(function (mixed $state): string {
                    try {
                        return IpNetwork::address((string) $state);
                    } catch (InvalidArgumentException $exception) {
                        throw ValidationException::withMessages(['address' => $exception->getMessage()]);
                    }
                }),
            ImportColumn::make('status')->label(__('Status'))->ignoreBlankState()->example('available')
                ->castStateUsing(fn (mixed $state): string => match (mb_strtolower(trim((string) $state))) {
                    'verfügbar' => 'available', 'reserviert' => 'reserved', 'zugewiesen' => 'assigned',
                    default => mb_strtolower(trim((string) $state)),
                }),
            ImportColumn::make('allocation_type')->label(__('Allocation type'))->guess(['Vergabetyp', 'Vergabeart', 'allocation_type', 'allocation type', 'Typ', 'type'])
                ->ignoreBlankState()->rules(['nullable', Rule::in(array_keys(IpAddress::ALLOCATION_TYPES))])->example(__('Static'))
                ->castStateUsing(fn (mixed $state): string => match (mb_strtolower(trim((string) $state))) {
                    'statisch', 'static' => 'static', 'dhcp' => 'dhcp', 'dhcp fixed', 'dhcp_fixed', 'dhcp-fixed' => 'dhcp_fixed', default => trim((string) $state),
                }),
            ImportColumn::make('mac_address')->label(__('MAC address'))->guess(['MAC Adresse', 'MAC-Adresse', 'MAC address', 'mac_address'])
                ->rules(['nullable', 'mac_address'])->exampleHeader(__('MAC address'))->example('02:00:00:00:00:01')
                ->castStateUsing(fn (mixed $state): mixed => is_string($state) ? trim($state) : $state),
            ImportColumn::make('note')->label(__('Note'))->guess(['note', 'notiz'])->rules(['nullable', 'string', 'max:10000']),
        ];
    }

    public function resolveRecord(): IpAddress
    {
        $gate = Gate::forUser($this->import->user);
        $gate->authorize('import', IpAddress::class);
        $subnet = Subnet::query()->lockForUpdate()->find($this->options['subnet_id'] ?? null);
        if ($subnet === null) {
            throw ValidationException::withMessages(['subnet_id' => __('Please select an existing subnet.')]);
        }
        $gate->authorize('view', $subnet);

        return IpAddress::query()->where('subnet_id', $subnet->getKey())->where('address', $this->data['address'])
            ->first() ?? new IpAddress(['subnet_id' => $subnet->getKey()]);
    }

    protected function beforeSave(): void
    {
        $this->record->subnet_id = $this->options['subnet_id'];
        Gate::forUser($this->import->user)->authorize(
            $this->record->exists ? 'update' : 'create',
            $this->record->exists ? $this->record : IpAddress::class,
        );
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return __('Import completed: :count rows processed successfully.', ['count' => $import->successful_rows]);
    }
}
